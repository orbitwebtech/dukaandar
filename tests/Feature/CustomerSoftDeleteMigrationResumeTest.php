<?php

namespace Tests\Feature;

use App\Models\Coupon;
use App\Models\CouponIssuance;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Organization;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Concerns\BuildsIsolatedSqliteSchema;
use Tests\TestCase;

/**
 * Migration 000040 completes a run that stopped half-way. Its first version failed on MariaDB after adding
 * customers.deleted_at (the MySQL-only functional index is a syntax error there), leaving: deleted_at present, the old
 * (store_id, whatsapp) unique index still in place, the active-customer index missing, and the migration pending.
 * Running the fixed migration then must finish the job without touching a single customer row or their history, and
 * running it again must change nothing. (The MariaDB statements themselves are rehearsed on a real MariaDB server;
 * this test runs on the SQLite test database - see BuildsIsolatedSqliteSchema.)
 */
class CustomerSoftDeleteMigrationResumeTest extends TestCase
{
    use BuildsIsolatedSqliteSchema;

    private const A = '/store/store-a';
    private const ACTIVE_UNIQUE = 'customers_store_id_whatsapp_active_unique';
    private const OLD_UNIQUE = 'customers_store_id_whatsapp_unique';

    private User $owner;
    private Store $store;          // store A - the acting store
    private Store $otherStore;     // store B - another organization
    private Customer $asha;        // store A, active, with an order and a coupon
    private Customer $ravi;        // store A, active
    private Customer $oldDeleted;  // store A, soft-deleted, with an order
    private Customer $bina;        // store B, active, same number as Asha

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildIsolatedSqliteSchema();
        $this->withoutVite();

        $orgA = Organization::create(['name' => 'Org A', 'status' => 'active', 'billing_cycle' => 'monthly', 'subscription_ends_at' => now()->addMonth()]);
        $this->owner = User::create(['organization_id' => $orgA->id, 'system_role' => 'member', 'email_verified_at' => now(), 'name' => 'Owner A', 'email' => 'owner-a@test.local', 'password' => 'password']);
        $orgA->update(['owner_user_id' => $this->owner->id]);
        $this->store = Store::create(['organization_id' => $orgA->id, 'name' => 'Store A', 'slug' => 'store-a', 'status' => 'active']);

        $orgB = Organization::create(['name' => 'Org B', 'status' => 'active', 'billing_cycle' => 'monthly', 'subscription_ends_at' => now()->addMonth()]);
        $this->otherStore = Store::create(['organization_id' => $orgB->id, 'name' => 'Store B', 'slug' => 'store-b', 'status' => 'active']);

        $this->asha = Customer::create(['store_id' => $this->store->id, 'name' => 'Asha "Ashu" Patel', 'whatsapp' => '+919999999991',
            'city' => 'Surat', 'address' => "12 Ring Road,\nनमस्ते Nagar", 'birthdate' => '1995-12-07', 'size_pref' => ['kurti' => 'M'],
            'notes' => "Prefers 'cotton'", 'type' => 'vip']);
        $this->ravi = Customer::create(['store_id' => $this->store->id, 'name' => 'Ravi', 'whatsapp' => '+919999999992']);
        $this->oldDeleted = Customer::create(['store_id' => $this->store->id, 'name' => 'Old Deleted', 'whatsapp' => '+919999999993']);
        $this->bina = Customer::create(['store_id' => $this->otherStore->id, 'name' => 'Bina', 'whatsapp' => '+919999999991']);

        $shirt = Product::create([
            'store_id' => $this->store->id, 'name' => 'Linen Shirt', 'type' => 'simple', 'sku' => 'SKU-SHIRT',
            'selling_price' => 250.5, 'tax_rate' => 0, 'stock_qty' => 20, 'low_stock_threshold' => 5, 'status' => 'active',
        ]);
        foreach ([[$this->asha, 'ORD-901', 'confirmed'], [$this->oldDeleted, 'ORD-902', 'delivered']] as [$customer, $number, $status]) {
            Order::create([
                'store_id' => $this->store->id, 'order_number' => $number, 'customer_id' => $customer->id,
                'order_date' => now()->toDateString(), 'subtotal' => 250.5, 'total' => 250.5,
                'payment_method' => 'cash', 'payment_status' => 'paid', 'status' => $status,
            ]);
        }
        $coupon = Coupon::create(['store_id' => $this->store->id, 'name' => 'Small', 'code' => 'SMALL', 'discount_type' => 'flat', 'discount_value' => 5, 'min_order_value' => 0, 'valid_days' => 30, 'active' => true]);
        CouponIssuance::create(['coupon_id' => $coupon->id, 'customer_id' => $this->asha->id, 'issued_at' => now(), 'expires_at' => now()->addDays(30)]);

