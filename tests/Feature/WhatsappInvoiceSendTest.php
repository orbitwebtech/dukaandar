<?php

namespace Tests\Feature;

use App\Jobs\SendWhatsappMessage;
use App\Models\Order;
use App\Models\Store;
use App\Models\StoreUser;
use App\Models\User;
use App\Models\WhatsappMessage;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\FakesWhatsappCloudApi;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * WhatsApp W2: "Send on WhatsApp" on the order page sends the invoice PDF from the store's connected number with the
 * approved invoice template. Checked before anything is saved (connected, template approved, customer has a number, not
 * already being sent); the message row is claimed before the Graph call (never sent twice); a failure is saved with a
 * reason the shop owner can act on and is never retried by itself. Meta's API is faked.
 */
class WhatsappInvoiceSendTest extends TestCase
{
    use StockLedgerFixtures, FakesWhatsappCloudApi;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedgerFixtures();
        $this->configureMeta();
        $this->order = $this->createOrder([$this->line($this->cap, 1)]);
    }

    private function send(?Order $order = null)
    {
        return $this->post("{$this->s()}/orders/" . ($order ?? $this->order)->id . '/whatsapp/invoice');
    }

    private function panel(): ?array
    {
        return $this->get("{$this->s()}/orders/{$this->order->id}")->assertOk()->viewData('page')['props']['whatsapp'];
    }

    public function test_the_invoice_pdf_is_uploaded_and_sent_with_the_approved_template(): void
    {
        $this->connectedAccount($this->store);
        $this->templates($this->store);
        $this->fakeMeta();

        $this->send()->assertSessionHas('success')->assertSessionMissing('error');

        $upload = $this->sent('POST', self::PHONE . '/media')->first();
        $this->assertNotNull($upload, 'the PDF is uploaded to the store\'s number');
        $this->assertStringContainsString('%PDF', $upload->body(), 'the real invoice PDF');
        $this->assertStringContainsString('filename="Invoice-' . $this->order->order_number . '.pdf"', $upload->body());

        $request = $this->sent('POST', self::PHONE . '/messages')->sole();
        $this->assertSame('Bearer store-token-123', $request->header('Authorization')[0]);
        $this->assertSame('919999999991', $request['to'], 'the digits the wa.me link uses');
        $this->assertSame(['name' => 'dukaandar_invoice', 'language' => ['code' => 'en'], 'components' => [
            ['type' => 'header', 'parameters' => [['type' => 'document', 'document' => ['id' => 'media-1', 'filename' => 'Invoice-' . $this->order->order_number . '.pdf']]]],
            ['type' => 'body', 'parameters' => [
                ['type' => 'text', 'text' => 'Asha'], ['type' => 'text', 'text' => 'Ledger Store'], ['type' => 'text', 'text' => $this->order->order_number],
            ]],
        ]], $request['template']);

        $message = WhatsappMessage::sole();
        $this->assertSame(['sent', 'invoice', $this->order->id, $this->customer->id, $this->owner->id, 1],
            [$message->status, $message->purpose, $message->order_id, $message->customer_id, $message->user_id, $message->attempts]);
        $this->assertStringStartsWith('wamid.', $message->wamid);
        $this->assertNotNull($message->sent_at);
        $this->assertTrue($this->order->fresh()->invoice_sent, 'counts as sent, like the wa.me button');
    }

    public function test_the_shop_name_setting_is_used_and_values_never_carry_new_lines(): void
    {
        $this->connectedAccount($this->store);
        $this->templates($this->store);
        $this->store->setSetting('shop_name', "Asha's\n  Boutique");
        $this->customer->update(['name' => "Asha\tPatel"]);
        $this->fakeMeta();

        $this->send()->assertSessionHas('success');

        $params = collect($this->sent('POST', self::PHONE . '/messages')->sole()['template']['components'][1]['parameters'])->pluck('text')->all();
        $this->assertSame(['Asha Patel', "Asha's Boutique", $this->order->order_number], $params);
    }

    public function test_nothing_is_saved_or_sent_when_the_store_is_not_connected_or_the_template_is_not_approved(): void
    {
        $this->fakeMeta();
        $this->send()->assertSessionHas('error', fn ($m) => str_contains($m, 'Connect WhatsApp'));

        $this->connectedAccount($this->store, ['status' => 'pending']);
        $this->templates($this->store);
        $this->send()->assertSessionHas('error', fn ($m) => str_contains($m, 'Connect WhatsApp'));

        $this->store->whatsappAccount()->update(['status' => 'connected']);
        $this->templates($this->store, ['invoice' => 'PENDING']);
        $this->send()->assertSessionHas('error', fn ($m) => str_contains($m, 'not approved') && str_contains($m, 'pending'));

        $this->assertSame(0, WhatsappMessage::count());
        $this->assertCount(0, Http::recorded());
        $this->assertFalse((bool) $this->order->fresh()->invoice_sent);
    }

    public function test_a_customer_without_a_number_is_refused(): void
    {
        $this->connectedAccount($this->store);
        $this->templates($this->store);
        DB::table('customers')->where('id', $this->customer->id)->update(['whatsapp' => '']);
        $this->fakeMeta();

        $this->send()->assertSessionHas('error', fn ($m) => str_contains($m, 'no WhatsApp number'));
        $this->assertSame(0, WhatsappMessage::count());
    }

    public function test_a_second_click_while_the_first_is_being_sent_is_refused_and_the_job_never_sends_twice(): void
    {
        $this->connectedAccount($this->store);
        $this->templates($this->store);
        $this->fakeMeta();
        $waiting = WhatsappMessage::create(['store_id' => $this->store->id, 'purpose' => 'invoice', 'order_id' => $this->order->id,
            'to_wa_id' => '919999999991', 'template_name' => 'dukaandar_invoice', 'language' => 'en', 'params' => ['Asha', 'Ledger Store', 'X']]);

        $this->send()->assertSessionHas('error', fn ($m) => str_contains($m, 'already being sent'));
        $this->assertSame(1, WhatsappMessage::count());

        SendWhatsappMessage::dispatchSync($waiting->id);
        SendWhatsappMessage::dispatchSync($waiting->id);
        $this->assertCount(1, $this->sent('POST', self::PHONE . '/messages'), 'claimed once: sent once');
        $this->assertSame('sent', $waiting->fresh()->status);

        $this->send()->assertSessionHas('success', null, 'once it has been sent, sending again is the user\'s choice');
        $this->assertSame(2, WhatsappMessage::count());
    }

    public function test_a_meta_refusal_is_saved_with_a_reason_and_shown_on_the_order_page(): void
    {
        $this->connectedAccount($this->store);
        $this->templates($this->store);
        $this->fakeMeta(['POST ' . self::PHONE . '/messages' => Http::response(['error' => ['message' => '(#131026) Message undeliverable', 'code' => 131026]], 400)]);

        $this->send()->assertSessionHas('success');

        $message = WhatsappMessage::sole();
        $this->assertSame(['failed', '131026'], [$message->status, $message->error_code]);
        $this->assertStringContainsString('can\'t receive the message', $message->error_message);
        $this->assertNotNull($message->failed_at);

        $panel = $this->panel();
        $this->assertSame('failed', $panel['invoice']['status']);
        $this->assertSame($message->error_message, $panel['invoice']['error']);
    }

    public function test_a_network_failure_is_saved_as_failed_without_the_url(): void
    {
        $this->connectedAccount($this->store);
        $this->templates($this->store);
        $this->fakeMeta(['POST ' . self::PHONE . '/messages' => fn () => Http::failedConnection()]);

        $this->send();

        $message = WhatsappMessage::sole();
        $this->assertSame('failed', $message->status);
        $this->assertStringContainsString('Could not reach Meta', $message->error_message);
        $this->assertStringNotContainsString('graph.facebook.com', $message->error_message);
    }

    public function test_the_order_page_panel_shows_status_and_preview_only_when_connected(): void
    {
        $this->assertNull($this->panel(), 'not connected: the page keeps its wa.me buttons');

        $this->connectedAccount($this->store);
        $this->templates($this->store, ['invoice' => 'PENDING']);
        $panel = $this->panel();
        $this->assertSame('PENDING', $panel['templates']['invoice']);
        $this->assertNull($panel['invoice']);
        $this->assertSame("Hello Asha, thank you for shopping at Ledger Store.\n\nYour invoice for order {$this->order->order_number} is attached to this message.", $panel['invoicePreview']);

        $this->templates($this->store);
        $this->fakeMeta();
        $this->send();
        $page = $this->get("{$this->s()}/orders/{$this->order->id}");
        $this->assertSame('sent', $page->viewData('page')['props']['whatsapp']['invoice']['status']);
        $this->assertStringNotContainsString('store-token-123', $page->getContent());
        $this->assertArrayNotHasKey('to_wa_id', $page->viewData('page')['props']['whatsapp']['invoice']);

        config(['services.meta.app_id' => null]);
        $this->assertNull($this->panel(), 'the Meta app is no longer configured');
    }

    public function test_an_order_of_another_store_and_a_user_without_orders_update_are_refused(): void
    {
        $this->connectedAccount($this->store);
        $this->templates($this->store);
        $this->fakeMeta();

        $otherStore = Store::create(['organization_id' => $this->owner->organization_id, 'name' => 'Other', 'slug' => 'other-store', 'status' => 'active']);
        $otherCustomer = \App\Models\Customer::create(['store_id' => $otherStore->id, 'name' => 'Other', 'whatsapp' => '919999999993']);
        $otherOrder = Order::create(['store_id' => $otherStore->id, 'customer_id' => $otherCustomer->id, 'order_number' => 'OTHER-1', 'order_date' => now()->toDateString(),
            'subtotal' => 0, 'total' => 0, 'status' => 'delivered', 'payment_method' => 'cash', 'payment_status' => 'paid']);
        $this->send($otherOrder)->assertNotFound();

        $reader = User::create(['organization_id' => $this->owner->organization_id, 'system_role' => 'member', 'email_verified_at' => now(),
            'name' => 'Reader', 'email' => 'reader@test.local', 'password' => 'password']);
        StoreUser::create(['store_id' => $this->store->id, 'user_id' => $reader->id, 'role' => 'employee', 'permissions' => ['orders.read']]);
        $this->actingAs($reader);
        $this->send()->assertForbidden();

        $this->assertSame(0, WhatsappMessage::count());
        $this->assertCount(0, Http::recorded());
    }

    public function test_with_a_queue_worker_the_message_waits_on_the_queue(): void
    {
        config(['services.meta.use_queue' => true]);
        Queue::fake();
        $this->connectedAccount($this->store);
        $this->templates($this->store);
        $this->fakeMeta();

        $this->send()->assertSessionHas('success');

        Queue::assertPushed(SendWhatsappMessage::class, fn ($job) => $job->messageId === WhatsappMessage::sole()->id);
        $this->assertSame('queued', WhatsappMessage::sole()->status);
        $this->assertCount(0, Http::recorded());
    }

    public function test_send_pending_sends_waiting_messages_and_fails_interrupted_ones(): void
    {
        $this->connectedAccount($this->store);
        $this->templates($this->store);
        $this->fakeMeta();
        $base = ['store_id' => $this->store->id, 'purpose' => 'invoice', 'order_id' => $this->order->id, 'to_wa_id' => '919999999991',
            'template_name' => 'dukaandar_invoice', 'language' => 'en', 'params' => ['Asha', 'Ledger Store', 'X']];
        $old = WhatsappMessage::create($base);
        $fresh = WhatsappMessage::create($base);
        $stuck = WhatsappMessage::create($base + ['status' => 'sending']);
        DB::table('whatsapp_messages')->where('id', $old->id)->update(['created_at' => now()->subMinutes(5)]);
        DB::table('whatsapp_messages')->where('id', $stuck->id)->update(['updated_at' => now()->subMinutes(30)]);

        $this->artisan('whatsapp:send-pending')->assertSuccessful();

        $this->assertSame('sent', $old->fresh()->status);
        $this->assertSame('queued', $fresh->fresh()->status, 'only messages waiting at least a minute');
        $this->assertSame('failed', $stuck->fresh()->status);
        $this->assertStringContainsString('interrupted', $stuck->fresh()->error_message);
        $this->assertCount(1, $this->sent('POST', self::PHONE . '/messages'), 'the interrupted one is never sent again by itself');
    }

    public function test_a_store_that_disconnected_before_the_send_ran_gets_a_clear_failure(): void
    {
        $this->connectedAccount($this->store);
        $this->templates($this->store);
        $this->fakeMeta();
        $message = WhatsappMessage::create(['store_id' => $this->store->id, 'purpose' => 'invoice', 'order_id' => $this->order->id,
            'to_wa_id' => '919999999991', 'template_name' => 'dukaandar_invoice', 'language' => 'en', 'params' => []]);
        $this->store->whatsappAccount()->delete();

        SendWhatsappMessage::dispatchSync($message->id);

        $this->assertSame('failed', $message->fresh()->status);
        $this->assertStringContainsString('no longer connected', $message->fresh()->error_message);
        $this->assertCount(0, Http::recorded());
    }

    public function test_the_in_app_and_public_invoice_pdfs_still_work(): void
    {
        $this->get("{$this->s()}/orders/{$this->order->id}/invoice-pdf?download=1")->assertOk()
            ->assertHeader('content-type', 'application/pdf')
            ->assertHeader('content-disposition', 'attachment; filename=Invoice-' . $this->order->order_number . '.pdf');

        $public = $this->get(\Illuminate\Support\Facades\URL::signedRoute('public.invoice', ['order' => $this->order->id]));
        $public->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertStringContainsString('inline; filename=Invoice-' . $this->order->order_number . '.pdf', $public->headers->get('content-disposition'));
    }
}
