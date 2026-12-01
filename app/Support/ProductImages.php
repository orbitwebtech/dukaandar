<?php

namespace App\Support;

use App\Models\Product;
use Closure;
use finfo;
use GdImage;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Product images (P5). `products.images` is the ordered list of the product's ORIGINAL image paths on the public
 * disk; position 0 is the Main Image (decision 1). Layout, thumbnail naming and permanent-delete cleanup are P3's
 * ProductImageFiles (unchanged): `products/{store}/{product}/{uuid}.{ext}`, thumbnail `…/thumbs/{uuid}.webp`.
 *
 * - Uploads are validated by content (fileinfo + image header), never by the client's file name, and stored under
 *   a server-made UUID name with the extension of the detected type.
 * - Newly uploaded originals lose their metadata (EXIF incl. GPS, XMP, IPTC, comments) without being decoded -
 *   see ImageMetadata (decision 11).
 * - Thumbnails (320 px longest side, WebP q80, never enlarged) are made after the database commit, best effort
 *   (decisions 2, 3, 7): a skipped or failed thumbnail only means the original is shown instead (decision 5).
 * - URLs are relative `/storage/…` so the app works from other devices on the LAN (decision 6).
 * - Edits are explicit removals + an order, applied to the LOCKED row's current list (decision 9).
 */
final class ProductImages
{
    public const MAX_IMAGES = 5;
    public const MAX_FILE_KB = 2048;        // decision 4: per new image
    public const MAX_TOTAL_KB = 6144;       // decision 4: all new images of one save
    public const MAX_DIMENSION = 6000;
    public const THUMB_SIZE = 320;
    public const THUMB_QUALITY = 80;

    /** Detected type => stored extension (and the matching getimagesize type). */
    public const TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    private const IMAGE_TYPES = ['jpg' => IMAGETYPE_JPEG, 'png' => IMAGETYPE_PNG, 'webp' => IMAGETYPE_WEBP];

    /** Thumbnail processing limit (decision 3: 16,000,000 pixels). Static so tests can lower it. */
    public static int $maxThumbnailPixels = 16_000_000;

    /** Tests only: bytes to treat as free for decoding instead of the real memory_limit headroom. */
    public static ?int $availableMemoryOverride = null;

    // ------------------------------------------------------------------ validation

    /** Rules for the image fields of the product create / edit request. */
    public static function rules(): array
    {
        return [
            'new_images' => ['nullable', 'array', 'max:' . self::MAX_IMAGES, self::totalSizeRule()],
            'new_images.*' => ['bail', 'file', 'mimetypes:image/jpeg,image/png,image/webp', 'mimes:jpg,jpeg,png,webp',
                'max:' . self::MAX_FILE_KB, self::imageRule()],
            'image_order' => ['nullable', 'array', 'max:20'],
            'image_order.*' => ['string', 'max:300'],
            'removed_images' => ['nullable', 'array', 'max:20'],
            'removed_images.*' => ['string', 'max:300'],
        ];
    }

    public static function messages(): array
    {
        return [
            'new_images.array' => 'The images could not be read. Please try again.',
            'new_images.max' => 'A product can have at most ' . self::MAX_IMAGES . ' images.',
            // PHP refuses files over its upload_max_filesize (2 MB) before Laravel sees them: that is an "uploaded" failure
            'new_images.*.uploaded' => 'Image :position could not be uploaded. Each image must be 2 MB or smaller.',
            'new_images.*.file' => 'Image :position could not be uploaded.',
            'new_images.*.mimetypes' => 'Image :position must be a JPG, PNG or WebP image.',
            'new_images.*.mimes' => 'Image :position must be a JPG, PNG or WebP image.',
            'new_images.*.max' => 'Image :position must be 2 MB or smaller.',
        ];
    }

