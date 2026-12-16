<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\ReviewDraft;
use App\Models\StoreUser;
use App\Models\User;
use App\Models\WhatsappMessage;
use App\Services\Review\PhraseReviewWriter;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\FakesWhatsappCloudApi;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * Review suggestion (approved 2026-12-16, built-in writer - no AI): "Suggest a review" in the order page's review box writes
 * a short review from what the customer bought; the review request then links to /r/{token}, where the customer copies it
 * and opens the shop's Google review link. A connected store sends the "review with text" template (the review in the
 * message, {{5}} = the page link); without a suggestion the link-only review template, as before (option A, 2026-12-16).
 */
class ReviewDraftTest extends TestCase
{
    use StockLedgerFixtures, FakesWhatsappCloudApi;

    private const LINK = 'https://g.page/r/ledger-store/review';

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedgerFixtures();
        $this->order = $this->createOrder([$this->line($this->shirt, 1), $this->line($this->cap, 2)]);
        $this->store->setSetting('google_review_link', self::LINK);
    }

    private function suggest()
    {
        return $this->postJson("{$this->s()}/orders/{$this->order->id}/review-draft/suggest");
    }

    private function saveText($text)
    {
        return $this->putJson("{$this->s()}/orders/{$this->order->id}/review-draft", ['review_text' => $text]);
    }

    private function connect(): void
    {
        $this->configureMeta();
        $this->connectedAccount($this->store);
        $this->templates($this->store);
        $this->fakeMeta();
    }

    public function test_suggest_writes_a_review_from_the_shop_and_what_was_bought_with_a_page_link(): void
    {
        $json = $this->suggest()->assertOk()->json();

        $draft = ReviewDraft::sole();
        $this->assertSame([$this->store->id, $this->order->id, $this->customer->id, $this->owner->id],
            [$draft->store_id, $draft->order_id, $draft->customer_id, $draft->user_id]);
        $this->assertSame(40, strlen($draft->token));
        $this->assertSame($draft->text, $json['text']);
        $this->assertSame(url("/r/{$draft->token}"), $json['url']);
        $this->assertStringContainsString('Ledger Store', $json['text']);
        $this->assertStringContainsString('Cotton Shirt and Cap', $json['text'], 'both products, in the order of the lines');
        $this->assertStringNotContainsString('{', $json['text']);
        $this->assertStringContainsString("use or change:\n\n\"{{4}}\"\n\nCopy it and post it here: {$json['url']}", $json['preview'],
            'the "review with text" message; the page fills in {{4}} as the text is typed');
        $this->assertNull($draft->sent_at);
    }

    public function test_try_another_gives_a_different_text_with_the_same_link(): void
    {
        $first = $this->suggest()->json();
        $second = $this->suggest()->json();

        $this->assertNotSame($first['text'], $second['text']);
        $this->assertSame($first['url'], $second['url']);
        $this->assertSame(1, ReviewDraft::count());
        $this->assertSame($second['text'], ReviewDraft::sole()->text);
    }

    public function test_the_writer_names_at_most_two_products_skips_long_names_and_rewards_and_never_leaves_a_placeholder(): void
    {
        $writer = new PhraseReviewWriter();

        $three = $this->createOrder([$this->line($this->saree, 1, $this->red), $this->line($this->shirt, 1), $this->line($this->cap, 1)]);
        $longOnly = $this->createOrder([$this->line($this->product(['name' => str_repeat('Very long product name ', 3), 'sku' => 'LONG', 'stock_qty' => 5]), 1)]);

        for ($i = 0; $i < 40; $i++) {
            $text = $writer->write($this->store, $three->fresh());
            $this->assertStringContainsString('Silk Saree and Cotton Shirt', $text);
            $this->assertStringNotContainsString('Cap', $text);
            $this->assertDoesNotMatchRegularExpression('/[{}]|\b(star|stars|rating)\b/i', $text, 'no placeholder, no score');

            $general = $writer->write($this->store, $longOnly->fresh());
            $this->assertStringNotContainsString('Very long', $general);
            $this->assertStringContainsString('Ledger Store', $general);
        }

        $this->store->setSetting('shop_name', 'Sharma  Fashion ');
        $this->assertStringContainsString('Sharma Fashion', $writer->write($this->store, $three->fresh()), 'the shop name setting wins');
    }

    public function test_no_suggestion_without_a_usable_google_link_or_for_a_deleted_customer(): void
    {
        $this->store->setSetting('google_review_link', '');
        $this->suggest()->assertStatus(422)->assertJson(['message' => 'Add your Google review link in Settings → Shop Profile first.']);
        $this->store->setSetting('google_review_link', 'javascript:alert(1)');
        $this->suggest()->assertStatus(422);

        $this->store->setSetting('google_review_link', self::LINK);
        $this->customer->delete();
        $this->suggest()->assertStatus(422)->assertJson(['message' => 'This customer has been deleted.']);
        $this->saveText('Nice shop')->assertStatus(422);

        $this->assertSame(0, ReviewDraft::count());
    }

    public function test_it_needs_customers_update_like_the_review_request(): void
    {
        $orders = User::create(['organization_id' => $this->owner->organization_id, 'system_role' => 'member', 'email_verified_at' => now(),
            'name' => 'Orders only', 'email' => 'orders@test.local', 'password' => 'password']);
        StoreUser::create(['store_id' => $this->store->id, 'user_id' => $orders->id, 'role' => 'employee', 'permissions' => ['orders.read', 'orders.update']]);
        $this->actingAs($orders);
        $this->suggest()->assertForbidden();
        $this->saveText('Nice shop')->assertForbidden();
        $this->assertSame(0, ReviewDraft::count());

        $customers = User::create(['organization_id' => $this->owner->organization_id, 'system_role' => 'member', 'email_verified_at' => now(),
            'name' => 'Customers', 'email' => 'customers@test.local', 'password' => 'password']);
        StoreUser::create(['store_id' => $this->store->id, 'user_id' => $customers->id, 'role' => 'employee', 'permissions' => ['customers.update']]);
        $this->actingAs($customers);
        $this->suggest()->assertOk();
        $this->assertSame($customers->id, ReviewDraft::sole()->user_id);
    }

    public function test_the_edited_text_is_saved_trimmed_and_limited(): void
    {
        $url = $this->suggest()->json('url');

        $this->saveText("  My own words.\r\nGreat shop!  ")->assertOk()->assertJson(['text' => "My own words.\nGreat shop!", 'url' => $url]);
        $this->assertSame("My own words.\nGreat shop!", ReviewDraft::sole()->text);

        $this->saveText(str_repeat('a', 500))->assertOk();
        $this->saveText(str_repeat('a', 501))->assertStatus(422)->assertJsonValidationErrors('review_text');
        $this->saveText("  My own words.\r\nGreat shop!  ")->assertOk();
        $this->saveText('   ')->assertStatus(422)->assertJsonValidationErrors('review_text');
        $this->assertSame("My own words.\nGreat shop!", ReviewDraft::sole()->text);
    }

    public function test_the_public_page_shows_the_shop_and_the_review_and_records_the_first_opening(): void
    {
        $this->suggest();
        $this->saveText('Loved it <script>alert(1)</script>');
        $draft = ReviewDraft::sole();
        Auth::logout();

        $this->travelTo(now()->addHour());
        $this->get("/r/{$draft->token}")->assertOk()
            ->assertSee('Thank you for shopping at Ledger Store!')
            ->assertSee('Loved it &lt;script&gt;alert(1)&lt;/script&gt;', false)
            ->assertDontSee('<script>alert(1)', false)
            ->assertSee('href="' . self::LINK . '"', false)
            ->assertSee('Change it to describe your own experience')
            ->assertDontSee('Asha')
            ->assertDontSee($this->order->order_number);
        $opened = $draft->fresh()->opened_at;
        $this->assertNotNull($opened);

        $this->travelTo(now()->addDay());
        $this->get("/r/{$draft->token}")->assertOk();
        $this->assertTrue($opened->equalTo($draft->fresh()->opened_at), 'only the first opening is kept');

        $this->get('/r/' . str_repeat('x', 40))->assertNotFound();
    }

    public function test_a_link_without_a_scheme_gets_https_and_an_unusable_link_or_a_deleted_order_or_customer_closes_the_page(): void
    {
        $this->suggest();
        $token = ReviewDraft::sole()->token;
        Auth::logout();

        $this->store->setSetting('google_review_link', 'g.page/r/ledger-store/review');
        $this->get("/r/{$token}")->assertOk()->assertSee('href="https://g.page/r/ledger-store/review"', false);

        $this->store->setSetting('google_review_link', 'javascript:alert(1)');
        $this->get("/r/{$token}")->assertStatus(410)->assertSee('This link is no longer available')->assertDontSee('javascript:', false);

        $this->store->setSetting('google_review_link', self::LINK);
        $this->customer->delete();
        $this->get("/r/{$token}")->assertStatus(410);

        $this->customer->restore();
        $this->get("/r/{$token}")->assertOk();
        $this->order->delete();
        $this->get("/r/{$token}")->assertStatus(410);
    }

    public function test_a_connected_store_sends_the_review_with_text_template_with_the_review_and_its_page_link(): void
    {
        $this->connect();
        $url = $this->suggest()->json('url');

        $this->post("{$this->s()}/orders/{$this->order->id}/whatsapp/review", ['review_text' => " Edited review.\r\nGreat   shop! "])
            ->assertSessionHas('success')->assertSessionMissing('error');

        $request = $this->sent('POST', self::PHONE . '/messages')->sole();
        $this->assertSame('dukaandar_review_with_text', $request['template']['name']);
        $this->assertSame([
            ['type' => 'text', 'text' => 'Asha'], ['type' => 'text', 'text' => $this->order->order_number],
            ['type' => 'text', 'text' => 'Ledger Store'], ['type' => 'text', 'text' => 'Edited review. Great shop!'],
            ['type' => 'text', 'text' => $url],
        ], $request['template']['components'][0]['parameters'], 'the review on one line (Meta refuses new lines in a value)');

        $draft = ReviewDraft::sole();
        $this->assertSame("Edited review.\nGreat   shop!", $draft->text, 'the page keeps the text as typed');
        $this->assertNotNull($draft->sent_at);
        $message = WhatsappMessage::sole();
        $this->assertSame(['sent', 'review', 'dukaandar_review_with_text'], [$message->status, $message->purpose, $message->template_name]);
    }

    public function test_with_a_suggestion_the_review_with_text_template_must_be_approved_and_without_one_the_link_only_template(): void
    {
        $this->connect();
        $this->suggest();
        $this->templates($this->store, ['review_text' => 'PENDING']);

        $this->post("{$this->s()}/orders/{$this->order->id}/whatsapp/review", ['review_text' => 'Nice shop.'])
            ->assertSessionHas('error', fn ($e) => str_contains($e, 'Meta has not approved the WhatsApp template for this message yet (status: pending)'));
        $this->assertCount(0, $this->sent('POST', self::PHONE . '/messages'));

        $this->post("{$this->s()}/orders/{$this->order->id}/whatsapp/review")->assertSessionHas('success');
        $this->assertSame('dukaandar_review_request', $this->sent('POST', self::PHONE . '/messages')->sole()['template']['name']);

        WhatsappMessage::query()->delete();
        $this->templates($this->store, ['review' => 'REJECTED']);
        $this->post("{$this->s()}/orders/{$this->order->id}/whatsapp/review")->assertSessionHas('error');
        $this->post("{$this->s()}/orders/{$this->order->id}/whatsapp/review", ['review_text' => 'Nice shop.'])->assertSessionHas('success');
    }

    public function test_a_message_longer_than_meta_allows_is_refused_before_sending(): void
    {
        $this->connect();
        $this->store->setSetting('shop_name', str_repeat('S', 200));
        $this->customer->update(['name' => str_repeat('C', 200)]);
        $this->suggest();

        $this->post("{$this->s()}/orders/{$this->order->id}/whatsapp/review", ['review_text' => str_repeat('r', 500)])
            ->assertSessionHas('error', 'This message is too long for WhatsApp. Shorten the suggested review.');
        $this->assertCount(0, $this->sent('POST', self::PHONE . '/messages'));
        $this->assertSame(0, WhatsappMessage::count());

        $this->post("{$this->s()}/orders/{$this->order->id}/whatsapp/review", ['review_text' => str_repeat('r', 300)])->assertSessionHas('success');
    }

    public function test_a_send_without_the_text_keeps_the_google_link_and_an_empty_text_sends_nothing(): void
    {
        $this->connect();
        $this->suggest();

        $this->post("{$this->s()}/orders/{$this->order->id}/whatsapp/review", ['review_text' => '  '])
            ->assertSessionHasErrors('review_text');
        $this->assertCount(0, Http::recorded());

        $this->post("{$this->s()}/orders/{$this->order->id}/whatsapp/review")->assertSessionHas('success');
        $request = $this->sent('POST', self::PHONE . '/messages')->sole();
        $this->assertSame(self::LINK, $request['template']['components'][0]['parameters'][3]['text'], 'removed: the Google link, as before');
        $this->assertNull(ReviewDraft::sole()->sent_at);
    }

    public function test_the_order_page_gets_the_draft_and_the_message_with_its_page_link(): void
    {
        $this->connect();
        $props = fn () => $this->get("{$this->s()}/orders/{$this->order->id}")->assertOk()->viewData('page')['props'];

        $this->assertNull($props()['reviewDraft']);
        $this->assertNull($props()['whatsapp']['reviewTextPreview']);

        $json = $this->suggest()->json();
        $page = $props();
        $this->assertSame(['text' => $json['text'], 'url' => $json['url'], 'sent_at' => null, 'opened_at' => null], $page['reviewDraft']);
        $this->assertSame($json['preview'], $page['whatsapp']['reviewTextPreview']);
        $this->assertStringStartsWith("Hi Asha, thank you for your order {$this->order->order_number} from Ledger Store.", $json['preview']);
        $this->assertStringContainsString(self::LINK, $page['whatsapp']['reviewPreview'], 'the plain message keeps the Google link');
    }
}
