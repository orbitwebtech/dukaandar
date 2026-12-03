<?php

namespace Tests\Feature;

use App\Models\Offer;
use App\Models\OfferTier;
use App\Models\Organization;
use App\Models\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\BuildsIsolatedSqliteSchema;
use Tests\TestCase;

/**
 * P5 Quantity Tiers: migration 000047 adds offer_tiers.min_qty (whole number, may be empty) and lets min_order_value be
 * empty (a quantity tier has none). Existing tiers keep their values. down() refuses while a quantity tier exists (restore the
 * backup instead), else it removes the column and makes min_order_value required again. Runs on the isolated SQLite schema.
 */
class OfferQuantityTierMigrationTest extends TestCase
{
    use BuildsIsolatedSqliteSchema;

    private const MIGRATION = 'database/migrations/2024_01_01_000047_add_min_qty_to_offer_tiers.php';

    private Offer $offer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildIsolatedSqliteSchema();
        $org = Organization::create(['name' => 'Tier Org', 'status' => 'active', 'billing_cycle' => 'monthly']);
        $store = Store::create(['organization_id' => $org->id, 'name' => 'Tier Store', 'slug' => 'tier-store', 'status' => 'active']);
        $this->offer = Offer::create(['store_id' => $store->id, 'name' => 'Order tiers', 'type' => 'amount_off', 'applies_to' => 'order', 'active' => true, 'priority' => 0]);
    }

    private function migration(): object
    {
        return require base_path(self::MIGRATION);
    }

    private function column(string $name): ?array
    {
        return collect(Schema::getColumns('offer_tiers'))->firstWhere('name', $name);
    }

    public function test_up_adds_min_qty_and_lets_min_order_value_be_empty_keeping_every_tier(): void
    {
        $this->assertTrue($this->column('min_qty')['nullable']);
        $this->assertTrue($this->column('min_order_value')['nullable']);

        $this->migration()->down();
        $this->assertNull($this->column('min_qty'));
        $this->assertFalse($this->column('min_order_value')['nullable'], 'down() makes it required again');

        OfferTier::create(['offer_id' => $this->offer->id, 'position' => 0, 'min_order_value' => 3999, 'discount_value' => 500]);
        $before = DB::table('offer_tiers')->get(['id', 'offer_id', 'position', 'min_order_value', 'discount_value'])->map(fn ($r) => (array) $r)->all();
        $this->migration()->up();

        $this->assertSame($before, DB::table('offer_tiers')->get(['id', 'offer_id', 'position', 'min_order_value', 'discount_value'])->map(fn ($r) => (array) $r)->all());
        $this->assertNull(DB::table('offer_tiers')->value('min_qty'));
    }

    public function test_down_refuses_while_a_quantity_tier_exists(): void
    {
        OfferTier::create(['offer_id' => $this->offer->id, 'position' => 0, 'min_order_value' => null, 'min_qty' => 3, 'discount_value' => 10]);

        try {
            $this->migration()->down();
            $this->fail('down() should refuse');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('quantity tiers', $e->getMessage());
        }
        $this->assertNotNull($this->column('min_qty'), 'nothing changed');
        $this->assertSame(1, DB::table('offer_tiers')->whereNotNull('min_qty')->count());
    }
}