    /** All new images of one save together: at most 6 MB (decision 4). */
    private static function totalSizeRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) {
            $bytes = 0;
            foreach ((array) $value as $file) {
                if ($file instanceof UploadedFile && $file->isValid()) {
                    $bytes += (int) $file->getSize();
                }
            }
            if ($bytes > self::MAX_TOTAL_KB * 1024) {
                $fail('The new images add up to more than 6 MB. Save fewer images at a time, then add the rest.');
            }
        };
    }

    /** The file must be a real JPG / PNG / WebP image (header agrees with the detected type) of at most 6000 x 6000. */
    private static function imageRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) {
            $position = ((int) substr($attribute, strrpos($attribute, '.') + 1)) + 1;
            $type = $value instanceof UploadedFile ? self::detectType($value->getRealPath()) : null;
            $info = $type ? @getimagesize($value->getRealPath()) : false;
            if (!$type || !$info || $info[2] !== self::IMAGE_TYPES[$type]) {
                $fail("Image {$position} is not a valid JPG, PNG or WebP image.");
            } elseif ($info[0] > self::MAX_DIMENSION || $info[1] > self::MAX_DIMENSION) {
                $fail("Image {$position} is {$info[0]} × {$info[1]} pixels; the maximum is 6000 × 6000.");
            }
        };
    }

    /** Detected (content-based) type of a file: 'jpg', 'png', 'webp' or null. */
    public static function detectType(string $path): ?string
    {
        $mime = is_file($path) ? (new finfo(FILEINFO_MIME_TYPE))->file($path) : false;

        return is_string($mime) ? (self::TYPES[$mime] ?? null) : null;
    }

    /** True when the request edits images at all; a save without these fields leaves `images` untouched. */
    public static function requested(Request $request): bool
    {
        return $request->hasFile('new_images') || $request->has('removed_images') || $request->has('image_order');
    }

    // ------------------------------------------------------------------ uploads (before any transaction)

    /**
     * Reads, checks and cleans the uploaded files - no decoding, no database, nothing written.
     *
     * @param  array<int, UploadedFile>  $files  in the order they were sent
     * @return list<array{bytes: string, ext: string, orientation: int}>
     */
    public static function prepare(array $files): array
    {
        $prepared = [];
        foreach (array_values($files) as $i => $file) {
            try {
                $prepared[] = self::prepareOne($file);
            } catch (Throwable $e) {
                Log::warning('Product image rejected: it could not be cleaned of metadata.', ['image' => $i + 1, 'error' => $e->getMessage()]);
                throw ValidationException::withMessages([
                    "new_images.$i" => 'Image ' . ($i + 1) . ' could not be processed. Save it again as JPG, PNG or WebP and retry.',
                ]);
            }
        }

        return $prepared;
    }

    /** @return array{bytes: string, ext: string, orientation: int} */
    public static function prepareOne(UploadedFile $file): array
    {
        $path = $file->getRealPath();
        $ext = self::detectType($path) ?? throw new RuntimeException('Unsupported image type.');
        $info = @getimagesize($path);
        if (!$info || $info[2] !== self::IMAGE_TYPES[$ext]) {
            throw new RuntimeException('Not a valid image.');
        }
        $bytes = file_get_contents($path);
        if ($bytes === false) {
            throw new RuntimeException('Upload not readable.');
        }
        $orientation = 1;
        $clean = ImageMetadata::strip($bytes, $ext, $orientation);
        // the cleaned file must still be the same image: same type and dimensions
        $check = @getimagesizefromstring($clean);
        if (!$check || $check[2] !== $info[2] || $check[0] !== $info[0] || $check[1] !== $info[1]) {
            throw new RuntimeException('The cleaned image no longer matches the upload.');
        }

        return ['bytes' => $clean, 'ext' => $ext, 'orientation' => (int) $orientation];
    }

    /**
     * Writes prepared originals into the product's own folder under new UUID names. Each written path is added to
     * $written immediately, so the caller can remove them again if the save does not commit.
     *
     * @return list<string> the new paths, in order
     */
    public static function store(int $storeId, int $productId, array $prepared, array &$written): array
    {
        $disk = Storage::disk(ProductImageFiles::DISK);
        $folder = ProductImageFiles::folder($storeId, $productId);
        $paths = [];
        foreach ($prepared as $image) {
            $path = $folder . '/' . Str::uuid()->toString() . '.' . $image['ext'];
            if (!$disk->put($path, $image['bytes'])) {
                throw ValidationException::withMessages(['new_images' => 'The images could not be saved. Please try again.']);
            }
            $written[] = $path;
            $paths[] = $path;
        }

        return $paths;
    }

    /**
     * Removes files written by a save that did not commit (originals and any thumbnails). For a product that was
     * never committed ($folderOf = [store, product]) its folder goes too - nothing else can be in it.
     */
    public static function discard(array $paths, ?array $folderOf = null): void
    {
        try {
            $disk = Storage::disk(ProductImageFiles::DISK);
            $files = [];
            foreach ($paths as $path) {
                $files[] = $path;
                $files[] = ProductImageFiles::thumbnail($path);
            }
            if ($files) {
                $disk->delete($files);
            }
            if ($folderOf !== null) {
                $folder = ProductImageFiles::folder((int) $folderOf[0], (int) $folderOf[1]);
                if ($disk->directoryExists($folder) && $disk->allFiles($folder) === []) {
                    $disk->deleteDirectory($folder);
                }
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    // ------------------------------------------------------------------ edits (inside the transaction)

    /**
     * The new image list for an edit, built from the LOCKED row's current list:
     * current minus the removed paths that really are on it, plus the newly stored paths, in the requested order
     * ("saved:<path>" / "new:<index>" tokens). Images the form did not mention (e.g. added meanwhile by someone
     * else) keep their place after the named ones - nothing is ever removed without an explicit removal.
     *
     * @return array{images: list<string>, removed: list<string>}
     *
     * @throws ValidationException when new images would take the product past 5 images
     */
    public static function apply(?array $current, array $removed, array $order, array $newPaths): array
    {
        $current = array_values(array_filter($current ?? [], 'is_string'));
        $removed = array_values(array_intersect(array_unique(array_filter($removed, 'is_string')), $current));
        $remaining = array_values(array_diff($current, $removed));

        $final = [];
        foreach ($order as $token) {
            if (!is_string($token)) {
                continue;
            }
            if (str_starts_with($token, 'saved:')) {
                $path = substr($token, 6);
                if (in_array($path, $remaining, true) && !in_array($path, $final, true)) {
                    $final[] = $path;
                }
            } elseif (preg_match('/^new:(\d+)$/', $token, $m) && isset($newPaths[(int) $m[1]])
                && !in_array($newPaths[(int) $m[1]], $final, true)) {
                $final[] = $newPaths[(int) $m[1]];
            }
        }
        foreach ([...$remaining, ...$newPaths] as $path) {
            if (!in_array($path, $final, true)) {
                $final[] = $path;
            }
        }

        if ($newPaths !== [] && count($final) > self::MAX_IMAGES) {
            throw ValidationException::withMessages([
                'new_images' => 'A product can have at most ' . self::MAX_IMAGES . ' images. It has ' . count($remaining)
                    . ' now, so at most ' . max(0, self::MAX_IMAGES - count($remaining)) . ' more can be added.',
            ]);
        }

        return ['images' => $final, 'removed' => $removed];
    }

    /**
     * After the commit: removes the explicitly removed originals and their thumbnails (only files inside this
     * product's own folder, via P3's ownedPaths), then makes thumbnails for the new images. Never throws.
     */
    public static function afterCommit(int $storeId, int $productId, array $removed, array $newPaths, array $orientations = []): void
    {
        try {
            $files = ProductImageFiles::ownedPaths($storeId, $productId, $removed);
            if ($files) {
                Storage::disk(ProductImageFiles::DISK)->delete($files);
            }
        } catch (Throwable $e) {
            report($e);
        }
        foreach ($newPaths as $i => $path) {
            self::generateThumbnail($path, $orientations[$i] ?? null);
        }
    }

    // ------------------------------------------------------------------ thumbnails (after the commit, best effort)

    /**
     * Makes `thumbs/{uuid}.webp` for one stored original: longest side 320 px (never enlarged), aspect ratio kept,
     * transparency kept, EXIF orientation applied after downscaling. Returns false - and logs why - when it skipped
     * or failed; the original is then used instead. Never throws.
     */
    public static function generateThumbnail(string $path, ?int $orientation = null): bool
    {
        try {
            $disk = Storage::disk(ProductImageFiles::DISK);
            $abs = $disk->path($path);
            $info = is_file($abs) ? @getimagesize($abs) : false;
            if (!$info) {
                Log::warning('Product thumbnail skipped: original missing or unreadable.', ['path' => $path]);

                return false;
            }
            [$w, $h, $type] = $info;
            if ($w * $h > self::$maxThumbnailPixels) {
                Log::warning('Product thumbnail skipped: image over the 16 MP processing limit; the original is shown.', ['path' => $path, 'pixels' => $w * $h]);

                return false;
            }
            // decoding needs ~4.1 bytes per pixel (measured); 5.5 also covers palette PNGs converted to true colour
            $needed = (int) ceil($w * $h * 5.5) + 4 * 1048576;
            if (self::availableMemory() < $needed) {
                Log::warning('Product thumbnail skipped: not enough memory to decode the image; the original is shown.', ['path' => $path, 'needed' => $needed]);

                return false;
            }
            $src = match ($type) {
                IMAGETYPE_JPEG => @imagecreatefromjpeg($abs),
                IMAGETYPE_PNG => @imagecreatefrompng($abs),
                IMAGETYPE_WEBP => @imagecreatefromwebp($abs),
                default => false,
            };
            if (!$src instanceof GdImage) {
                Log::warning('Product thumbnail failed: the image could not be decoded; the original is shown.', ['path' => $path]);

                return false;
            }
            if (!imageistruecolor($src)) {
                imagepalettetotruecolor($src);
            }
            $scale = min(1, self::THUMB_SIZE / max($w, $h));
            $tw = max(1, (int) round($w * $scale));
            $th = max(1, (int) round($h * $scale));
            $dst = imagecreatetruecolor($tw, $th);
            imagealphablending($dst, false);
            imagesavealpha($dst, true);
            imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
            imagecopyresampled($dst, $src, 0, 0, 0, 0, $tw, $th, $w, $h);
            unset($src);

            $dst = self::orient($dst, $orientation ?? self::readOrientation($abs, $type));
            ob_start();
            $ok = imagewebp($dst, null, self::THUMB_QUALITY);
            $webp = (string) ob_get_clean();
            if (!$ok || $webp === '' || !$disk->put(ProductImageFiles::thumbnail($path), $webp)) {
                Log::warning('Product thumbnail failed: it could not be written; the original is shown.', ['path' => $path]);

                return false;
            }

            return true;
        } catch (Throwable $e) {
            Log::warning('Product thumbnail failed; the original is shown.', ['path' => $path, 'error' => $e->getMessage()]);

            return false;
        }
    }

    /** EXIF orientation of a stored original: the EXIF extension for JPEG, the container parser otherwise. */
    public static function readOrientation(string $abs, int $type): int
    {
        if ($type === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
            $exif = @exif_read_data($abs, 'IFD0');
            $value = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;

            return $value >= 1 && $value <= 8 ? $value : 1;
        }
        $bytes = @file_get_contents($abs);
        if (!is_string($bytes)) {
            return 1;
        }
        $orientation = 1;
        try {
            ImageMetadata::strip($bytes, $type === IMAGETYPE_PNG ? 'png' : ($type === IMAGETYPE_WEBP ? 'webp' : 'jpg'), $orientation);
        } catch (Throwable) {
            return 1;
        }

        return (int) $orientation;
    }

    /** Turns a (small) image the way EXIF orientation 1-8 says it should be shown. */
    private static function orient(GdImage $img, int $orientation): GdImage
    {
        $clear = imagecolorallocatealpha($img, 0, 0, 0, 127);
        $rotate = function (GdImage $i, int $angle) use ($clear): GdImage { // angle counter-clockwise, as GD does
            $r = imagerotate($i, $angle, $clear);
            imagealphablending($r, false);
            imagesavealpha($r, true);

            return $r;
        };
        switch ($orientation) {
            case 2: imageflip($img, IMG_FLIP_HORIZONTAL); break;
            case 3: $img = $rotate($img, 180); break;
            case 4: imageflip($img, IMG_FLIP_VERTICAL); break;
            case 5: $img = $rotate($img, 270); imageflip($img, IMG_FLIP_HORIZONTAL); break; // transpose
            case 6: $img = $rotate($img, 270); break;                                        // 90 degrees clockwise
            case 7: $img = $rotate($img, 90); imageflip($img, IMG_FLIP_HORIZONTAL); break;  // transverse
            case 8: $img = $rotate($img, 90); break;                                         // 90 degrees anti-clockwise
        }

        return $img;
    }

    private static function availableMemory(): int
    {
        if (self::$availableMemoryOverride !== null) {
            return self::$availableMemoryOverride;
        }
        $limit = self::bytes((string) ini_get('memory_limit'));

        return $limit < 0 ? PHP_INT_MAX : $limit - memory_get_usage(true);
    }

    private static function bytes(string $value): int
    {
        $value = trim($value);
        if ($value === '' || $value === '-1') {
            return -1;
        }
        $n = (int) $value;

        return match (strtolower(substr($value, -1))) {
            'g' => $n * 1073741824,
            'm' => $n * 1048576,
            'k' => $n * 1024,
            default => $n,
        };
    }

    // ------------------------------------------------------------------ display

    /** Relative URL of a public-disk path (decision 6: never Storage::url(), which would hard-code APP_URL). */
    public static function url(string $path): string
    {
        return '/storage/' . implode('/', array_map('rawurlencode', explode('/', $path)));
    }

    /**
     * The product's images for display, Main Image first: the original URL, and the thumbnail URL when the
     * thumbnail exists - otherwise the original's (decision 5). Only paths inside the product's own folder count.
     *
     * @return list<array{path: string, url: string, thumb: string, main: bool}>
     */
    public static function present(Product $product): array
    {
        $disk = Storage::disk(ProductImageFiles::DISK);
        $out = [];
        foreach (self::owned($product) as $path) {
            $thumb = ProductImageFiles::thumbnail($path);
            $out[] = [
                'path' => $path,
                'url' => self::url($path),
                'thumb' => $disk->exists($thumb) ? self::url($thumb) : self::url($path),
                'main' => $out === [],
            ];
        }

        return $out;
    }

    /** The Main Image's thumbnail URL (or its original when there is no thumbnail), or null without images. */
    public static function mainThumb(Product $product): ?string
    {
        $main = self::owned($product)[0] ?? null;
        if ($main === null) {
            return null;
        }
        $thumb = ProductImageFiles::thumbnail($main);

        return Storage::disk(ProductImageFiles::DISK)->exists($thumb) ? self::url($thumb) : self::url($main);
    }

    /** @return list<string> the listed originals that are inside the product's own folder, in order */
    private static function owned(Product $product): array
    {
        $images = $product->images;
        if (!is_array($images) || $images === [] || $product->store_id === null || $product->id === null) {
            return [];
        }

        return array_values(array_filter($images, fn ($path) => is_string($path)
            && ProductImageFiles::ownedPaths((int) $product->store_id, (int) $product->id, [$path]) !== []));
    }
}
