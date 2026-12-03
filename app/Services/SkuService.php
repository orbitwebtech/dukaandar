<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Support\StoreLock;

/**
 * SKU is the identifier of a product (product names are only labels and may repeat).
 *
 * Rules (shared by the Products module, the CSV import and the Purchase module):
 *  - a product SKU is unique within its store, across product SKUs AND variant SKUs;
 *  - a variant SKU is optional, but when given it is unique within the store in the same way;
 *  - comparison ignores case and leading / trailing spaces; other stores may reuse a SKU;
 *  - a blank product SKU is generated (SKU-XXXXXXXX), and generated SKUs are unique too.
 *
 * The database adds unique (store_id, sku) indexes per table as a safety net; a product SKU
 * clashing with a VARIANT SKU can only be caught here, so callers check inside a transaction
 * after lockStore(), which serialises SKU changes per store.
 */
class SkuService
{
    /** Trimmed SKU, or null when blank. */
    public static function clean(?string $sku): ?string
    {
        $sku = trim((string) $sku);

        return $sku === '' ? null : $sku;
    }

    /** Comparison key: trimmed + lower-case. */
    public static function key(string $sku): string
    {
        return mb_strtolower(trim($sku));
    }

    /**
     * Take the store's SKU lock for the rest of the current transaction.
     * Store Lock A2: the store's catalog lock row (store_locks); the store row only if that row is missing.
     */
    public function lockStore(Store $store): void
    {
        if (!StoreLock::tryHold($store, StoreLock::CATALOG)) {
            Store::whereKey($store->id)->lockForUpdate()->first();
        }
    }

    /**
     * Which of $skus are already used in the store (as a product or variant SKU).
     * $ignoreProductId: the product being edited - its own SKU and its variants' SKUs don't count,
     * because the request replaces them.
     *
     * @return array<string, string> comparison key => description of the existing owner
     */
    public function taken(Store $store, array $skus, ?int $ignoreProductId = null): array
    {
        $keys = array_values(array_unique(array_map(fn ($s) => self::key((string) $s), array_filter($skus, fn ($s) => self::clean($s) !== null))));
        if (!$keys) {
            return [];
        }
        $in = implode(',', array_fill(0, count($keys), '?'));

        $found = [];
        // Archived (soft-deleted) products keep their SKUs: their rows still exist, the unique
        // index still covers them, and past orders still show those codes.
        Product::withTrashed()->where('store_id', $store->id)
            ->whereRaw("LOWER(TRIM(sku)) IN ($in)", $keys)
            ->when($ignoreProductId, fn ($q) => $q->where('id', '!=', $ignoreProductId))
            ->get(['id', 'name', 'sku', 'deleted_at'])
            ->each(function ($p) use (&$found) {
                $found[self::key($p->sku)] = ($p->trashed() ? 'archived product' : 'product') . " \"{$p->name}\"";
            });
        ProductVariant::where('store_id', $store->id)
            ->whereRaw("LOWER(TRIM(sku)) IN ($in)", $keys)
            ->when($ignoreProductId, fn ($q) => $q->where('product_id', '!=', $ignoreProductId))
            ->with(['product' => fn ($q) => $q->withTrashed()->select('id', 'name')])
            ->get(['id', 'product_id', 'sku'])
            ->each(function ($v) use (&$found) {
                $found[self::key($v->sku)] ??= 'a variant of "' . ($v->product?->name ?? 'a product') . '"';
            });

        return $found;
    }

    /**
     * A new unique SKU for the store (existing format SKU-XXXXXXXX). $reserved: comparison keys
     * already claimed in the same request (e.g. other codes typed on the same bill).
     */
    public function generate(Store $store, array $reserved = []): string
    {
        $reserved = array_flip(array_map(fn ($k) => self::key((string) $k), $reserved));
        for ($attempt = 0; $attempt < 25; $attempt++) {
            $sku = $this->candidate($attempt);
            if (!isset($reserved[self::key($sku)]) && !$this->taken($store, [$sku])) {
                return $sku;
            }
        }

        throw new \RuntimeException('Could not generate a unique SKU. Please enter one.');
    }

    /** Random candidate in the existing SKU-XXXXXXXX format; longer after repeated collisions. */
    protected function candidate(int $attempt): string
    {
        return 'SKU-' . strtoupper(substr(bin2hex(random_bytes(8)), 0, $attempt < 10 ? 8 : 12));
    }
}
