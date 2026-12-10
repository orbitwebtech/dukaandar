<?php

namespace Tests\Feature;

use App\Models\Coupon;
use App\Models\CouponIssuance;
use App\Models\Customer;
use App\Services\CouponService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsIsolatedSqliteSchema;
use Tests\Concerns\CustomerSectionFixtures;
use Tests\TestCase;

/**
 * Customers review NR-2: issuing a coupon from the customer profile (POST customers/{customer}/issue-coupon). An array
 * coupon_id (coupon_id[]=...) passed the 'exists' rule and Coupon::find() returned a Collection - a server error (500).
 * coupon_id must now be an integer: any malformed value is refused like an unknown coupon, with nothing written. Valid
 * issuing, the "already has an active issuance" refusal and the active / own-store rules are unchanged. Permissions and
 * deleted customers are covered by CustomerPermissionButtonsTest and CustomerSoftDeleteTest.
 * Customers review NR-3: issuing also needs customers.read (I4). FA-L11: the check and the issue run in one transaction
 * behind a row lock on the customer, so two submissions at the same moment issue the coupon once (I5-I9; the second
 * submission is simulated at the point it would get the lock - SQLite has no row locks).
 */
class CustomerIssueCouponTest extends TestCase
{
    use BuildsIsolatedSqliteSchema;
    use CustomerSectionFixtures;

