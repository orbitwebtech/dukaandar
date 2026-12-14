<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\StoreUser;
use App\Models\User;
use App\Models\WhatsappMessage;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\FakesWhatsappCloudApi;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * WhatsApp W3: "Send review request on WhatsApp" (the order page's review card and the popup after the invoice) sends the
 * approved review template from the store's connected number, with the shop's Google review link. Same rules as the page's
 * review actions: a review link is needed, a deleted customer is never asked, customers.update is required (like
 * "Mark as reviewed"). Meta's API is faked.
 */
class WhatsappReviewSendTest extends TestCase
{
    use StockLedgerFixtures, FakesWhatsappCloudApi;

    private const LINK = 'https://g.page/r/ledger-store/review';

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedgerFixtures();
        $this->configureMeta();
        $this->order = $this->createOrder([$this->line($this->cap, 1)]);
        $this->store->setSetting('google_review_link', self::LINK);
        $this->connectedAccount($this->store);
        $this->templates($this->store);
        $this->fakeMeta();
    }

    private function send()
    {
        return $this->post("{$this->s()}/orders/{$this->order->id}/whatsapp/review");
    }

    private function panel(): ?array
    {
        return $this->get("{$this->s()}/orders/{$this->order->id}")->assertOk()->viewData('page')['props']['whatsapp'];
    }

    public function test_the_review_template_is_sent_with_the_google_review_link(): void
    {
        $this->send()->assertSessionHas('success')->assertSessionMissing('error');

        $request = $this->sent('POST', self::PHONE . '/messages')->sole();
        $this->assertSame('919999999991', $request['to']);
        $this->assertSame(['name' => 'dukaandar_review_request', 'language' => ['code' => 'en'], 'components' => [
            ['type' => 'body', 'parameters' => [
                ['type' => 'text', 'text' => 'Asha'], ['type' => 'text', 'text' => $this->order->order_number],
                ['type' => 'text', 'text' => 'Ledger Store'], ['type' => 'text', 'text' => self::LINK],
            ]],
        ]], $request['template'], 'no document header');
        $this->assertCount(0, $this->sent('POST', self::PHONE . '/media'), 'nothing is uploaded');

        $message = WhatsappMessage::sole();
        $this->assertSame(['sent', 'review', $this->order->id, $this->customer->id, $this->owner->id],
            [$message->status, $message->purpose, $message->order_id, $message->customer_id, $message->user_id]);
        $this->assertFalse((bool) $this->order->fresh()->invoice_sent, 'a review request is not the invoice');
        $this->assertNull($this->customer->fresh()->reviewed_at, 'asking is not the same as "reviewed"');
    }

    public function test_without_a_google_review_link_or_an_approved_template_nothing_is_sent(): void
    {
        $this->store->setSetting('google_review_link', '  ');
        $this->send()->assertSessionHas('error', fn ($m) => str_contains($m, 'Google review link'));

        $this->store->setSetting('google_review_link', self::LINK);
        $this->templates($this->store, ['review' => 'REJECTED']);
        $this->send()->assertSessionHas('error', fn ($m) => str_contains($m, 'not approved') && str_contains($m, 'rejected'));

        $this->assertSame(0, WhatsappMessage::count());
        $this->assertCount(0, Http::recorded());
    }

    public function test_a_deleted_customer_is_never_asked(): void
    {
        $this->customer->delete();

        $this->send()->assertSessionHas('error', fn ($m) => str_contains($m, 'deleted'));
        $this->assertSame(0, WhatsappMessage::count());
    }

    public function test_a_second_request_while_the_first_is_on_its_way_is_refused_but_the_invoice_is_separate(): void
    {
        WhatsappMessage::create(['store_id' => $this->store->id, 'purpose' => 'review', 'order_id' => $this->order->id,
            'to_wa_id' => '919999999991', 'template_name' => 'dukaandar_review_request', 'language' => 'en']);

        $this->send()->assertSessionHas('error', fn ($m) => str_contains($m, 'already being sent'));
        $this->post("{$this->s()}/orders/{$this->order->id}/whatsapp/invoice")->assertSessionHas('success');
        $this->assertSame(['review', 'invoice'], WhatsappMessage::orderBy('id')->pluck('purpose')->all());
    }

    public function test_it_needs_customers_update_like_mark_as_reviewed(): void
    {
        $orders = User::create(['organization_id' => $this->owner->organization_id, 'system_role' => 'member', 'email_verified_at' => now(),
            'name' => 'Orders only', 'email' => 'orders@test.local', 'password' => 'password']);
        StoreUser::create(['store_id' => $this->store->id, 'user_id' => $orders->id, 'role' => 'employee', 'permissions' => ['orders.read', 'orders.update']]);
        $this->actingAs($orders);
        $this->send()->assertForbidden();

        $customers = User::create(['organization_id' => $this->owner->organization_id, 'system_role' => 'member', 'email_verified_at' => now(),
            'name' => 'Customers', 'email' => 'customers@test.local', 'password' => 'password']);
        StoreUser::create(['store_id' => $this->store->id, 'user_id' => $customers->id, 'role' => 'employee', 'permissions' => ['customers.update']]);
        $this->actingAs($customers);
        $this->send()->assertSessionHas('success');

        $this->assertSame($customers->id, WhatsappMessage::sole()->user_id);
    }

    public function test_the_order_page_panel_shows_the_review_preview_and_status(): void
    {
        $panel = $this->panel();
        $this->assertSame("Hi Asha, thank you for your order {$this->order->order_number} from Ledger Store.\n\nWe would love to hear about your "
            . 'experience. Please leave us a review here: ' . self::LINK . "\n\nThank you for your support!", $panel['reviewPreview']);
        $this->assertNull($panel['review']);

        $this->send();
        $this->assertSame('sent', $this->panel()['review']['status']);
        $this->assertNull($this->panel()['invoice'], 'the invoice status is separate');

        $this->store->setSetting('google_review_link', '');
        $this->assertNull($this->panel()['reviewPreview'], 'no review link: the page keeps its wa.me review actions');
    }
}
