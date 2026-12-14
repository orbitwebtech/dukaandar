<?php

namespace Tests\Feature;

use App\Models\Store;
use App\Models\WhatsappMessage;
use App\Models\WhatsappTemplate;
use Tests\Concerns\FakesWhatsappCloudApi;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * WhatsApp W2: Meta's webhook (/webhooks/whatsapp). GET answers Meta's verification only with the verify token; POST is
 * accepted only with a valid X-Hub-Signature-256. Delivery statuses update the store's own messages and only move forward;
 * template reviews and category changes update the store's templates; PARTNER_REMOVED marks the connection as needing
 * attention. Anything else is acknowledged and ignored.
 */
class WhatsappWebhookTest extends TestCase
{
    use StockLedgerFixtures, FakesWhatsappCloudApi;

    private WhatsappMessage $message;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedgerFixtures();
        $this->configureMeta();
        $this->connectedAccount($this->store);
        $this->templates($this->store, ['invoice' => 'PENDING', 'review' => 'PENDING', 'coupon' => 'PENDING']);
        $this->message = $this->message('wamid.A');
    }

    private function message(string $wamid, ?Store $store = null): WhatsappMessage
    {
        return WhatsappMessage::create(['store_id' => ($store ?? $this->store)->id, 'purpose' => 'invoice', 'to_wa_id' => '919999999991',
            'template_name' => 'dukaandar_invoice', 'language' => 'en', 'wamid' => $wamid, 'status' => 'sent', 'sent_at' => now()->subMinute()]);
    }

    private function hook(array $changes, ?string $signature = null, string $entryId = self::WABA)
    {
        $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => $entryId, 'changes' => $changes]]]);
        $signature ??= 'sha256=' . hash_hmac('sha256', $body, 'test-app-secret');

        return $this->call('POST', '/webhooks/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => $signature,
        ], $body);
    }

    private function statusChange(string $wamid, string $status, int $timestamp, array $extra = [], string $phone = self::PHONE): array
    {
        return ['field' => 'messages', 'value' => ['messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => $phone],
            'statuses' => [$extra + ['id' => $wamid, 'status' => $status, 'timestamp' => (string) $timestamp, 'recipient_id' => '919999999991']]]];
    }

    public function test_verification_answers_the_challenge_only_with_the_verify_token(): void
    {
        $this->get('/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=verify-me&hub.challenge=12345')->assertOk()->assertSeeText('12345');
        $this->get('/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=12345')->assertForbidden();

        config(['services.meta.webhook_verify_token' => null]);
        $this->get('/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=&hub.challenge=12345')->assertForbidden();
    }

    public function test_a_post_without_a_valid_signature_changes_nothing(): void
    {
        $change = [$this->statusChange('wamid.A', 'delivered', time())];
        $this->hook($change, 'sha256=' . str_repeat('0', 64))->assertForbidden();
        $this->hook($change, '')->assertForbidden();
        $this->assertSame('sent', $this->message->fresh()->status);

        $this->hook($change)->assertOk(); // no CSRF token needed
        $this->assertSame('delivered', $this->message->fresh()->status);
    }

    public function test_statuses_move_forward_only_and_record_their_times(): void
    {
        $delivered = now()->subSeconds(30)->getTimestamp();
        $read = now()->subSeconds(10)->getTimestamp();

        $this->hook([$this->statusChange('wamid.A', 'delivered', $delivered)])->assertOk();
        $this->hook([$this->statusChange('wamid.A', 'read', $read)])->assertOk();
        $this->hook([$this->statusChange('wamid.A', 'delivered', $delivered)])->assertOk(); // a repeat, out of order
        $this->hook([$this->statusChange('wamid.A', 'sent', $delivered)])->assertOk();

        $message = $this->message->fresh();
        $this->assertSame('read', $message->status);
        $this->assertSame($delivered, $message->delivered_at->getTimestamp());
        $this->assertSame($read, $message->read_at->getTimestamp());
    }

    public function test_read_arriving_first_also_records_delivery(): void
    {
        $at = now()->subSeconds(5)->getTimestamp();
        $this->hook([$this->statusChange('wamid.A', 'read', $at)])->assertOk();

        $message = $this->message->fresh();
        $this->assertSame('read', $message->status);
        $this->assertSame($at, $message->delivered_at->getTimestamp());
    }

    public function test_a_failed_status_is_saved_with_a_reason_but_never_overrides_read(): void
    {
        $this->hook([$this->statusChange('wamid.A', 'failed', time(), ['errors' => [[
            'code' => 131049, 'title' => 'This message was not delivered to maintain healthy ecosystem engagement.',
            'error_data' => ['details' => 'In order to maintain a healthy ecosystem engagement, the message failed to be delivered.'],
        ]]])])->assertOk();

        $message = $this->message->fresh();
        $this->assertSame(['failed', '131049'], [$message->status, $message->error_code]);
        $this->assertStringContainsString('limit on marketing messages', $message->error_message);

        $this->hook([$this->statusChange('wamid.A', 'delivered', time())])->assertOk();
        $this->assertSame('failed', $this->message->fresh()->status, 'a failed message stays failed');

        $read = $this->message('wamid.B');
        $this->hook([$this->statusChange('wamid.B', 'read', time())])->assertOk();
        $this->hook([$this->statusChange('wamid.B', 'failed', time(), ['errors' => [['code' => 131026, 'title' => 'x']]])])->assertOk();
        $this->assertSame('read', $read->fresh()->status);
    }

    public function test_another_stores_message_and_unknown_numbers_are_never_touched(): void
    {
        $other = Store::create(['organization_id' => $this->owner->organization_id, 'name' => 'Other', 'slug' => 'other-store', 'status' => 'active']);
        $this->connectedAccount($other, ['waba_id' => '3333', 'phone_number_id' => '4444']);
        $theirs = $this->message('wamid.THEIRS', $other);

        $this->hook([$this->statusChange('wamid.THEIRS', 'delivered', time())])->assertOk(); // update for OUR number
        $this->hook([$this->statusChange('wamid.A', 'delivered', time(), [], '9999')])->assertOk(); // a number nobody connected

        $this->assertSame('sent', $theirs->fresh()->status);
        $this->assertSame('sent', $this->message->fresh()->status);
    }

    public function test_template_reviews_and_category_changes_update_the_stores_templates(): void
    {
        $this->hook([
            ['field' => 'message_template_status_update', 'value' => ['event' => 'APPROVED', 'message_template_id' => 1, 'message_template_name' => 'dukaandar_invoice', 'message_template_language' => 'en', 'reason' => 'NONE']],
            ['field' => 'message_template_status_update', 'value' => ['event' => 'REJECTED', 'message_template_id' => 2, 'message_template_name' => 'dukaandar_coupon', 'message_template_language' => 'en', 'reason' => 'INCORRECT_CATEGORY']],
            ['field' => 'template_category_update', 'value' => ['message_template_id' => 3, 'message_template_name' => 'dukaandar_review_request', 'message_template_language' => 'en', 'previous_category' => 'UTILITY', 'new_category' => 'MARKETING']],
        ])->assertOk();

        $templates = WhatsappTemplate::where('store_id', $this->store->id)->get()->keyBy('purpose');
        $this->assertSame(['APPROVED', null], [$templates['invoice']->status, $templates['invoice']->rejected_reason]);
        $this->assertSame(['REJECTED', 'INCORRECT_CATEGORY'], [$templates['coupon']->status, $templates['coupon']->rejected_reason]);
        $this->assertSame(['PENDING', 'MARKETING'], [$templates['review']->status, $templates['review']->category]);

        $this->hook([['field' => 'message_template_status_update', 'value' => ['event' => 'REJECTED', 'message_template_name' => 'dukaandar_invoice', 'message_template_language' => 'en']]], null, '9999')->assertOk();
        $this->assertSame('APPROVED', $templates['invoice']->fresh()->status, 'an update for another WhatsApp Business account');
    }

    public function test_partner_removed_marks_the_connection_as_needing_attention(): void
    {
        $this->hook([['field' => 'account_update', 'value' => ['event' => 'PARTNER_REMOVED',
            'disconnection_info' => ['reason' => 'ACCOUNT_DISCONNECTED', 'initiated_by' => 'USER']]]])->assertOk();

        $account = $this->store->whatsappAccount()->first();
        $this->assertSame('pending', $account->status);
        $this->assertStringContainsString('disconnected from Dukaandar in the WhatsApp Business app', $account->last_error);
    }

    public function test_other_updates_are_acknowledged_and_ignored(): void
    {
        $this->hook([
            ['field' => 'history', 'value' => ['messaging_product' => 'whatsapp', 'history' => [['metadata' => ['phase' => 0]]]]],
            ['field' => 'smb_message_echoes', 'value' => ['message_echoes' => [['id' => 'wamid.ECHO', 'text' => ['body' => 'hi']]]]],
            ['field' => 'messages', 'value' => ['metadata' => ['phone_number_id' => self::PHONE], 'messages' => [['id' => 'wamid.IN', 'type' => 'text']]]],
        ])->assertOk()->assertJson(['ok' => true]);

        $this->assertSame(1, WhatsappMessage::count());
    }
}