        $this->oldDeleted->delete();
        $this->actingAs($this->owner);
    }

    public function test_a_half_applied_run_is_completed_without_changing_any_customer_or_their_history(): void
    {
        $this->rebuildTheHalfAppliedState();
        $this->assertTrue(Schema::hasColumn('customers', 'deleted_at'));
        $this->assertTrue(Schema::hasIndex('customers', self::OLD_UNIQUE));
        $this->assertFalse(Schema::hasIndex('customers', self::ACTIVE_UNIQUE));
        $before = $this->rows();

        // deleted_at already exists: adding it again would fail with "duplicate column name"
        $this->migration()->up();

        $this->assertTrue(Schema::hasIndex('customers', self::ACTIVE_UNIQUE, 'unique'), 'the active-customer unique index was created');
        $this->assertFalse(Schema::hasIndex('customers', self::OLD_UNIQUE), 'the old index was dropped once the new one existed');
        $this->assertFalse(Schema::hasColumn('customers', 'active_flag'), 'the MariaDB-only column is not used on SQLite');
        $this->assertEquals($before, $this->rows(), 'no customer, order or coupon issuance row changed');
        $this->assertSoftDeleted('customers', ['id' => $this->oldDeleted->id]);
        $this->assertSame($this->oldDeleted->id, (int) Order::where('order_number', 'ORD-902')->value('customer_id'), 'the history stays with the deleted record');
    }

    public function test_once_completed_a_deleted_customers_number_can_be_reused_but_two_active_customers_cannot_share_one(): void
    {
        $this->rebuildTheHalfAppliedState();
        $this->migration()->up();

        // The deleted customer's number, through the customers form
        $this->post(self::A . '/customers', ['name' => 'Returning', 'whatsapp' => '9999999993'])
            ->assertSessionHasNoErrors()->assertSessionHas('success', 'Customer added successfully.');
        $returning = Customer::where('whatsapp', '+919999999993')->firstOrFail();
        $this->assertNotSame($this->oldDeleted->id, $returning->id);
        $this->assertSoftDeleted('customers', ['id' => $this->oldDeleted->id]);

        // Two ACTIVE customers of one store still can't share a number: the form refuses, and so does the database
        $this->post(self::A . '/customers', ['name' => 'Duplicate', 'whatsapp' => '9999999992'])
            ->assertSessionHasErrors(['whatsapp' => 'A customer with this WhatsApp number already exists.']);
        try {
            Customer::create(['store_id' => $this->store->id, 'name' => 'Duplicate', 'whatsapp' => '+919999999992']);
            $this->fail('the unique index must refuse a second active customer with the same number');
        } catch (QueryException) {
            $this->assertSame(1, Customer::where('whatsapp', '+919999999992')->count());
        }

        // Another store may use the number, and several deleted customers may share one
        Customer::create(['store_id' => $this->otherStore->id, 'name' => 'Ravi in B', 'whatsapp' => '+919999999992']);
        $returning->delete();
        $third = Customer::create(['store_id' => $this->store->id, 'name' => 'Third', 'whatsapp' => '+919999999993']);
        $this->assertSame(3, Customer::withTrashed()->where('store_id', $this->store->id)->where('whatsapp', '+919999999993')->count());
        $this->assertSame([$third->id], Customer::where('store_id', $this->store->id)->where('whatsapp', '+919999999993')->pluck('id')->all());
    }

    public function test_running_it_again_changes_nothing(): void
    {
        // On the complete schema (the normal case) ...
        $indexes = Schema::getIndexes('customers');
        $columns = Schema::getColumns('customers');
        $rows = $this->rows();
        $this->migration()->up();
        $this->migration()->up();
        $this->assertEquals($indexes, Schema::getIndexes('customers'));
        $this->assertEquals($columns, Schema::getColumns('customers'));
        $this->assertEquals($rows, $this->rows());

        // ... and after completing a half-applied run
        $this->rebuildTheHalfAppliedState();
        $this->migration()->up();
        $indexes = Schema::getIndexes('customers');
        $this->migration()->up();
        $this->assertEquals($indexes, Schema::getIndexes('customers'));
        $this->assertEquals($rows, $this->rows());
    }

    public function test_down_after_a_half_applied_run_refuses_while_customers_are_deleted_and_otherwise_restores_the_original_table(): void
    {
        $this->rebuildTheHalfAppliedState();

        $refused = null;
        try {
            $this->migration()->down();
        } catch (RuntimeException $e) {
            $refused = $e;
        }
        $this->assertNotNull($refused, 'down() must refuse while soft-deleted customers exist');
        $this->assertNotInstanceOf(QueryException::class, $refused, 'refused by the guard, not by a database error');
        $this->assertTrue(Schema::hasColumn('customers', 'deleted_at'), 'nothing was rolled back');
        $this->assertTrue(Schema::hasIndex('customers', self::OLD_UNIQUE));

        Customer::onlyTrashed()->restore();
        $this->migration()->down();
        $this->assertFalse(Schema::hasColumn('customers', 'deleted_at'));
        $this->assertTrue(Schema::hasIndex('customers', self::OLD_UNIQUE, 'unique'));
        $this->assertFalse(Schema::hasIndex('customers', self::ACTIVE_UNIQUE));

        $this->migration()->up();
        $this->assertTrue(Schema::hasColumn('customers', 'deleted_at'));
        $this->assertTrue(Schema::hasIndex('customers', self::ACTIVE_UNIQUE, 'unique'));
        $this->assertFalse(Schema::hasIndex('customers', self::OLD_UNIQUE));
    }

    public function test_the_mariadb_helper_column_is_never_page_data(): void
    {
        $customer = (new Customer)->setRawAttributes(['id' => 7, 'name' => 'Asha', 'whatsapp' => '+919999999991', 'active_flag' => 1]);

        $this->assertArrayNotHasKey('active_flag', $customer->toArray());
        $this->assertNotContains('active_flag', $customer->getFillable());
    }

    // ---------------------------------------------------------------- helpers

    /** What the first version of 000040 left behind on MariaDB: deleted_at added, the old index kept, the new one missing. */
    private function rebuildTheHalfAppliedState(): void
    {
        DB::statement('DROP INDEX IF EXISTS ' . self::ACTIVE_UNIQUE);
        Schema::table('customers', function (Blueprint $table) {
            $table->unique(['store_id', 'whatsapp']);
        });
    }

    private function migration(): object
    {
        return require database_path('migrations/2024_01_01_000040_add_soft_deletes_to_customers.php');
    }

    private function rows(): array
    {
        $rows = [];
        foreach (['customers', 'orders', 'coupon_issuances'] as $table) {
            $rows[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        }

        return $rows;
    }
}
