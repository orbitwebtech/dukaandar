<?php

namespace Tests\Feature;

use App\Models\Coupon;
use App\Models\Order;
use App\Models\StoreUser;
use App\Models\User;
use App\Models\WhatsappMessage;
use App\Services\WhatsApp\AutoSend;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\FakesWhatsappCloudApi;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * WhatsApp W5: the automatic messages behind the two Settings -> WhatsApp switches (turned on by a new connection) - the invoice
 * when an order is created Confirmed / Delivered, a coupon when it is issued. The review request is never automatic
 * (user decision 2026-12-15; the order page's button sends it - WhatsappReviewSendTest). Sent only after the save
 * commits, and never in the way of an order: a refusal or Meta error leaves the save exactly as without WhatsApp.
 * Meta's API is faked.
 */
class WhatsappAutoSendTest extends TestCase
{
    use StockLedgerFixtures, FakesWhatsappCloudApi;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedgerFixtures();
        $this->configureMeta();
        $this->store->setSetting('google_review_link', 'https://g.page/r/ledger-store/review');
        $this->connectedAccount($this->store);
        $this->templates($this->store);
        $this->fakeMeta();
    }

    private function switches(bool $invoice = false, bool $coupon = false)
    {
        return $this->post("{$this->s()}/settings/whatsapp/auto-send", compact('invoice', 'coupon'));
    }

    private function purposes(): array
    {
        return WhatsappMessage::orderBy('id')->pluck('purpose')->all();
    }

    // Without a saved switch nothing is sent (a store connected by the signup has both on: WhatsappConnectTest)
    public function test_nothing_is_sent_without_a_saved_switch(): void
    {
        $this->assertSame(['invoice' => false, 'coupon' => false],
            $this->get("{$this->s()}/settings")->assertOk()->viewData('page')['props']['whatsapp']['auto']);

        $order = $this->createOrder([$this->line($this->cap, 1)]);
        $this->quick($this->createOrder([$this->line($this->cap, 1)], ['status' => 'confirmed']), 'delivered');
        $this->post("{$this->s()}/customers/{$this->customer->id}/issue-coupon", ['coupon_id' => $this->coupon()->id])->assertSessionHas('success');

        $this->assertSame([], $this->purposes());
        $this->assertCount(0, Http::recorded());
        $this->assertFalse((bool) $order->fresh()->invoice_sent);
    }

    public function test_the_switches_are_saved_and_need_settings_update(): void
    {
        $this->switches(invoice: true)->assertSessionHas('success');
        $this->assertSame(['invoice' => true, 'coupon' => false],
            $this->get("{$this->s()}/settings")->viewData('page')['props']['whatsapp']['auto']);
        $this->assertSame('1', $this->store->getSetting('whatsapp_auto_invoice'));
        $this->assertSame('0', $this->store->getSetting('whatsapp_auto_coupon'));

        // there is no review switch: a sent 'review' is ignored and never saved
        $this->post("{$this->s()}/settings/whatsapp/auto-send", ['invoice' => true, 'coupon' => true, 'review' => true])->assertSessionHas('success');
        $this->assertNull($this->store->getSetting('whatsapp_auto_review'));

        $this->post("{$this->s()}/settings/whatsapp/auto-send", ['invoice' => true])->assertSessionHasErrors(['coupon']);

        $staff = User::create(['organization_id' => $this->owner->organization_id, 'system_role' => 'member', 'email_verified_at' => now(),
            'name' => 'Staff', 'email' => 'staff@test.local', 'password' => 'password']);
        StoreUser::create(['store_id' => $this->store->id, 'user_id' => $staff->id, 'role' => 'employee', 'permissions' => ['settings.read', 'orders.update']]);
        $this->actingAs($staff);
        $this->switches()->assertForbidden();
        $this->assertSame('1', $this->store->getSetting('whatsapp_auto_invoice'));
    }

    public function test_the_invoice_goes_out_for_a_new_confirmed_or_delivered_order_only(): void
    {
        $this->switches(invoice: true);

        $delivered = $this->createOrder([$this->line($this->cap, 1)]);
        $confirmed = $this->createOrder([$this->line($this->cap, 1)], ['status' => 'confirmed']);
        $draft = $this->createOrder([$this->line($this->cap, 1)], ['status' => 'draft']);
        $this->quick($draft, 'confirmed'); // not a new order: the invoice is sent by hand

        $this->assertSame([$delivered->id, $confirmed->id], WhatsappMessage::orderBy('id')->pluck('order_id')->all());
        $this->assertSame(['invoice', 'invoice'], $this->purposes());
        $this->assertSame(['sent', 'sent'], WhatsappMessage::pluck('status')->all());
        $this->assertTrue((bool) $delivered->fresh()->invoice_sent);
        $this->assertFalse((bool) $draft->fresh()->invoice_sent);
        $this->assertCount(2, $this->sent('POST', self::PHONE . '/media'), 'each PDF uploaded');
    }

    public function test_the_review_request_is_never_sent_automatically_only_by_the_order_page_button(): void
    {
        $this->switches(invoice: true, coupon: true);
        $this->store->setSetting('whatsapp_auto_review', '1'); // an old switch row from before the decision is ignored

        $created = $this->createOrder([$this->line($this->cap, 1)]);                       // created as Delivered
        $quick = $this->createOrder([$this->line($this->cap, 1)], ['status' => 'confirmed']);
        $this->quick($quick, 'delivered')->assertSessionHas('success');                     // the status dropdown
        $edited = $this->createOrder([$this->line($this->cap, 1)], ['status' => 'confirmed']);
        $this->put("{$this->s()}/orders/{$edited->id}", $this->orderPayload([$this->line($this->cap, 1)]))->assertSessionHasNoErrors(); // the edit form

        $this->assertSame(['invoice', 'invoice', 'invoice'], $this->purposes(), 'only the invoices of the three new orders');

        // the order page button still sends it
        $this->post("{$this->s()}/orders/{$quick->id}/whatsapp/review")->assertSessionHas('success');
        $this->assertSame(['invoice', 'invoice', 'invoice', 'review'], $this->purposes());
        $this->assertSame('dukaandar_review_request', $this->sent('POST', self::PHONE . '/messages')->last()['template']['name']);
    }

    public function test_a_coupon_goes_out_when_issued_by_hand_or_automatically(): void
    {
        $this->switches(coupon: true);

        $this->post("{$this->s()}/customers/{$this->customer->id}/issue-coupon", ['coupon_id' => $this->coupon()->id])->assertSessionHas('success');
        $auto = Coupon::create(['store_id' => $this->store->id, 'name' => 'Auto', 'code' => 'AUTO', 'discount_type' => 'flat', 'discount_value' => 50,
            'min_order_value' => 0, 'valid_days' => 30, 'auto_send_threshold' => 1, 'active' => true]);
        $this->createOrder([$this->line($this->cap, 1)], ['customer_id' => $this->customer2->id]);

        $messages = WhatsappMessage::orderBy('id')->get();
        $this->assertSame(['coupon', 'coupon'], $messages->pluck('purpose')->all());
        $this->assertSame([$this->customer->id, $this->customer2->id], $messages->pluck('customer_id')->all());
        $this->assertSame($auto->id, \App\Models\CouponIssuance::find($messages[1]->coupon_issuance_id)->coupon_id);
        $this->assertSame(['FEST10', 'AUTO'], $this->sent('POST', self::PHONE . '/messages')
            ->map(fn ($r) => $r['template']['components'][0]['parameters'][2]['text'])->all());
    }

    public function test_a_refusal_or_a_meta_error_never_gets_in_the_way_of_the_order(): void
    {
        $this->switches(invoice: true, coupon: true);

        // template not approved: nothing sent, the order is saved as usual
        $this->templates($this->store, ['invoice' => 'PENDING']);
        $first = $this->createOrder([$this->line($this->cap, 1)]);
        $this->assertSame([], $this->purposes());
        $this->assertFalse((bool) $first->fresh()->invoice_sent);

        // Meta down: the order is still created; the message is saved as failed with the reason
        $this->templates($this->store);
        $this->fakeMeta(['POST ' . self::PHONE . '/messages' => Http::response(['error' => ['message' => 'Service unavailable', 'code' => 2]], 503)]);
        $this->post($this->s() . '/orders', $this->orderPayload([$this->line($this->cap, 1)]))
            ->assertSessionHasNoErrors()->assertSessionHas('success', 'Order created successfully.');
        $this->assertSame(['failed'], WhatsappMessage::where('order_id', Order::max('id'))->pluck('status')->all());
        $this->assertSame(8, $this->cap->fresh()->stock_qty, 'both orders saved and delivered');
    }

    public function test_nothing_is_sent_when_the_save_is_rolled_back(): void
    {
        $this->switches(invoice: true, coupon: true);
        $order = $this->createOrder([$this->line($this->cap, 1)]);
        WhatsappMessage::query()->delete();
        $this->fakeMeta(); // count Meta requests from here

        try {
            DB::transaction(function () use ($order) {
                AutoSend::orderCreated($this->store, $order);
                AutoSend::couponsIssued($this->store, $this->customer, [app(\App\Services\CouponService::class)->issue($this->coupon(), $this->customer)]);
                throw new \RuntimeException('refused');
            });
        } catch (\RuntimeException) {
        }

        $this->assertSame(0, WhatsappMessage::count());
        $this->assertCount(0, $this->sent('POST', self::PHONE . '/messages'), 'nothing reached Meta for a save that was rolled back');
    }

    private function coupon(): Coupon
    {
        return Coupon::firstOrCreate(['store_id' => $this->store->id, 'code' => 'FEST10'], ['name' => 'Festive', 'active' => true,
            'discount_type' => 'percent', 'discount_value' => 10, 'min_order_value' => 0, 'valid_days' => 30]);
    }
}
