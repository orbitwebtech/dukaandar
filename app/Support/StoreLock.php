<?php

namespace App\Support;

use App\Models\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Store Lock A2 (approved 2026-12-03): a store's dedicated lock rows (table store_locks, migration 000046), used where the
 * store row itself was the lock before:
 *  - ORDER_NUMBERS: the first statement of an order create / duplicate - order numbers are generated one at a time;
 *  - CATALOG: the first lock of SKU changes and of a purchase that creates products.
 * The store row stays the parent of every store-scoped row (their foreign keys take a shared lock on it), but no flow holds
 * it exclusively while it locks products any more - so an order edit inserting its lines no longer waits behind a create
 * (or a product / purchase save) that waits for the products the edit holds.
 */
final class StoreLock
{
    public const ORDER_NUMBERS = 'order_numbers';
    public const CATALOG = 'catalog';
    public const NAMES = [self::ORDER_NUMBERS, self::CATALOG];

    /**
     * Take the store's lock row $name (SELECT ... FOR UPDATE on its primary key: that one row) for the rest of the current
     * transaction. Call it as the transaction's first statement. False when the row is missing: nothing is inserted here -
     * two transactions racing to create it would deadlock - and the caller locks the store row instead (the lock used
     * before A2); a warning is logged.
     */
    public static function tryHold(Store $store, string $name): bool
    {
        $held = DB::table('store_locks')->where('store_id', $store->getKey())->where('name', $name)->lockForUpdate()->first();
        if ($held === null) {
            Log::warning('Store lock row missing - the store row was locked instead', ['store_id' => $store->getKey(), 'lock' => $name]);

            return false;
        }

        return true;
    }

    /** A new store's lock rows (Store created event). Never called inside an order / catalog transaction. */
    public static function createRows(Store $store): void
    {
        DB::table('store_locks')->insertOrIgnore(array_map(fn (string $name) => ['store_id' => $store->getKey(), 'name' => $name], self::NAMES));
    }
}
