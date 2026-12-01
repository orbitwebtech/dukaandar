<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Organization;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Concerns\BuildsIsolatedSqliteSchema;
use Tests\TestCase;

/**
 * Orders audit H4: a WhatsApp number must be valid ("+" and 8-15 digits once normalised) and belong to at most one
 * ACTIVE customer per store. Quick-adding a customer on the order form with a number that is taken used to end in a
 * database error (500); it is now refused with a field error naming the existing customer, before any transaction
 * starts - and a duplicate saved by a simultaneous request is refused cleanly too. The customers form gets the same
 * format rule and race handling (its duplicate message is unchanged). Other stores' numbers and soft-deleted
 * customers' numbers stay usable (per-store, active-only uniqueness - C1 / C2).
 * Runs on a fresh in-memory SQLite database per test (see BuildsIsolatedSqliteSchema).
 */
class CustomerWhatsappValidationTest extends TestCase
{
    use BuildsIsolatedSqliteSchema;

    private const A = '/store/store-a';
    private const INVALID = 'Enter a valid WhatsApp number.';
    private const FORM_DUPLICATE = 'A customer with this WhatsApp number already exists.';

    private User $owner;
    private Store $store;           // store A - the acting store
    private Store $otherStore;      // store B - another organization
    private Customer $asha;         // store A, +919876543210
    private Customer $ravi;         // store A, +919833333333
    private Customer $bina;         // store B, +919811111111
    private Customer $oldDeleted;   // store A, +919822222222, soft-deleted
    private Product $shirt;         // store A, simple, stock 20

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

        $this->asha = Customer::create(['store_id' => $this->store->id, 'name' => 'Asha', 'whatsapp' => '+919876543210']);
        $this->ravi = Customer::create(['store_id' => $this->store->id, 'name' => 'Ravi', 'whatsapp' => '+919833333333']);
        $this->bina = Customer::create(['store_id' => $this->otherStore->id, 'name' => 'Bina', 'whatsapp' => '+919811111111']);
        $this->oldDeleted = Customer::create(['store_id' => $this->store->id, 'name' => 'Old Deleted', 'whatsapp' => '+919822222222']);
        $this->oldDeleted->delete();

        $this->shirt = Product::create([
            'store_id' => $this->store->id, 'name' => 'Linen Shirt', 'type' => 'simple', 'sku' => 'SKU-SHIRT',
            'selling_price' => 250.5, 'tax_rate' => 0, 'stock_qty' => 20, 'low_stock_threshold' => 5, 'status' => 'active',
        ]);