    private Customer $asha;
    private Coupon $ten;
    private Coupon $inactive;
    private Coupon $otherStores;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCustomerSection();
        $terms = ['discount_type' => 'flat', 'discount_value' => 10, 'min_order_value' => 0, 'valid_days' => 30];
        $this->ten = Coupon::create($terms + ['store_id' => $this->store->id, 'name' => 'Ten', 'code' => 'TEN', 'active' => true]);
        $this->inactive = Coupon::create($terms + ['store_id' => $this->store->id, 'name' => 'Off', 'code' => 'OFF', 'active' => false]);
        $this->otherStores = Coupon::create($terms + ['store_id' => $this->otherStore->id, 'name' => 'B', 'code' => 'BCODE', 'active' => true]);
        $this->asha = $this->customer('Asha', '9876543210');
    }

    private function url(): string
    {
        return self::A . "/customers/{$this->asha->id}/issue-coupon";
    }

    /** I1 */
    public function test_malformed_coupon_ids_are_refused_without_a_server_error_and_write_nothing(): void
    {
        $id = $this->ten->id;
        foreach ([
            'array' => [$id], 'two items' => [$id, $id], 'keyed array' => ['x' => $id], 'nested array' => [[$id]],
            'array of empty' => [''], 'text' => 'abc', 'number with text' => "{$id}abc", 'decimal' => "{$id}.0",
        ] as $label => $value) {
            $this->post($this->url(), ['coupon_id' => $value])->assertRedirect()->assertSessionHasErrors('coupon_id');
            $this->assertSame(0, CouponIssuance::count(), "{$label}: nothing issued");
        }
        foreach (['JSON object' => ['id' => $id], 'JSON array' => [$id], 'JSON text' => 'abc'] as $label => $value) {
            $this->postJson($this->url(), ['coupon_id' => $value])->assertStatus(422)->assertJsonValidationErrors('coupon_id');
            $this->assertSame(0, CouponIssuance::count(), "{$label}: nothing issued");
        }
        $this->assertSame(0, $this->ten->fresh()->times_issued);
    }

    /** I2 */
    public function test_a_valid_coupon_is_issued_once_and_a_second_active_issuance_is_refused(): void
    {
        // the profile's form sends the selected id as text
        $this->post($this->url(), ['coupon_id' => (string) $this->ten->id])
            ->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('success', 'Coupon TEN issued to Asha.');
        $issuance = CouponIssuance::sole();
        $this->assertSame([$this->ten->id, $this->asha->id, null], [$issuance->coupon_id, $issuance->customer_id, $issuance->used_at]);
        $this->assertSame(now()->addDays(30)->toDateString(), $issuance->expires_at->toDateString());
        $this->assertSame(1, $this->ten->fresh()->times_issued);

        // the same coupon again while that issuance is active: refused, nothing written
        foreach ([(string) $this->ten->id, $this->ten->id] as $again) {
            $this->post($this->url(), ['coupon_id' => $again])
                ->assertSessionHasErrors(['coupon_id' => 'This customer already has an active issuance for that coupon.']);
        }
        $this->assertSame(1, CouponIssuance::count());
        $this->assertSame(1, $this->ten->fresh()->times_issued);
    }

    /** I3 */
    public function test_an_inactive_coupon_another_stores_coupon_and_unknown_ids_are_refused(): void
    {
        foreach (['inactive' => $this->inactive->id, "another store's" => $this->otherStores->id, 'unknown' => 999999, 'zero' => 0, 'negative' => -1] as $label => $id) {
            $this->post($this->url(), ['coupon_id' => (string) $id])
                ->assertSessionHasErrors(['coupon_id' => 'The selected coupon id is invalid.']);
            $this->assertSame(0, CouponIssuance::count(), "{$label}: nothing issued");
        }
        $this->post($this->url(), ['coupon_id' => ''])->assertSessionHasErrors('coupon_id');
        $this->post($this->url(), [])->assertSessionHasErrors('coupon_id');
        $this->assertSame([0, 0], [$this->inactive->fresh()->times_issued, $this->otherStores->fresh()->times_issued]);
    }

    // ------------------------------------------------------------------ NR-3: permissions

    /** I4 */
    public function test_issuing_needs_customers_read_as_well_as_coupons_update(): void
    {
        foreach (['coupons only' => ['coupons.read', 'coupons.update'], 'customers only' => ['customers.read', 'customers.update', 'coupons.read']] as $who => $permissions) {
            $this->actingAs($this->member('employee', $permissions, str_replace(' ', '-', $who) . '@test.local'));
            $response = $this->post($this->url(), ['coupon_id' => (string) $this->ten->id])->assertForbidden();
            $this->assertStringNotContainsString('Asha', $response->getContent(), "{$who}: the customer's name is not shown");
            $this->assertNull(session('success'));
            $this->assertSame(0, CouponIssuance::count(), "{$who}: nothing issued");
        }
        $this->assertSame(0, $this->ten->fresh()->times_issued);

        $this->actingAs($this->member('employee', ['customers.read', 'coupons.update'], 'both@test.local'));
        $this->post($this->url(), ['coupon_id' => (string) $this->ten->id])->assertSessionHas('success', 'Coupon TEN issued to Asha.');
        $this->assertSame(1, CouponIssuance::count());
    }

    // ------------------------------------------------------------------ FA-L11: simultaneous submissions

    /** I5 */
    public function test_the_check_and_the_issue_run_in_one_transaction_after_the_customer_row_lock(): void
    {
        $statements = [];
        DB::listen(function (QueryExecuted $q) use (&$statements) {
            $statements[] = [$q->sql, DB::transactionLevel()];
        });
        $this->post($this->url(), ['coupon_id' => (string) $this->ten->id])->assertSessionHas('success');

        $find = fn (string $pattern) => collect($statements)->search(fn ($s) => preg_match($pattern, $s[0]) === 1);
        $lock = $find('/^select "id" from "customers" where "customers"\."store_id" = \? .*"customers"\."id" = \?/');
        $check = $find('/^select exists\(select \* from "coupon_issuances"/');
        $insert = $find('/^insert into "coupon_issuances"/');
        $counter = $find('/^update "coupons" set "times_issued"/');
        $this->assertNotFalse($lock, 'the customer row is locked');
        $this->assertTrue($lock < $check && $check < $insert && $insert < $counter, 'lock, then check, then issue');
        foreach ([$lock, $check, $insert, $counter] as $i) {
            $this->assertSame(1, $statements[$i][1], "inside the transaction: {$statements[$i][0]}");
        }
    }

    /** I6 */
    public function test_a_submission_waiting_for_the_lock_sees_the_coupon_issued_by_the_other_and_is_refused(): void
    {
        // the other submission (another tab / staff member) issues the coupon and commits while this one waits for the
        // customer lock: once granted, this one's check sees it
        $this->onFirstQuery('/^select "id" from "customers" where "customers"\."store_id" = \?/', function () {
            app(CouponService::class)->issue($this->ten, $this->asha);
        });

        $this->post($this->url(), ['coupon_id' => (string) $this->ten->id])
            ->assertSessionHasErrors(['coupon_id' => 'This customer already has an active issuance for that coupon.']);
        $this->assertSame(1, CouponIssuance::count(), 'issued once, not twice');
        $this->assertSame(1, $this->ten->fresh()->times_issued);
    }

    /** I7 */
    public function test_a_deadlock_is_retried_and_the_coupon_issued_once(): void
    {
        $this->onFirstQuery('/^insert into "coupon_issuances"/', fn () => throw new \PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction'));

        $this->post($this->url(), ['coupon_id' => (string) $this->ten->id])->assertSessionHas('success', 'Coupon TEN issued to Asha.');
        $this->assertSame(1, CouponIssuance::count(), 'the first attempt was rolled back');
        $this->assertSame(1, $this->ten->fresh()->times_issued);
    }

    /** I8 */
    public function test_after_three_deadlocks_nothing_is_issued(): void
    {
        $attempts = 0;
        DB::listen(function (QueryExecuted $q) use (&$attempts) {
            if (preg_match('/^select "id" from "customers" where "customers"\."store_id" = \?/', $q->sql)) {
                $attempts++;
                throw new \PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction');
            }
        });

        $this->post($this->url(), ['coupon_id' => (string) $this->ten->id])->assertStatus(500);
        $this->assertSame(3, $attempts, 'three attempts, like the order transactions');
        $this->assertSame([0, 0], [CouponIssuance::count(), $this->ten->fresh()->times_issued]);
    }

    /** I9 */
    public function test_a_customer_deleted_while_the_coupon_is_being_issued_gets_404_and_nothing(): void
    {
        // deleted after the page's request reached the server (the coupon is being validated) - before the lock
        $this->onFirstQuery('/from "coupons" where "id" = \?/', fn () => Customer::whereKey($this->asha->id)->update(['deleted_at' => now()]));

        $this->post($this->url(), ['coupon_id' => (string) $this->ten->id])->assertNotFound();
        $this->assertSame([0, 0], [CouponIssuance::count(), $this->ten->fresh()->times_issued]);
    }

    // ------------------------------------------------------------------ helpers

    /** Runs $then right after the first query matching $pattern (once). */
    private function onFirstQuery(string $pattern, \Closure $then): void
    {
        $fired = false;
        DB::listen(function (QueryExecuted $q) use (&$fired, $pattern, $then) {
            if (!$fired && preg_match($pattern, $q->sql)) {
                $fired = true;
                $then();
            }
        });
    }
}
