<?php

namespace App\Support;

use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Where a product's image files live, and their removal when the product is deleted permanently.
 *
 * Approved layout (D10, R9): `products.images` is an ordered list of paths on the public disk, all inside the
 * product's own folder `products/{store_id}/{product_id}/`; a generated thumbnail of `…/{name}.{ext}` is
 * `…/thumbs/{name}.webp` (not stored in the JSON). Archive and restore never touch the files. A permanent delete
 * removes the originals, their thumbnails and the folder - only after its database transaction has committed.
 *
 * Only paths inside the product's own folder are ever deleted: anything else in the list (another product's or
 * store's file, an absolute path, a path with "..") is left alone.
 */
final class ProductImageFiles
{
    public const DISK = 'public';

    /** The product's own folder on the public disk. Built from the row's ids only, never from user input. */
    public static function folder(int $storeId, int $productId): string
    {
        return "products/{$storeId}/{$productId}";
    }

    /** The generated thumbnail of an original image: same folder, `thumbs/{name}.webp`. */
    public static function thumbnail(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        $dir = dirname($path);

        return ($dir === '.' || $dir === '' ? '' : $dir . '/') . 'thumbs/' . pathinfo($path, PATHINFO_FILENAME) . '.webp';
    }

    /**
     * The listed originals that belong to this product, plus their thumbnails.
     *
     * @return list<string>
     */
    public static function ownedPaths(int $storeId, int $productId, ?array $images): array
    {
        $prefix = self::folder($storeId, $productId) . '/';
        $owned = [];
        foreach ($images ?? [] as $path) {
            if (!is_string($path)) {
                continue;
            }
            $path = str_replace('\\', '/', trim($path));
            $unsafe = $path === '' || str_starts_with($path, '/') || str_contains($path, ':')
                || str_contains($path, "\0") || in_array('..', explode('/', $path), true);
            if ($unsafe || !str_starts_with($path, $prefix)) {
                continue;
            }
            $owned[] = $path;
            $owned[] = self::thumbnail($path);
        }

        return array_values(array_unique($owned));
    }

    /**
     * Removes a permanently deleted product's files: the listed originals and their thumbnails, then its folder
     * (which also catches anything left in it). Call it only after the deleting transaction has committed.
     * The database change is final at that point, so a file-system error is reported, never thrown.
     */
    public static function deleteForProduct(int $storeId, int $productId, ?array $images): void
    {
        try {
            $disk = Storage::disk(self::DISK);
            $files = self::ownedPaths($storeId, $productId, $images);
            if ($files) {
                $disk->delete($files);
            }
            $disk->deleteDirectory(self::folder($storeId, $productId));
        } catch (Throwable $e) {
            report($e);
        }
    }
}
