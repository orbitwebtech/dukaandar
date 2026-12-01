<?php

namespace App\Console\Commands;

use App\Models\Purchase;
use App\Services\PurchaseService;
use Illuminate\Console\Command;

class BackfillPurchaseItems extends Command
{
    /**
     * Usage:
     *   php artisan purchases:backfill-items            # give item-less purchases their expense line
     *   php artisan purchases:backfill-items --dry-run  # list them only, change nothing
     *
     * Safe to run repeatedly: purchases that already have items are skipped.
     */
    protected $signature = 'purchases:backfill-items {--dry-run : List affected purchases without changing anything}';

    protected $description = 'Create the single expense line item for purchases saved before line items existed';

    public function handle(PurchaseService $service): int
    {
        $query = Purchase::doesntHave('items')->orderBy('id');
        $count = (clone $query)->count();

        if ($count === 0) {
            $this->info('All purchases already have line items. Nothing to do.');
            return self::SUCCESS;
        }

        if ($this->option('dry-run')) {
            $this->table(['ID', 'Store', 'Item', 'Total'], $query->get()->map(fn ($p) => [
                $p->id, $p->store_id, $p->product_name, $p->total,
            ]));
            $this->info("$count purchase(s) would be given an expense line item.");
            return self::SUCCESS;
        }

        $done = 0;
        $query->chunkById(200, function ($purchases) use ($service, &$done) {
            foreach ($purchases as $purchase) {
                if ($service->ensureItems($purchase)) {
                    $done++;
                }
            }
        });

        $this->info("Created expense line items for $done purchase(s).");
        return self::SUCCESS;
    }
}
