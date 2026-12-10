<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Order;
use Illuminate\Support\Carbon;
use Tests\Concerns\BuildsIsolatedSqliteSchema;
use Tests\Concerns\CustomerSectionFixtures;
use Tests\TestCase;

/**
 * Customers review FA-L8 (Option A, approved 2026-12-10): "Mark as Reviewed" (POST customers/{customer}/toggle-reviewed)
 * SETS the status the page asks for instead of toggling it - a double-click, a second tab or a page opened before
 * someone else marked the customer used to clear the mark. `reviewed` true marks and keeps an existing review date,
 * false clears, a repeated request changes nothing, and a request without `reviewed` (a page loaded before the change)
 * marks - it never clears. The route, its name and its permission (customers.update) are unchanged; the buttons send the
 * state and are disabled while the request runs (checked on the rendered pages by the SSR harness).
 */
class CustomerMarkReviewedTest extends TestCase
{
    use BuildsIsolatedSqliteSchema;
    use CustomerSectionFixtures;

    private Customer $asha;
    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCustomerSection();
        $this->asha = $this->customer('Asha', '9876543210');
        $this->order = $this->placeOrder($this->asha, 1, 'delivered');
        Carbon::setTestNow('2026-12-10 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function mark(array $data = [], ?string $from = null)
    {
        $request = $from ? $this->from($from) : $this;

        return $request->post(self::A . "/customers/{$this->asha->id}/toggle-reviewed", $data);
    }

    private function reviewedAt(): ?string
    {
        return $this->asha->fresh()->reviewed_at?->toDateTimeString();
    }

    /** M1 */
    public function test_a_double_click_marks_once_and_keeps_the_first_review_date(): void
    {
        $this->mark(['reviewed' => true])->assertRedirect()->assertSessionHas('success', 'Marked Asha as reviewed.');
        $this->assertSame('2026-12-10 10:00:00', $this->reviewedAt());
        $updatedAt = $this->asha->fresh()->updated_at->toDateTimeString();

        Carbon::setTestNow('2026-12-10 10:00:01');
        $this->mark(['reviewed' => true])->assertRedirect()->assertSessionHas('success', 'Asha is already marked as reviewed.');
        $this->assertSame('2026-12-10 10:00:00', $this->reviewedAt(), 'still marked, the review date kept');
        $this->assertSame($updatedAt, $this->asha->fresh()->updated_at->toDateTimeString(), 'nothing written');
    }

    /** M2 */
    public function test_a_stale_page_never_clears_a_mark_made_by_someone_else(): void
    {
        // staff A marks the customer on the profile
        $this->mark(['reviewed' => true]);
        Carbon::setTestNow('2026-12-11 09:30:00');

        // staff B's order page, opened before that, still shows the reminder's "Mark as reviewed"
        $orderPage = self::A . "/orders/{$this->order->id}";
        $this->actingAs($this->member('employee', null, 'staff-b@test.local'));
        $this->mark(['reviewed' => true], $orderPage)->assertRedirect($orderPage)->assertSessionHas('success', 'Asha is already marked as reviewed.');
        $this->assertSame('2026-12-10 10:00:00', $this->reviewedAt());

        // ... and a page loaded before this change sends no `reviewed` at all: it marks, it never clears
        $this->mark([], $orderPage)->assertRedirect($orderPage)->assertSessionHas('success', 'Asha is already marked as reviewed.');
        $this->assertSame('2026-12-10 10:00:00', $this->reviewedAt());
    }

    /** M3 */
    public function test_an_empty_request_from_an_older_page_marks_the_customer(): void
    {
        $this->mark()->assertRedirect()->assertSessionHas('success', 'Marked Asha as reviewed.');
        $this->assertSame('2026-12-10 10:00:00', $this->reviewedAt());

        Carbon::setTestNow('2026-12-10 11:00:00');
        $this->mark()->assertSessionHas('success', 'Asha is already marked as reviewed.');
        $this->mark();
        $this->assertSame('2026-12-10 10:00:00', $this->reviewedAt(), 'repeated empty requests never clear it');
    }

    /** M4 */
    public function test_unmarking_is_explicit_and_repeated_mark_and_unmark_requests_are_harmless(): void
    {
        $this->mark(['reviewed' => true]);

        $this->mark(['reviewed' => false])->assertSessionHas('success', 'Cleared review status for Asha.');
        $this->assertNull($this->reviewedAt());
        $this->mark(['reviewed' => false])->assertSessionHas('success', 'Asha is not marked as reviewed.');
        $this->assertNull($this->reviewedAt(), 'a second unmark changes nothing');

        // marked again later: a new review date
        Carbon::setTestNow('2026-12-12 08:00:00');
        $this->mark(['reviewed' => true])->assertSessionHas('success', 'Marked Asha as reviewed.');
        $this->assertSame('2026-12-12 08:00:00', $this->reviewedAt());

        // the form-encoded forms "1" / "0" mean the same
        $this->mark(['reviewed' => '0']);
        $this->assertNull($this->reviewedAt());
        $this->mark(['reviewed' => '1']);
        $this->assertSame('2026-12-12 08:00:00', $this->reviewedAt());
    }

    /** M5 */
    public function test_an_invalid_reviewed_value_is_refused_and_changes_nothing(): void
    {
        foreach ([null, '2026-12-10 10:00:00'] as $reviewedAt) {
            Customer::whereKey($this->asha->id)->update(['reviewed_at' => $reviewedAt]);
            foreach (['yes', 'abc', '2', ['1'], ''] as $value) {
                $this->mark(['reviewed' => $value])->assertSessionHasErrors('reviewed');
                $this->assertSame($reviewedAt, $this->reviewedAt(), json_encode($value) . ': unchanged');
            }
        }
    }

    /** M6 */
    public function test_marking_and_unmarking_still_need_customers_update(): void
    {
        foreach ([null, '2026-12-10 10:00:00'] as $reviewedAt) {
            Customer::whereKey($this->asha->id)->update(['reviewed_at' => $reviewedAt]);
            foreach ([['orders.read', 'orders.update'], ['customers.read', 'customers.create', 'customers.delete']] as $i => $permissions) {
                $this->actingAs($this->member('employee', $permissions, 'no-update-' . md5(json_encode([$reviewedAt, $i])) . '@test.local'));
                foreach ([['reviewed' => true], ['reviewed' => false], []] as $data) {
                    $this->mark($data)->assertForbidden();
                    $this->assertSame($reviewedAt, $this->reviewedAt(), implode(',', $permissions) . ': unchanged');
                }
            }
        }
        // a deleted customer can't be marked (404, as before)
        $this->actingAs($this->owner);
        $this->asha->delete();
        $this->mark(['reviewed' => true])->assertNotFound();
    }
}
