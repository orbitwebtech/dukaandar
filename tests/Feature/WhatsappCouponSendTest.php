<?php

namespace Tests\Feature;

use App\Models\Coupon;
use App\Models\CouponIssuance;
use App\Models\Customer;
use App\Models\Store;
use App\Models\StoreUser;
use App\Models\User;
use App\Models\WhatsappMessage;
use App\Services\CouponService;
use App\Services\WhatsApp\WhatsappSender;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\FakesWhatsappCloudApi;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * WhatsApp W4: an issued coupon is sent from the store's connected number with the approved coupon template - from the
 * Customers page's coupon list and the order page's "Coupons issued to this customer". Only an active (unused, unexpired)
 * issuance of this customer and this store; the permissions of "Issue Coupon" (coupons.update + customers.read). Meta's
 * API is faked.
 */
class WhatsappCouponSendTest extends TestCase
{
    use StockLedgerFixtures, FakesWhatsappCloudApi;

    private Coupon $coupon;
    private CouponIssuance $issuance;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedgerFixtures();
        $this->configureMeta();
        $this->travelTo('2026-12-11 10:00:00');
        $this->coupon = Coupon::create(['store_id' => $this->store->id, 'name' => 'Festive', 'code' => 'FEST10', 'active' => true,
            'discount_type' => 'percent', 'discount_value' => 10, 'min_order_value' => 500, 'valid_days' => 30]);
        $this->issuance = app(CouponService::class)->issue($this->coupon, $this->customer);
        // 20:00 UTC is 01:30 the next day in the shop's time zone (Asia/Kolkata)
        $this->issuance->update(['expires_at' => '2026-12-31 20:00:00']);
        $this->connectedAccount($this->store);
        $this->templates($this->store);
        $this->fakeMeta();
    }

    private function send(?CouponIssuance $issuance = null, ?Customer $customer = null)
    {
        return $this->post("{$this->s()}/customers/" . ($customer ?? $this->customer)->id . '/coupons/' . ($issuance ?? $this->issuance)->id . '/whatsapp');
    }

    private function props(string $path): array
    {
        return json_decode(json_encode($this->get("{$this->s()}/{$path}")->assertOk()->viewData('page')['props']), true);
    }

    public function test_the_coupon_template_is_sent_with_the_code_discount_and_the_shops_expiry_date(): void
    {
        $this->send()->assertSessionHas('success')->assertSessionMissing('error');

        $request = $this->sent('POST', self::PHONE . '/messages')->sole();
        $this->assertSame('919999999991', $request['to']);
        $this->assertSame(['name' => 'dukaandar_coupon', 'language' => ['code' => 'en'], 'components' => [
            ['type' => 'body', 'parameters' => [
                ['type' => 'text', 'text' => 'Asha'], ['type' => 'text', 'text' => 'Ledger Store'], ['type' => 'text', 'text' => 'FEST10'],
                ['type' => 'text', 'text' => '10% off on orders of ₹500 or more'], ['type' => 'text', 'text' => '1 Jan 2027'],
            ]],
        ]], $request['template']);
        $this->assertCount(0, $this->sent('POST', self::PHONE . '/media'), 'nothing is uploaded');

        $message = WhatsappMessage::sole();
        $this->assertSame(['sent', 'coupon', $this->issuance->id, $this->customer->id, null, $this->owner->id],
            [$message->status, $message->purpose, $message->coupon_issuance_id, $message->customer_id, $message->order_id, $message->user_id]);
        $this->assertNull($this->issuance->fresh()->used_at, 'sending a coupon does not use it');
    }

    public function test_the_discount_wording_for_flat_and_fractional_coupons(): void
    {
        $this->coupon->update(['discount_type' => 'flat', 'discount_value' => 1000, 'min_order_value' => 0]);
        $this->assertSame('₹1,000 off', WhatsappSender::couponParams($this->store, $this->customer, $this->issuance->fresh('coupon'))[3]);

        $this->coupon->update(['discount_type' => 'percent', 'discount_value' => 12.5, 'min_order_value' => 99.5]);
        $this->assertSame('12.5% off on orders of ₹99.50 or more', WhatsappSender::couponParams($this->store, $this->customer, $this->issuance->fresh('coupon'))[3]);
    }

    public function test_a_used_or_expired_coupon_is_not_sent(): void
    {
        $this->issuance->update(['used_at' => now()]);
        $this->send()->assertSessionHas('error', 'This coupon has already been used.');

        $this->issuance->update(['used_at' => null, 'expires_at' => now()->subMinute()]);
        $this->send()->assertSessionHas('error', 'This coupon has expired.');

        $this->assertSame(0, WhatsappMessage::count());
        $this->assertCount(0, Http::recorded());
    }

    public function test_only_an_issuance_of_this_customer_and_this_store_can_be_sent(): void
    {
        $ravis = app(CouponService::class)->issue($this->coupon, $this->customer2);
        $this->send($ravis)->assertNotFound();

        $other = Store::create(['organization_id' => $this->store->organization_id, 'name' => 'Other', 'slug' => 'other-store', 'status' => 'active']);
        $otherCoupon = Coupon::create(['store_id' => $other->id, 'name' => 'B', 'code' => 'BCODE', 'active' => true,
            'discount_type' => 'flat', 'discount_value' => 10, 'min_order_value' => 0, 'valid_days' => 30]);
        $this->send(app(CouponService::class)->issue($otherCoupon, $this->customer))->assertNotFound();

        $this->assertSame(0, WhatsappMessage::count());
    }

    public function test_a_deleted_customer_is_never_messaged(): void
    {
        $this->customer->delete();

        $this->send()->assertNotFound();
        $this->assertSame(0, WhatsappMessage::count());
        $this->assertCount(0, Http::recorded());
    }

    public function test_without_an_approved_template_or_while_the_coupon_is_being_sent_nothing_more_is_sent(): void
    {
        $this->templates($this->store, ['coupon' => 'PENDING']);
        $this->send()->assertSessionHas('error', fn ($m) => str_contains($m, 'not approved') && str_contains($m, 'pending'));
        $this->assertSame(0, WhatsappMessage::count());

        $this->templates($this->store);
        WhatsappMessage::create(['store_id' => $this->store->id, 'purpose' => 'coupon', 'coupon_issuance_id' => $this->issuance->id,
            'customer_id' => $this->customer->id, 'to_wa_id' => '919999999991', 'template_name' => 'dukaandar_coupon', 'language' => 'en']);
        $this->send()->assertSessionHas('error', fn ($m) => str_contains($m, 'already being sent'));
        $this->assertSame(1, WhatsappMessage::count());
        $this->assertCount(0, Http::recorded());
    }

    public function test_it_needs_the_permissions_of_issue_coupon(): void
    {
        $user = fn (string $email, array $permissions) => tap(User::create(['organization_id' => $this->owner->organization_id,
            'system_role' => 'member', 'email_verified_at' => now(), 'name' => $email, 'email' => $email, 'password' => 'password']),
            fn ($u) => StoreUser::create(['store_id' => $this->store->id, 'user_id' => $u->id, 'role' => 'employee', 'permissions' => $permissions]));

        $this->actingAs($user('readers@test.local', ['customers.read', 'customers.update']));
        $this->send()->assertForbidden();
        $this->actingAs($user('coupons@test.local', ['coupons.update']));
        $this->send()->assertForbidden();

        $both = $user('both@test.local', ['coupons.update', 'customers.read']);
        $this->actingAs($both);
        $this->send()->assertSessionHas('success');
        $this->assertSame($both->id, WhatsappMessage::sole()->user_id);
    }

    public function test_the_customer_and_order_pages_show_the_preview_and_each_coupons_status(): void
    {
        $panel = $this->props("customers/{$this->customer->id}")['whatsapp'];
        $this->assertSame('APPROVED', $panel['templates']['coupon']);
        $this->assertSame("Hi Asha, here is a special coupon from Ledger Store for your next purchase.\n\nCoupon code: FEST10\n"
            . "Discount: 10% off on orders of ₹500 or more\nValid until: 1 Jan 2027\n\nShow this code when you order. See you soon!",
            $panel['coupons']['previews'][$this->issuance->id]);
        $this->assertSame([], $panel['coupons']['messages']);

        $this->send();
        $this->assertSame('sent', $this->props("customers/{$this->customer->id}")['whatsapp']['coupons']['messages'][$this->issuance->id]['status']);

        $order = $this->createOrder([$this->line($this->cap, 1)]);
        $orderPanel = $this->props("orders/{$order->id}")['whatsapp'];
        $this->assertSame('sent', $orderPanel['coupons']['messages'][$this->issuance->id]['status']);
        $this->assertArrayHasKey($this->issuance->id, $orderPanel['coupons']['previews']);

        $this->issuance->update(['used_at' => now()]);
        $panel = $this->props("customers/{$this->customer->id}")['whatsapp'];
        $this->assertSame([], $panel['coupons']['previews'], 'a used coupon has nothing to send');
        $this->assertSame('sent', $panel['coupons']['messages'][$this->issuance->id]['status'], 'its last message is still shown');
    }

    public function test_without_a_connection_the_customer_page_keeps_its_old_buttons(): void
    {
        $this->store->whatsappAccount->delete();
        $this->assertNull($this->props("customers/{$this->customer->id}")['whatsapp']);

        $this->send()->assertSessionHas('error', fn ($m) => str_contains($m, 'Connect WhatsApp'));
    }
}
