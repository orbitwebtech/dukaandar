<?php

namespace Tests\Concerns;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;

/**
 * Review suggestion tests: a fake of Google's Gemini generateContent (no real request, no key needed). Each call answers
 * with the next of $geminiReplies - a review text, or a callable returning the whole response - and, when they run out, a
 * new review text each time. Register it BEFORE FakesWhatsappCloudApi::fakeMeta(): Http stubs are tried in order and the
 * Meta fake answers every other URL.
 */
trait FakesGemini
{
    protected const GEMINI_KEY = 'gemini-test-key';

    /** @var array<int, string|callable> */
    protected array $geminiReplies = [];
    /** How many times Gemini was asked (also a call that "timed out": Http::recorded() keeps only answered ones). */
    protected int $geminiAnswered = 0;

    protected function fakeGemini(): void
    {
        config(['services.gemini.key' => self::GEMINI_KEY, 'services.gemini.model' => 'gemini-3.5-flash-lite', 'services.gemini.timeout' => 15]);

        Http::fake(['generativelanguage.googleapis.com/*' => function (Request $request) {
            $this->geminiAnswered++;
            $reply = array_shift($this->geminiReplies)
                ?? "Really enjoyed shopping at Ledger Store. Suggestion number {$this->geminiAnswered} was just what I wanted.";

            return is_callable($reply) ? $reply($request) : self::geminiText($reply);
        }]);
    }

    /** A complete generateContent answer with this text. */
    protected static function geminiText(string $text, string $finish = 'STOP'): \GuzzleHttp\Promise\PromiseInterface
    {
        return Http::response(['candidates' => [[
            'content' => ['role' => 'model', 'parts' => [['text' => $text]]],
            'finishReason' => $finish,
        ]]]);
    }

    /** The requests sent to Gemini so far. */
    protected function geminiRequests(): Collection
    {
        return collect(Http::recorded())->map(fn ($pair) => $pair[0])
            ->filter(fn (Request $r) => str_contains($r->url(), 'generativelanguage.googleapis.com'))->values();
    }
}
