<?php

namespace Tests\Feature;

use App\Models\Store;
use App\Models\StoreUser;
use App\Models\User;
use App\Models\WhatsappAccount;
use App\Models\WhatsappMessage;
use App\Models\WhatsappTemplate;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\FakesWhatsappCloudApi;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * WhatsApp W1: a store connects its WhatsApp Business app number (Meta Embedded Signup, coexistence) in Settings ->
 * WhatsApp. The code is exchanged on the server, the token is stored encrypted and never sent to the page, the number is
 * never registered (it stays on the app), the two coexistence syncs are requested once each, and the three templates
 * are submitted (or only read when Meta already has them). Meta's API is faked: no real request leaves the test.
 */
class WhatsappConnectTest extends TestCase
{
    use StockLedgerFixtures, FakesWhatsappCloudApi;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedgerFixtures();
        $this->configureMeta();
    }

    private function connect(array $over = [])
    {
        return $this->post("{$this->s()}/settings/whatsapp/connect", $over + ['code' => 'one-time-code', 'waba_id' => self::WABA, 'coexistence' => true]);
    }

    private function member(array $permissions, string $email): User
    {
        $user = User::create(['organization_id' => $this->owner->organization_id, 'system_role' => 'member', 'email_verified_at' => now(),
            'name' => 'Member', 'email' => $email, 'password' => 'password']);
        StoreUser::create(['store_id' => $this->store->id, 'user_id' => $user->id, 'role' => 'employee', 'permissions' => $permissions]);

        return $user;
    }

    private function account(array $over = []): WhatsappAccount
    {
        return $this->connectedAccount($this->store, $over);
    }

    public function test_coexistence_connect_saves_the_number_requests_both_syncs_and_submits_the_three_templates(): void
    {
        $this->fakeMeta();

        $this->connect()->assertSessionHas('success')->assertSessionMissing('error');

        $account = $this->store->whatsappAccount()->first();
        $this->assertSame('connected', $account->status);
        $this->assertSame(self::PHONE, $account->phone_number_id, 'read from the account when the signup posts no number id');
        $this->assertTrue($account->is_coexistence);
        $this->assertSame('+91 99999 00000', $account->display_phone_number);
        $this->assertSame('store-token-123', $account->access_token);
        $this->assertNotSame('store-token-123', DB::table('whatsapp_accounts')->value('access_token'), 'stored encrypted');
        $this->assertNotNull($account->contacts_sync_requested_at);
        $this->assertNotNull($account->history_sync_requested_at);

        $exchange = $this->sent('GET', 'oauth/access_token')->first();
        $this->assertSame('one-time-code', $exchange['code']);
        $this->assertSame(['smb_app_state_sync', 'history'], $this->sent('POST', self::PHONE . '/smb_app_data')->map(fn ($r) => $r['sync_type'])->all());
        $this->assertCount(0, $this->sent('POST', self::PHONE . '/register'), 'a coexistence number is never registered');
        $this->assertCount(1, $this->sent('POST', self::WABA . '/subscribed_apps'));

        $templates = WhatsappTemplate::where('store_id', $this->store->id)->orderBy('id')->get();
        $this->assertSame(['invoice', 'review', 'review_text', 'coupon'], $templates->pluck('purpose')->all());
        $this->assertSame(['PENDING'], $templates->pluck('status')->unique()->values()->all());
        $this->assertSame(['UTILITY', 'UTILITY', 'UTILITY', 'MARKETING'], $templates->pluck('category')->all());

        $submitted = $this->sent('POST', self::WABA . '/message_templates')->keyBy(fn ($r) => $r['name']);
        $this->assertSame(['dukaandar_invoice', 'dukaandar_review_request', 'dukaandar_review_with_text', 'dukaandar_coupon'], $submitted->keys()->all());
        $withText = $submitted['dukaandar_review_with_text']['components'][0];
        $this->assertStringContainsString("use or change:\n\n\"{{4}}\"\n\nCopy it and post it here: {{5}}", $withText['text']);
        $this->assertCount(5, $withText['example']['body_text'][0], 'one example per value');
        $invoice = $submitted['dukaandar_invoice']['components'];
        $this->assertSame(['type' => 'HEADER', 'format' => 'DOCUMENT', 'example' => ['header_handle' => ['sample-handle']]], $invoice[0]);
        $this->assertSame('en', $submitted['dukaandar_coupon']['language']);
        $this->assertCount(1, $this->sent('POST', 'app-1/uploads'), 'one sample document');
    }

    public function test_a_new_connection_turns_both_automatic_sending_switches_on_but_a_signup_over_a_connection_keeps_the_shops_choice(): void
    {
        $this->fakeMeta();

        $this->connect()->assertSessionHas('success');
        $this->assertSame(['invoice' => true, 'coupon' => true],
            $this->get("{$this->s()}/settings")->viewData('page')['props']['whatsapp']['auto'], 'a new connection: both on');

        // the shop turns the coupon off; signing up again without disconnecting first keeps that choice
        $this->post("{$this->s()}/settings/whatsapp/auto-send", ['invoice' => true, 'coupon' => false])->assertSessionHas('success');
        $this->connect()->assertSessionHas('success');
        $this->assertSame(['invoice' => true, 'coupon' => false],
            $this->get("{$this->s()}/settings")->viewData('page')['props']['whatsapp']['auto']);
        $this->assertNull($this->store->getSetting('whatsapp_auto_review'), 'there is no review switch');
    }

    public function test_a_failed_connection_turns_nothing_on(): void
    {
        $this->fakeMeta(['GET oauth/access_token' => Http::response(['error' => ['message' => 'This authorization code has expired.', 'code' => 100]], 400)]);

        $this->connect()->assertSessionHas('error');

        $this->assertSame(0, $this->store->settings()->where('key', 'like', 'whatsapp_auto_%')->count());
    }

    public function test_the_settings_page_shows_the_connection_without_the_token(): void
    {
        $this->account();
        WhatsappTemplate::create(['store_id' => $this->store->id, 'purpose' => 'invoice', 'name' => 'dukaandar_invoice', 'language' => 'en', 'status' => 'APPROVED']);

        $page = $this->get("{$this->s()}/settings")->assertOk();
        $whatsapp = $page->viewData('page')['props']['whatsapp'];
        $this->assertSame(['app_id' => 'app-1', 'config_id' => 'config-1', 'graph_version' => 'v27.0'], $whatsapp['meta']);
        $this->assertSame('connected', $whatsapp['account']['status']);
        $this->assertSame('APPROVED', $whatsapp['templates'][0]['status']);
        $this->assertStringNotContainsString('store-token-123', $page->getContent());
        $this->assertStringNotContainsString('test-app-secret', $page->getContent());
    }

    public function test_without_the_meta_app_configured_the_tab_is_hidden_and_connect_is_not_found(): void
    {
        config(['services.meta.app_secret' => null]);
        $this->fakeMeta();

        $this->assertNull($this->get("{$this->s()}/settings")->viewData('page')['props']['whatsapp']);
        $this->connect()->assertNotFound();
        $this->assertCount(0, Http::recorded(), 'no call to Meta');
    }

    public function test_a_number_connected_to_another_store_is_refused(): void
    {
        $other = Store::create(['organization_id' => $this->owner->organization_id, 'name' => 'Other', 'slug' => 'other-store', 'status' => 'active']);
        $this->account(['store_id' => $other->id]);
        $this->fakeMeta();

        $this->connect()->assertSessionHas('error', fn ($m) => str_contains($m, 'already connected to another store'));
        $this->assertNull($this->store->whatsappAccount()->first());
        $this->assertCount(0, $this->sent('POST', self::WABA . '/subscribed_apps'));
    }

    public function test_a_failed_code_exchange_saves_nothing_and_never_shows_the_app_secret(): void
    {
        $this->fakeMeta(['GET oauth/access_token' => Http::response(['error' => ['message' => 'This authorization code has expired.', 'code' => 100]], 400)]);
        $this->connect()->assertSessionHas('error', fn ($m) => str_contains($m, 'This authorization code has expired.'));
        $this->assertSame(0, WhatsappAccount::count());

        $this->fakeMeta(['GET oauth/access_token' => fn () => Http::failedConnection()]);
        $this->connect()->assertSessionHas('error', fn ($m) => str_contains($m, 'Could not reach Meta') && !str_contains($m, 'test-app-secret'));
        $this->assertSame(0, WhatsappAccount::count());
    }

    /**
     * User decision 2026-12-16: the coexistence syncs are optional. A number another app onboarded first (real case: the
     * WhatsApp account was also subscribed by another CRM) gets Meta's "(#135000) Generic user error" for the sync - the
     * store still connects; each sync is tried once and never again.
     */
    public function test_syncs_meta_refuses_do_not_block_the_connection_and_are_never_asked_again(): void
    {
        $refused = Http::response(['error' => ['message' => 'Generic user error', 'code' => 135000]], 400);
        $this->fakeMeta(['POST ' . self::PHONE . '/smb_app_data' => $refused]);

        $this->connect()->assertSessionHas('success')->assertSessionMissing('error');
        $account = $this->store->whatsappAccount()->first();
        $this->assertSame('connected', $account->status);
        $this->assertNull($account->last_error);
        $this->assertSame('+91 99999 00000', $account->display_phone_number);
        $this->assertNotNull($account->contacts_sync_requested_at, 'tried');
        $this->assertNotNull($account->history_sync_requested_at, 'tried');
        $this->assertSame(['smb_app_state_sync', 'history'], $this->sent('POST', self::PHONE . '/smb_app_data')->map(fn ($r) => $r['sync_type'])->all(),
            'each asked once');
        $this->assertSame(4, WhatsappTemplate::count(), 'the templates are submitted');
    }

    public function test_only_one_refused_sync_still_connects_and_the_other_is_requested(): void
    {
        $this->fakeMeta(['POST ' . self::PHONE . '/smb_app_data' => fn (Request $r) => $r['sync_type'] === 'smb_app_state_sync'
            ? Http::response(['error' => ['message' => 'Generic user error', 'code' => 135000]], 400)
            : Http::response(['request_id' => 'req-1'])]);

        $this->connect()->assertSessionHas('success');
        $this->assertSame('connected', $this->store->whatsappAccount()->value('status'));
        $this->assertSame(['smb_app_state_sync', 'history'], $this->sent('POST', self::PHONE . '/smb_app_data')->map(fn ($r) => $r['sync_type'])->all());
    }

    public function test_a_failed_required_step_stays_pending_names_the_step_and_retry_finishes_without_repeating_a_sync(): void
    {
        $this->fakeMeta(['GET ' . self::PHONE => Http::response(['error' => ['message' => 'Temporary problem', 'code' => 2]], 500)]);

        $this->connect()->assertSessionHas('error', fn ($m) => str_contains($m, '(reading the WhatsApp number)') && str_contains($m, 'Temporary problem'));
        $account = $this->store->whatsappAccount()->first();
        $this->assertSame('pending', $account->status);
        $this->assertStringContainsString('(reading the WhatsApp number): Temporary problem', $account->last_error);
        $this->assertNull($account->contacts_sync_requested_at, 'no sync before the number is read');
        $this->assertSame(0, WhatsappTemplate::count(), 'templates wait until the number is connected');

        $this->fakeMeta(['POST ' . self::WABA . '/subscribed_apps' => Http::response(['error' => ['message' => 'Try later', 'code' => 2]], 500)]);
        $this->post("{$this->s()}/settings/whatsapp/retry")
            ->assertSessionHas('error', fn ($m) => str_contains($m, '(subscribing Dukaandar to your WhatsApp account): Try later'));

        $this->fakeMeta();
        $this->post("{$this->s()}/settings/whatsapp/retry")->assertSessionHas('success');
        $account->refresh();
        $this->assertSame('connected', $account->status);
        $this->assertNull($account->last_error);
        $this->assertCount(2, $this->sent('POST', self::PHONE . '/smb_app_data'));
        $this->assertSame(4, WhatsappTemplate::count());

        // once tried, a sync is never asked again (Meta accepts each only once)
        $account->update(['status' => 'pending']);
        $this->fakeMeta();
        $this->post("{$this->s()}/settings/whatsapp/retry")->assertSessionHas('success');
        $this->assertCount(0, $this->sent('POST', self::PHONE . '/smb_app_data'));
    }

    public function test_a_number_that_is_not_on_the_app_and_not_registered_is_never_registered_here(): void
    {
        $this->fakeMeta(['GET ' . self::PHONE => Http::response(['display_phone_number' => '+91 99999 00000', 'status' => 'PENDING'])]);

        $this->connect(['coexistence' => false, 'phone_number_id' => self::PHONE])
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'WhatsApp Business app'));
        $this->assertSame('pending', $this->store->whatsappAccount()->value('status'));
        $this->assertCount(0, $this->sent('POST', self::PHONE . '/register'));
        $this->assertCount(0, $this->sent('POST', self::PHONE . '/smb_app_data'), 'no coexistence syncs for a number that is not on the app');
    }

    public function test_templates_meta_already_has_are_only_read_and_a_failed_one_is_submitted_again_by_refresh(): void
    {
        $this->account();
        $this->fakeMeta([
            'GET ' . self::WABA . '/message_templates' => Http::response(['data' => [
                ['id' => 'm-1', 'name' => 'dukaandar_invoice', 'language' => 'en', 'status' => 'APPROVED', 'category' => 'UTILITY', 'rejected_reason' => 'NONE'],
                ['id' => 'm-2', 'name' => 'dukaandar_review_request', 'language' => 'en', 'status' => 'REJECTED', 'category' => 'MARKETING', 'rejected_reason' => 'INVALID_FORMAT'],
            ]]),
            'POST ' . self::WABA . '/message_templates' => Http::response(['error' => ['message' => 'Invalid parameter', 'error_user_msg' => 'Too many variables for the message length.', 'code' => 100]], 400),
        ]);

        $this->post("{$this->s()}/settings/whatsapp/templates/sync")->assertSessionHas('error');

        $templates = WhatsappTemplate::where('store_id', $this->store->id)->get()->keyBy('purpose');
        $this->assertSame(['APPROVED', null, 'm-1'], [$templates['invoice']->status, $templates['invoice']->rejected_reason, $templates['invoice']->meta_template_id]);
        $this->assertSame(['REJECTED', 'INVALID_FORMAT', 'MARKETING'], [$templates['review']->status, $templates['review']->rejected_reason, $templates['review']->category]);
        $this->assertSame(['FAILED', 'Too many variables for the message length.'], [$templates['coupon']->status, $templates['coupon']->rejected_reason]);
        $this->assertSame(['dukaandar_review_with_text', 'dukaandar_coupon'], $this->sent('POST', self::WABA . '/message_templates')->map(fn ($r) => $r['name'])->all(),
            'only the missing ones are submitted (a store that connected before gets the new review template this way)');
        $this->assertCount(0, $this->sent('POST', 'app-1/uploads'), 'no sample document: the invoice template exists');

        $this->fakeMeta(['GET ' . self::WABA . '/message_templates' => Http::response(['data' => [
            ['id' => 'm-1', 'name' => 'dukaandar_invoice', 'language' => 'en', 'status' => 'APPROVED', 'category' => 'UTILITY'],
            ['id' => 'm-2', 'name' => 'dukaandar_review_request', 'language' => 'en', 'status' => 'REJECTED', 'category' => 'MARKETING', 'rejected_reason' => 'INVALID_FORMAT'],
        ]])]);
        $this->post("{$this->s()}/settings/whatsapp/templates/sync")->assertSessionHas('success');
        $coupon = WhatsappTemplate::where('store_id', $this->store->id)->where('purpose', 'coupon')->first();
        $this->assertSame(['PENDING', null, 'tpl-dukaandar_coupon'], [$coupon->status, $coupon->rejected_reason, $coupon->meta_template_id]);
        $this->assertSame(4, WhatsappTemplate::count());
    }

    public function test_disconnect_forgets_the_number_and_templates_but_keeps_the_message_log(): void
    {
        $this->account();
        WhatsappTemplate::create(['store_id' => $this->store->id, 'purpose' => 'invoice', 'name' => 'dukaandar_invoice', 'language' => 'en', 'status' => 'APPROVED']);
        WhatsappMessage::create(['store_id' => $this->store->id, 'purpose' => 'invoice', 'to_wa_id' => '919999999991', 'status' => 'delivered']);
        $this->fakeMeta();

        $this->delete("{$this->s()}/settings/whatsapp")->assertSessionHas('success');

        $this->assertSame(0, WhatsappAccount::count());
        $this->assertSame(0, WhatsappTemplate::count());
        $this->assertSame(1, WhatsappMessage::count());
        $this->assertCount(1, $this->sent('DELETE', self::WABA . '/subscribed_apps'));
    }

    public function test_disconnect_turns_automatic_sending_off_for_this_store_only_and_a_reconnect_turns_it_on_again(): void
    {
        $other = Store::create(['organization_id' => $this->owner->organization_id, 'name' => 'Other', 'slug' => 'other-store', 'status' => 'active']);
        foreach (['whatsapp_auto_invoice', 'whatsapp_auto_coupon'] as $key) {
            $this->store->setSetting($key, '1');
            $other->setSetting($key, '1');
        }
        $this->store->setSetting('whatsapp_number', '+919876500200'); // the shop's own number for the wa.me buttons: not WhatsApp API
        $this->account();
        $this->fakeMeta();

        $this->delete("{$this->s()}/settings/whatsapp")->assertSessionHas('success', 'WhatsApp disconnected.');

        $this->assertSame(0, $this->store->settings()->where('key', 'like', 'whatsapp_auto_%')->count());
        $this->assertSame(2, $other->settings()->where('key', 'like', 'whatsapp_auto_%')->count(), 'another store keeps its switches');
        $this->assertSame('+919876500200', $this->store->fresh()->getSetting('whatsapp_number'), 'the wa.me number is kept');

        $this->connect()->assertSessionHas('success');
        $auto = $this->get("{$this->s()}/settings")->viewData('page')['props']['whatsapp']['auto'];
        $this->assertSame(['invoice' => true, 'coupon' => true], $auto, 'a reconnect is a new connection: both on again');
    }

    public function test_disconnect_still_forgets_the_number_when_meta_is_unreachable(): void
    {
        $this->account();
        $this->fakeMeta(['DELETE ' . self::WABA . '/subscribed_apps' => fn () => Http::failedConnection()]);

        $this->delete("{$this->s()}/settings/whatsapp")->assertSessionHas('success');
        $this->assertSame(0, WhatsappAccount::count());
    }

    public function test_every_whatsapp_settings_action_needs_settings_update(): void
    {
        $this->fakeMeta();
        $routes = [
            ['post', '/settings/whatsapp/connect', ['code' => 'c', 'waba_id' => self::WABA]],
            ['post', '/settings/whatsapp/retry', []],
            ['post', '/settings/whatsapp/templates/sync', []],
            ['delete', '/settings/whatsapp', []],
        ];

        $reader = $this->member(['settings.read'], 'reader@test.local');
        $this->actingAs($reader);
        foreach ($routes as [$method, $path, $data]) {
            $this->{$method}($this->s() . $path, $data)->assertForbidden();
        }
        $this->assertCount(0, Http::recorded());

        foreach ($routes as [$method, $path]) {
            $this->assertContains('store.can:settings.update', app('router')->getRoutes()->match(
                \Illuminate\Http\Request::create($this->s() . $path, strtoupper($method)))->gatherMiddleware(), $path);
        }
    }

    public function test_the_migration_rollback_refuses_while_messages_exist(): void
    {
        $migration = require base_path('database/migrations/2024_01_01_000048_create_whatsapp_tables.php');
        WhatsappMessage::create(['store_id' => $this->store->id, 'purpose' => 'invoice', 'to_wa_id' => '919999999991']);

        try {
            $migration->down();
            $this->fail('down() must refuse while messages exist');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Cannot roll back', $e->getMessage());
        }
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasTable('whatsapp_messages'));

        WhatsappMessage::query()->delete();
        $this->account();
        $migration->down();
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasTable('whatsapp_accounts'));
        $migration->up();
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasTable('whatsapp_messages'));
    }
}
