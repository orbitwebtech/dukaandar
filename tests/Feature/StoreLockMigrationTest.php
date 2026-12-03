<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\BuildsIsolatedSqliteSchema;
use Tests\TestCase;

/**
 * Store Lock A2: migration 000046 creates store_locks (store_id + name, primary key on both, store_id -> stores ON DELETE
 * CASCADE) and gives every store that exists its two lock rows (order_numbers, catalog); down() drops the table (it holds no
 * business data). Runs on the isolated in-memory SQLite schema.
 */
class StoreLockMigrationTest extends TestCase
{
    use BuildsIsolatedSqliteSchema;

    private const MIGRATION = 'database/migrations/2024_01_01_000046_create_store_locks_table.php';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildIsolatedSqliteSchema();
    }

    private function migration(): object
    {
        return require base_path(self::MIGRATION);
    }

    private function stores(int $count): array
    {
        $org = Organization::create(['name' => 'Lock Org', 'status' => 'active', 'billing_cycle' => 'monthly']);

        return array_map(fn ($i) => Store::create(['organization_id' => $org->id, 'name' => "Store {$i}", 'slug' => "store-{$i}", 'status' => 'active'])->id,
            range(1, $count));
    }

    public function test_the_table_has_the_two_columns_and_the_primary_key_on_both(): void
    {
        $this->assertSame(['store_id', 'name'], Schema::getColumnListing('store_locks'));
        $primary = collect(Schema::getIndexes('store_locks'))->firstWhere('primary', true);
        $this->assertSame(['store_id', 'name'], $primary['columns']);
        $foreign = Schema::getForeignKeys('store_locks');
        $this->assertCount(1, $foreign);
        $this->assertSame([['store_id'], 'stores', ['id'], 'cascade'],
            [$foreign[0]['columns'], $foreign[0]['foreign_table'], $foreign[0]['foreign_columns'], strtolower($foreign[0]['on_delete'])]);
    }

    public function test_up_gives_every_existing_store_its_two_lock_rows(): void
    {
        $ids = $this->stores(3);
        $this->migration()->down();
        $this->assertFalse(Schema::hasTable('store_locks'), 'down() drops the table');

        $this->migration()->up();

        $rows = DB::table('store_locks')->orderBy('store_id')->orderBy('name')->get()->map(fn ($r) => [(int) $r->store_id, $r->name])->all();
        $expected = [];
        foreach ($ids as $id) {
            $expected[] = [$id, 'catalog'];
            $expected[] = [$id, 'order_numbers'];
        }
        $this->assertSame($expected, $rows);
    }

    public function test_up_on_an_empty_store_table_creates_an_empty_lock_table(): void
    {
        $this->migration()->down();
        $this->migration()->up();

        $this->assertTrue(Schema::hasTable('store_locks'));
        $this->assertSame(0, DB::table('store_locks')->count());
    }
}