        $this->actingAs($this->owner);
    }

    // ------------------------------------------------------------------ order quick-add

    /** Q1 */
    public function test_quick_add_with_an_existing_customers_number_is_refused_with_a_field_error(): void
    {
        $before = $this->counts();
        $transactions = $this->countTransactions();

        $this->post(self::A . '/orders', $this->quickAdd('Asha Again', '+919876543210'))
            ->assertSessionHasErrors(['new_customer.whatsapp' => $this->belongsTo('Asha')]);

        $this->assertSame(0, $transactions(), 'refused before any transaction or lock');
        $this->assertSame($before, $this->counts(), 'no order, line or customer created');
        $this->assertSame(20, (int) $this->shirt->fresh()->stock_qty);
    }

    /** Q2 */
    public function test_quick_add_recognises_the_same_number_written_differently(): void
    {
        $before = $this->counts();

        foreach (['9876543210', '98765 43210', '+91 98765-43210', '09876543210', '919876543210'] as $typed) {
            $transactions = $this->countTransactions();
            $this->post(self::A . '/orders', $this->quickAdd('Asha Again', $typed))
                ->assertSessionHasErrors(['new_customer.whatsapp' => $this->belongsTo('Asha')]);
            $this->assertSame(0, $transactions(), "refused before any transaction ({$typed})");
        }

        $this->assertSame($before, $this->counts());
    }

    /** Q3 */
    public function test_quick_add_may_use_another_stores_customers_number(): void
    {
        $binaBefore = $this->bina->fresh()->getAttributes();

        $order = $this->createOrder($this->quickAdd('Bina In Store A', '+919811111111'));

        $created = Customer::where('store_id', $this->store->id)->where('whatsapp', '+919811111111')->firstOrFail();
        $this->assertSame('Bina In Store A', $created->name);
        $this->assertSame($created->id, (int) $order->customer_id);
        $this->assertSame($binaBefore, $this->bina->fresh()->getAttributes(), 'the other store\'s customer is untouched');
    }

    /** Q4 */
    public function test_quick_add_may_use_a_soft_deleted_customers_number(): void
    {
        $order = $this->createOrder($this->quickAdd('Returning', '9822222222'));

        $created = Customer::where('whatsapp', '+919822222222')->firstOrFail();
        $this->assertNotSame($this->oldDeleted->id, $created->id);
        $this->assertSame($created->id, (int) $order->customer_id);
        $this->assertSoftDeleted('customers', ['id' => $this->oldDeleted->id]);
    }

    /** Q5 */
    public function test_quick_add_refuses_numbers_that_are_not_plus_and_8_to_15_digits(): void
    {
        $before = $this->counts();

        foreach (['abc', '+', '---', '123', '+12', '+1234567', '+1234567890123456'] as $typed) {
            $transactions = $this->countTransactions();
            $this->post(self::A . '/orders', $this->quickAdd('Walk-in', $typed))
                ->assertSessionHasErrors(['new_customer.whatsapp' => self::INVALID]);
            $this->assertSame(0, $transactions(), "refused before any transaction ({$typed})");
        }
        $this->assertSame($before, $this->counts(), 'nothing created for an invalid number');
        $this->assertSame(0, Customer::withTrashed()->where('whatsapp', '')->count(), 'no customer with an empty number');

        // The boundaries are accepted: 8 and 15 digits (international numbers)
        $this->createOrder($this->quickAdd('Eight Digits', '+12345678'));
        $this->createOrder($this->quickAdd('Fifteen Digits', '+123456789012345'));
        $this->assertSame(1, Customer::where('whatsapp', '+12345678')->count());
        $this->assertSame(1, Customer::where('whatsapp', '+123456789012345')->count());
    }

    /** Q6 */
    public function test_a_blank_quick_add_number_still_gets_the_required_error(): void
    {
        $before = $this->counts();

        $this->post(self::A . '/orders', $this->quickAdd('Walk-in', '   '))->assertSessionHasErrors('new_customer.whatsapp');

        $message = session('errors')->get('new_customer.whatsapp')[0];
        $this->assertSame("Enter the new customer's WhatsApp number.", $message); // the required error, in H3 Fix-4's wording
        $this->assertNotSame(self::INVALID, $message);
        $this->assertSame($before, $this->counts());
    }

    /** Q7 */
    public function test_editing_an_order_with_a_taken_or_invalid_quick_add_number_is_refused(): void
    {
        $order = $this->createOrder($this->payload(['customer_id' => $this->asha->id]));
        $snapshot = $this->snapshot($order);
        $before = $this->counts();

        $transactions = $this->countTransactions();
        $this->put(self::A . "/orders/{$order->id}", $this->quickAdd('Ravi Again', '98333 33333'))
            ->assertSessionHasErrors(['new_customer.whatsapp' => $this->belongsTo('Ravi')]);
        $this->put(self::A . "/orders/{$order->id}", $this->quickAdd('Walk-in', '+12'))
            ->assertSessionHasErrors(['new_customer.whatsapp' => self::INVALID]);

        $this->assertSame(0, $transactions(), 'refused before the order row is locked');
        $this->assertSame($snapshot, $this->snapshot($order), 'order and its lines unchanged');
        $this->assertSame($before, $this->counts());
    }

    /** Q8 */
    public function test_a_number_taken_by_a_simultaneous_request_is_refused_cleanly_and_rolled_back(): void
    {
        $order = $this->createOrder($this->payload(['customer_id' => $this->asha->id]));
        $snapshot = $this->snapshot($order);
        $before = $this->counts();
        $stock = (int) $this->shirt->fresh()->stock_qty;

        // Another request saves a customer with the same number after this request's check, before its insert
        $racer = function (string $name, string $whatsapp) {
            $fired = false;
            Event::listen(TransactionBeginning::class, function () use (&$fired, $name, $whatsapp) {
                if (!$fired) {
                    $fired = true;
                    DB::table('customers')->insert(['store_id' => $this->store->id, 'name' => $name, 'whatsapp' => $whatsapp, 'type' => 'new',
                        'total_orders' => 0, 'total_spent' => 0, 'review_prompt_counter' => 0, 'created_at' => now(), 'updated_at' => now()]);
                }
            });
        };

        // creating an order
        $racer('Racer One', '+919844444444');
        $this->post(self::A . '/orders', $this->quickAdd('Late One', '9844444444'))
            ->assertSessionHasErrors(['new_customer.whatsapp' => $this->belongsTo('Racer One')]);

        // editing an order
        $racer('Racer Two', '+919855555555');
        $this->put(self::A . "/orders/{$order->id}", $this->quickAdd('Late Two', '9855555555'))
            ->assertSessionHasErrors(['new_customer.whatsapp' => $this->belongsTo('Racer Two')]);

        // (in this single-connection test the "other request's" row is part of the rolled-back transaction too)
        $this->assertSame($before, $this->counts(), 'everything rolled back: no order, line or customer left');
        $this->assertSame($snapshot, $this->snapshot($order));
        $this->assertSame($stock, (int) $this->shirt->fresh()->stock_qty);
    }

    /** Q9 */
    public function test_a_chosen_customer_wins_over_a_quick_add_payload_with_a_taken_number(): void
    {
        $order = $this->createOrder($this->payload([
            'customer_id' => $this->asha->id,
            'new_customer' => ['name' => 'Ignored', 'whatsapp' => '+919833333333'], // Ravi's number
        ]));

        $this->assertSame($this->asha->id, (int) $order->customer_id);
        $this->assertSame(0, Customer::where('name', 'Ignored')->count());
    }

    // ------------------------------------------------------------------ customers form

    /** Q10 */
    public function test_the_customers_form_validates_the_number_and_keeps_its_duplicate_message(): void
    {
        $before = Customer::withTrashed()->count();
        foreach (['abc', '+', '+1234567', '123'] as $typed) {
            $this->post(self::A . '/customers', ['name' => 'Bad Number', 'whatsapp' => $typed])
                ->assertSessionHasErrors(['whatsapp' => self::INVALID]);
        }
        $this->assertSame($before, Customer::withTrashed()->count());

        $this->post(self::A . '/customers', ['name' => 'Asha Duplicate', 'whatsapp' => '98765 43210'])
            ->assertSessionHasErrors(['whatsapp' => self::FORM_DUPLICATE]);
        $this->post(self::A . '/customers', ['name' => 'New Person', 'whatsapp' => '98123 45678'])
            ->assertSessionHasNoErrors()->assertSessionHas('success', 'Customer added successfully.');
        $this->assertSame(1, Customer::where('whatsapp', '+919812345678')->count());

        $ashaBefore = $this->asha->fresh()->getAttributes();
        $this->put(self::A . "/customers/{$this->asha->id}", ['name' => 'Asha', 'whatsapp' => 'abc'])
            ->assertSessionHasErrors(['whatsapp' => self::INVALID]);
        $this->put(self::A . "/customers/{$this->asha->id}", ['name' => 'Asha', 'whatsapp' => '+919833333333'])
            ->assertSessionHasErrors(['whatsapp' => self::FORM_DUPLICATE]);
        $this->assertSame($ashaBefore, $this->asha->fresh()->getAttributes(), 'refused edits change nothing');

        $this->put(self::A . "/customers/{$this->asha->id}", ['name' => 'Asha Patel', 'whatsapp' => '+91 98765 43210'])
            ->assertSessionHasNoErrors()->assertSessionHas('success', 'Customer updated successfully.');
        $this->assertSame(['Asha Patel', '+919876543210'], [$this->asha->fresh()->name, $this->asha->fresh()->whatsapp], 'keeping its own number is fine');
    }

    /** Q11 */
    public function test_the_customers_form_refuses_a_number_taken_by_a_simultaneous_request_cleanly(): void
    {
        // Another request saves a customer with the same number between the form's check and its write
        $sneakIn = function (string $whatsapp) {
            DB::table('customers')->insert(['store_id' => $this->store->id, 'name' => 'Simultaneous', 'whatsapp' => $whatsapp, 'type' => 'new',
                'total_orders' => 0, 'total_spent' => 0, 'review_prompt_counter' => 0, 'created_at' => now(), 'updated_at' => now()]);
        };
        Customer::creating(function (Customer $c) use ($sneakIn) { if ($c->name === 'Late Create') $sneakIn($c->whatsapp); });
        Customer::updating(function (Customer $c) use ($sneakIn) { if ($c->name === 'Late Update') $sneakIn($c->whatsapp); });

        $this->post(self::A . '/customers', ['name' => 'Late Create', 'whatsapp' => '9866666666'])
            ->assertSessionHasErrors(['whatsapp' => self::FORM_DUPLICATE]);
        $this->assertSame(['Simultaneous'], Customer::where('whatsapp', '+919866666666')->pluck('name')->all(), 'only the other request\'s customer exists');

        $raviBefore = $this->ravi->fresh()->getAttributes();
        $this->put(self::A . "/customers/{$this->ravi->id}", ['name' => 'Late Update', 'whatsapp' => '9877777777'])
            ->assertSessionHasErrors(['whatsapp' => self::FORM_DUPLICATE]);
        $this->assertSame($raviBefore, $this->ravi->fresh()->getAttributes(), 'the edited customer is unchanged');
    }

    // ---------------------------------------------------------------- helpers

    private function belongsTo(string $name): string
    {
        return "This WhatsApp number already belongs to {$name}. Select them from the customer list instead.";
    }

    private function payload(array $over = []): array
    {
        return $over + [
            'customer_id' => null,
            'sales_user_id' => $this->owner->id,
            'order_date' => now()->toDateString(),
            'items' => [['product_id' => $this->shirt->id, 'variant_id' => null, 'qty' => 1, 'unit_price' => 250.5]],
            'payment_method' => 'cash',
            'payment_status' => 'paid',
            'status' => 'delivered',
        ];
    }

    private function quickAdd(string $name, string $whatsapp): array
    {
        return $this->payload(['customer_id' => null, 'new_customer' => ['name' => $name, 'whatsapp' => $whatsapp]]);
    }

    private function createOrder(array $payload): Order
    {
        $before = Order::max('id') ?? 0;
        $this->post(self::A . '/orders', $payload)->assertSessionHasNoErrors()->assertRedirect();

        return Order::where('id', '>', $before)->firstOrFail();
    }

    /** Counts the database transactions begun from now on; call the returned closure to read the count. */
    private function countTransactions(): \Closure
    {
        $count = 0;
        Event::listen(TransactionBeginning::class, function () use (&$count) { $count++; });

        return function () use (&$count) { return $count; };
    }

    private function counts(): array
    {
        return [Order::count(), OrderItem::count(), Customer::withTrashed()->count()];
    }

    private function snapshot(Order $order): array
    {
        return [
            Order::whereKey($order->id)->first()->getAttributes(),
            OrderItem::where('order_id', $order->id)->orderBy('id')->get()->map->getAttributes()->all(),
        ];
    }
}
