<?php

namespace Tests\Concerns;

use GdImage;
use Illuminate\Http\UploadedFile;

/**
 * Real image files for the P5 tests: built with GD, optionally carrying real metadata (EXIF with GPS and an
 * orientation, XMP, IPTC, comments, PNG text chunks, WebP EXIF/XMP chunks, data appended after the image), and
 * wrapped as real UploadedFiles whose type is detected from the CONTENT (fileinfo), exactly as in production.
 * Temporary files are removed in tearDown.
 */
trait ProductImageFixtures
{
    /** @var list<string> */
    private array $imageTempFiles = [];

    /** Markers placed in metadata; none of them may survive in a stored original. */
    protected const SECRETS = ['SECRET-GPS-CAMERA', 'SECRET-XMP-LOCATION', 'SECRET-COMMENT', 'SECRET-IPTC', 'SECRET-TRAILER', 'SECRET-PNG-TEXT', 'SECRET-WEBP-XMP'];

    protected function tearDownProductImageFixtures(): void
    {
        foreach ($this->imageTempFiles as $file) {
            @unlink($file);
        }
        $this->imageTempFiles = [];
    }

    /** A real uploaded file (type detected from content, like production) with the given bytes and client name. */
    protected function upload(string $bytes, string $clientName = 'photo.jpg', int $error = UPLOAD_ERR_OK): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'p5img');
        file_put_contents($path, $bytes);
        $this->imageTempFiles[] = $path;

        return new UploadedFile($path, $clientName, null, $error, true);
    }

    /** A true-colour GD image split into four coloured quadrants (red TL, green TR, blue BL, yellow BR). */
    protected function quadrants(int $w, int $h, bool $transparentBottom = false): GdImage
    {
        $im = imagecreatetruecolor($w, $h);
        imagealphablending($im, false);
        imagesavealpha($im, true);
        $mx = intdiv($w, 2);
        $my = intdiv($h, 2);
        imagefilledrectangle($im, 0, 0, $mx - 1, $my - 1, imagecolorallocate($im, 255, 0, 0));
        imagefilledrectangle($im, $mx, 0, $w - 1, $my - 1, imagecolorallocate($im, 0, 255, 0));
        $bottom = $transparentBottom ? imagecolorallocatealpha($im, 0, 0, 255, 127) : imagecolorallocate($im, 0, 0, 255);
        imagefilledrectangle($im, 0, $my, $mx - 1, $h - 1, $bottom);
        imagefilledrectangle($im, $mx, $my, $w - 1, $h - 1, $transparentBottom ? $bottom : imagecolorallocate($im, 255, 255, 0));

        return $im;
    }

    protected function jpeg(int $w = 80, int $h = 40): string
    {
        ob_start();
        imagejpeg($this->quadrants($w, $h), null, 95);

        return ob_get_clean();
    }

    protected function png(int $w = 80, int $h = 40, bool $alpha = false): string
    {
        ob_start();
        imagepng($this->quadrants($w, $h, $alpha));

        return ob_get_clean();
    }

    protected function webp(int $w = 80, int $h = 40, bool $alpha = false): string
    {
        ob_start();
        imagewebp($this->quadrants($w, $h, $alpha), null, 90);

        return ob_get_clean();
    }

    protected function gif(int $w = 20, int $h = 20): string
    {
        ob_start();
        imagegif(imagecreatetruecolor($w, $h));

        return ob_get_clean();
    }

    /**
     * Big-endian TIFF/EXIF block: IFD0 with Make, Orientation and a GPS pointer; a GPS IFD with latitude and
     * longitude (23° 1' 30" N, 72° 34' 15" E).
     */
    protected function exifTiff(int $orientation = 1): string
    {
        $entry = fn (int $tag, int $type, int $count, string $value) => pack('nnN', $tag, $type, $count) . str_pad($value, 4, "\0");
        $rational = fn (array $parts) => implode('', array_map(fn ($p) => pack('NN', $p, 1), $parts));
        $make = "SECRET-GPS-CAMERA\0";                         // 18 bytes
        $ifd0At = 8;
        $ifd0Size = 2 + 3 * 12 + 4;                             // 42
        $makeAt = $ifd0At + $ifd0Size;                          // 50
        $gpsAt = $makeAt + strlen($make);                       // 68
        $gpsSize = 2 + 4 * 12 + 4;                              // 54
        $latAt = $gpsAt + $gpsSize;                             // 122
        $lonAt = $latAt + 24;                                   // 146

        return "MM\x00\x2A" . pack('N', $ifd0At)
            . pack('n', 3)
            . $entry(0x010F, 2, strlen($make), pack('N', $makeAt))
            . $entry(0x0112, 3, 1, pack('n', $orientation))
            . $entry(0x8825, 4, 1, pack('N', $gpsAt))
            . pack('N', 0)
            . $make
            . pack('n', 4)
            . $entry(0x0001, 2, 2, "N\0")
            . $entry(0x0002, 5, 3, pack('N', $latAt))
            . $entry(0x0003, 2, 2, "E\0")
            . $entry(0x0004, 5, 3, pack('N', $lonAt))
            . pack('N', 0)
            . $rational([23, 1, 30])
            . $rational([72, 34, 15]);
    }

    /**
     * Adds metadata to a GD-made JPEG: EXIF (GPS + orientation) APP1, XMP APP1, IPTC APP13, an ICC APP2, a comment,
     * and bytes after the end of the image.
     */
    protected function jpegWithMetadata(string $jpeg, int $orientation = 1, bool $icc = true): string
    {
        $seg = fn (int $marker, string $data) => "\xFF" . chr($marker) . pack('n', strlen($data) + 2) . $data;
        $meta = $seg(0xE1, "Exif\0\0" . $this->exifTiff($orientation))
            . $seg(0xE1, "http://ns.adobe.com/xap/1.0/\0<x:xmpmeta><exif:GPSLatitude>SECRET-XMP-LOCATION</exif:GPSLatitude></x:xmpmeta>")
            . $seg(0xED, "Photoshop 3.0\0" . '8BIM' . "\x04\x04" . "\0\0" . 'SECRET-IPTC')
            . ($icc ? $seg(0xE2, "ICC_PROFILE\0\x01\x01" . 'FAKE-ICC-PROFILE-BYTES') : '')
            . $seg(0xFE, 'SECRET-COMMENT');
        // after SOI, and after the JFIF APP0 GD writes, like a camera file
        $at = 2;
        if (substr($jpeg, 2, 2) === "\xFF\xE0") {
            $at += 2 + unpack('n', $jpeg, 4)[1];
        }

        return substr($jpeg, 0, $at) . $meta . substr($jpeg, $at) . 'SECRET-TRAILER';
    }

    /** Adds text, XMP, time and EXIF (GPS + orientation) chunks to a GD-made PNG, plus an sRGB chunk that must stay. */
    protected function pngWithMetadata(string $png, int $orientation = 1): string
    {
        $chunk = fn (string $type, string $data) => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
        $meta = $chunk('sRGB', "\x00")
            . $chunk('tEXt', "Comment\0SECRET-PNG-TEXT")
            . $chunk('iTXt', "XML:com.adobe.xmp\0\0\0\0\0<x>SECRET-XMP-LOCATION</x>")
            . $chunk('tIME', "\x07\xEA\x0B\x18\x0C\x00\x00")
            . $chunk('eXIf', $this->exifTiff($orientation));

        return substr($png, 0, 33) . $meta . substr($png, 33); // after the 8-byte signature and the 25-byte IHDR
    }

    /** Puts a GD-made WebP into the extended format with EXIF (GPS + orientation) and XMP chunks. */
    protected function webpWithMetadata(string $webp, int $orientation = 1): string
    {
        $chunks = [];
        $pos = 12;
        while ($pos + 8 <= strlen($webp)) {
            $n = unpack('V', $webp, $pos + 4)[1];
            $chunks[] = [substr($webp, $pos, 4), substr($webp, $pos + 8, $n)];
            $pos += 8 + $n + ($n & 1);
        }
        if ($chunks[0][0] !== 'VP8X') {
            $info = getimagesizefromstring($webp);
            $dims = substr(pack('V', $info[0] - 1), 0, 3) . substr(pack('V', $info[1] - 1), 0, 3);
            array_unshift($chunks, ['VP8X', "\0\0\0\0" . $dims]);
        }
        $chunks[0][1][0] = chr(ord($chunks[0][1][0]) | 0x08 | 0x04);
        $chunks[] = ['EXIF', $this->exifTiff($orientation)];
        $chunks[] = ['XMP ', '<x:xmpmeta>SECRET-WEBP-XMP</x:xmpmeta>'];
        $body = 'WEBP';
        foreach ($chunks as [$fourcc, $data]) {
            $body .= $fourcc . pack('V', strlen($data)) . $data . (strlen($data) & 1 ? "\0" : '');
        }

        return 'RIFF' . pack('V', strlen($body)) . $body;
    }

    /** A valid PNG padded with an ignorable chunk to the given size (for size-limit tests). */
    protected function pngOfSize(int $bytes): string
    {
        $png = $this->png(20, 20);
        $pad = max(0, $bytes - strlen($png) - 12);
        $chunk = pack('N', $pad) . 'zzPd' . str_repeat('x', $pad) . pack('N', crc32('zzPd' . str_repeat('x', $pad)));

        return substr($png, 0, 33) . $chunk . substr($png, 33);
    }

    /** True colour RGBA of one pixel of an image file's bytes. */
    protected function pixel(string $bytes, int $x, int $y): array
    {
        $im = imagecreatefromstring($bytes);
        $c = imagecolorsforindex($im, imagecolorat($im, $x, $y));

        return [$c['red'], $c['green'], $c['blue'], $c['alpha']];
    }

    /** Coarse colour name of a pixel: red, green, blue, yellow or transparent. */
    protected function colourAt(string $bytes, int $x, int $y): string
    {
        [$r, $g, $b, $a] = $this->pixel($bytes, $x, $y);
        if ($a > 100) {
            return 'transparent';
        }

        return match (true) {
            $r > 160 && $g > 160 && $b < 100 => 'yellow',
            $r > 160 && $g < 100 && $b < 100 => 'red',
            $g > 160 && $r < 100 && $b < 100 => 'green',
            $b > 160 && $r < 100 && $g < 100 => 'blue',
            default => "rgb($r,$g,$b)",
        };
    }

    /**
     * The form fields exactly as Inertia 3.0.3 sends them when the data contains files (objectToFormData with
     * indices): booleans become "1"/"0", null becomes "", numbers become strings, and empty arrays are dropped.
     */
    protected function inertiaMultipart(array $data): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $nested = $this->inertiaMultipart($value);
                if ($nested !== []) {
                    $out[$key] = $nested;
                }
            } elseif ($value instanceof UploadedFile) {
                continue; // files travel separately
            } else {
                $out[$key] = match (true) {
                    is_bool($value) => $value ? '1' : '0',
                    $value === null => '',
                    default => (string) $value,
                };
            }
        }

        return $out;
    }

    /** A complete create payload for a simple product, as the product form sends it. */
    protected function newProductForm(array $over = []): array
    {
        return $over + [
            'name' => 'Pictured Kurta', 'sku' => 'PIC-' . substr(md5(uniqid('', true)), 0, 6), 'barcode' => '', 'type' => 'simple',
            'category_id' => null, 'description' => '', 'cost_price' => 120, 'tax_rate' => 0, 'selling_price' => 250,
            'stock_qty' => 0, 'low_stock_threshold' => 5, 'status' => 'active', 'variants' => [],
        ];
    }

    /** A member of the fixture store with a role and saved permission list (null = role defaults). */
    protected function storeMember(string $role, ?array $permissions, string $email): \App\Models\User
    {
        $user = \App\Models\User::create(['organization_id' => $this->owner->organization_id, 'system_role' => 'member',
            'email_verified_at' => now(), 'name' => ucfirst($role) . ' Member', 'email' => $email, 'password' => 'password']);
        \App\Models\StoreUser::create(['store_id' => $this->store->id, 'user_id' => $user->id, 'role' => $role, 'permissions' => $permissions]);

        return $user;
    }

    protected function assertNoSecrets(string $bytes, string $where = 'stored original'): void
    {
        foreach (self::SECRETS as $secret) {
            $this->assertStringNotContainsString($secret, $bytes, "$secret must not survive in the $where");
        }
    }
}
