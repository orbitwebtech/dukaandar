<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\ReviewDraft;
use App\Services\Review\ReviewSuggester;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\FakesGemini;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * Review suggestion with Google Gemini (user decision 2026-12-16, free tier, no fallback writer): what is sent (the shop
 * and at most two product names - never the customer, their number, the order number or the key in the body), and when
 * "Suggest a review" is disabled - no key, a failure in the last 2 minutes (for every shop), the shop's daily limit.
 */
class ReviewSuggestionGeminiTest extends TestCase
{
    use StockLedgerFixtures, FakesGemini;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedgerFixtures();
        $this->order = $this->createOrder([$this->line($this->saree, 1, $this->red), $this->line($this->shirt, 1), $this->line($this->cap, 2)]);
        $this->store->setSetting('google_review_link', 'https://g.page/r/ledger-store/review');
        $this->fakeGemini();
    }

    private function suggest()
    {
        return $this->postJson("{$this->s()}/orders/{$this->order->id}/review-draft/suggest");
    }

    private function blockedOnThePage(): ?string
    {
        return $this->get("{$this->s()}/orders/{$this->order->id}")->assertOk()->viewData('page')['props']['reviewSuggestBlocked'];
    }

    public function test_the_request_carries_only_the_shop_and_two_product_names_with_the_key_in_a_header(): void
    {
        $this->store->setSetting('shop_name', ' Sharma   Fashion ');
        $this->suggest()->assertOk();

        $request = $this->geminiRequests()->sole();
        $this->assertSame('https://generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite:generateContent', $request->url());
        $this->assertSame([self::GEMINI_KEY], $request->header('x-goog-api-key'));

        $ask = $request['contents'][0]['parts'][0]['text'];
        $this->assertSame("Shop: Sharma Fashion\nProducts bought: Silk Saree, Cotton Shirt", $ask, 'the shop name setting, two products in line order');
        $this->assertStringContainsString('No star ratings', $request['systemInstruction']['parts'][0]['text']);

        $body = $request->body();
        foreach (['Asha', '919999999991', $this->order->order_number, self::GEMINI_KEY, 'Cap'] as $never) {
            $this->assertStringNotContainsString($never, $body, "{$never} is never sent");
        }
        $this->assertNull($this->blockedOnThePage(), 'the button is enabled');
    }

    public function test_try_another_asks_for_a_different_text_than_the_one_shown(): void
    {
        $first = $this->suggest()->json('text');
        $second = $this->suggest()->json('text');

        $this->assertNotSame($first, $second);
        $this->assertStringNotContainsString('different', $this->geminiRequests()[0]['contents'][0]['parts'][0]['text']);
        $this->assertStringEndsWith("Write a clearly different review from this one: {$first}", $this->geminiRequests()[1]['contents'][0]['parts'][0]['text']);
        $this->assertSame($second, ReviewDraft::sole()->text);
    }

    public static function failures(): array
    {
        return [
            'server error' => [fn () => Http::response(['error' => ['status' => 'INTERNAL']], 500)],
            'free limit used up' => [fn () => Http::response(['error' => ['status' => 'RESOURCE_EXHAUSTED']], 429)],
            'key refused' => [fn () => Http::response(['error' => ['status' => 'PERMISSION_DENIED']], 403)],
            'no answer in time' => [fn () => throw new ConnectionException('timed out')],
            'prompt blocked' => [fn () => Http::response(['promptFeedback' => ['blockReason' => 'SAFETY']])],
            'stopped for safety' => [fn () => self::geminiText('Really enjoyed shopping at Ledger Store, lovely things', 'SAFETY')],
            'cut off' => [fn () => self::geminiText('Really enjoyed shopping at Ledger Store and the', 'MAX_TOKENS')],
            'empty' => [fn () => self::geminiText('   ')],
            'too short' => [fn () => self::geminiText('Nice shop.')],
            'too long for WhatsApp' => [fn () => self::geminiText(str_repeat('Great shop. ', 50))],
            'only thinking' => [fn () => Http::response(['candidates' => [['content' => ['parts' => [['text' => str_repeat('thinking ', 10), 'thought' => true]]], 'finishReason' => 'STOP']]])],
        ];
    }

    #[DataProvider('failures')]
    public function test_a_failure_saves_nothing_and_disables_suggestions_for_two_minutes(callable $failure): void
    {
        $this->geminiReplies = [$failure];

        $this->suggest()->assertStatus(422)
            ->assertExactJson(['message' => ReviewSuggester::PAUSED, 'suggest_unavailable' => true, 'retry_after' => 120]);
        $this->assertSame(0, ReviewDraft::count(), 'nothing half-written is saved');
        $this->assertSame(ReviewSuggester::PAUSED, $this->blockedOnThePage());

        $this->suggest()->assertStatus(422)->assertJson(['message' => ReviewSuggester::PAUSED])->assertJsonMissing(['retry_after' => 120]);
        $this->assertSame(1, $this->geminiAnswered, 'Gemini is not asked again during the pause');

        $this->travel(121)->seconds();
        $this->assertNull($this->blockedOnThePage());
        $this->suggest()->assertOk();
        $this->assertSame(1, ReviewDraft::count());
    }

    public function test_a_failure_keeps_the_shown_review_which_can_still_be_edited(): void
    {
        $first = $this->suggest()->json('text');
        $this->geminiReplies = [fn () => Http::response([], 503)];
        $this->suggest()->assertStatus(422);

        $this->assertSame($first, ReviewDraft::sole()->text);
        $this->putJson("{$this->s()}/orders/{$this->order->id}/review-draft", ['review_text' => 'My own words about Ledger Store.'])->assertOk();
        $this->assertSame('My own words about Ledger Store.', ReviewDraft::sole()->text);
    }

    public function test_without_a_key_the_button_is_disabled_and_gemini_is_never_asked(): void
    {
        config(['services.gemini.key' => null]);

        $this->assertSame(ReviewSuggester::NOT_SET_UP, $this->blockedOnThePage());
        $this->suggest()->assertStatus(422)->assertExactJson(['message' => ReviewSuggester::NOT_SET_UP, 'suggest_unavailable' => true]);
        $this->assertCount(0, $this->geminiRequests());
        $this->assertSame(0, ReviewDraft::count());
    }

    public function test_a_shop_gets_at_most_the_daily_limit_of_suggestions_a_day(): void
    {
        $suggester = app(ReviewSuggester::class);
        for ($i = 1; $i < ReviewSuggester::DAILY_LIMIT; $i++) {
            $suggester->suggest($this->store, $this->order, null);
        }
        $this->suggest()->assertOk(); // the 100th
        $this->assertSame(ReviewSuggester::DAILY_LIMIT, $this->geminiRequests()->count());

        $this->suggest()->assertStatus(422)->assertExactJson(['message' => ReviewSuggester::LIMIT_REACHED, 'suggest_unavailable' => true]);
        $this->assertSame(ReviewSuggester::LIMIT_REACHED, $this->blockedOnThePage());
        $this->assertSame(ReviewSuggester::DAILY_LIMIT, $this->geminiRequests()->count());

        $this->travelTo(\App\Support\BusinessTime::now()->addDay()->startOfDay()->addMinute());
        $this->assertNull($this->blockedOnThePage(), "the shop's next day");
        $this->suggest()->assertOk();
    }

    public function test_the_request_never_puts_the_key_in_the_url(): void
    {
        $this->geminiReplies = [function (Request $request) {
            $this->assertStringNotContainsString(self::GEMINI_KEY, $request->url());

            return self::geminiText('Really enjoyed shopping at Ledger Store, everything was lovely.');
        }];
        $this->suggest()->assertOk();
    }
}
