<?php

namespace App\Services\Review;

use App\Models\Order;
use App\Models\ReviewDraft;
use App\Models\Store;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Review suggestion (user decision 2026-12-16): Google Gemini (free tier, REST generateContent - Google has no official PHP
 * library) writes the review from the shop name and at most two product names. Nothing else about the order is sent: never
 * the customer, their number, the order number or prices. The key goes in the x-goog-api-key header, never in the URL or
 * the log. Any answer that is not a complete, plain review is a failure (ReviewWriterFailed) - nothing half-written is shown.
 */
class GeminiReviewWriter implements ReviewWriter
{
    private const ENDPOINT = 'https://generativelanguage.googleapis.com/v1beta/models/%s:generateContent';

    /** A shorter answer is not a review; a longer one would not fit the WhatsApp message (ReviewDraft::MAX_LENGTH). */
    private const MIN_LENGTH = 40;

    /** A longer product name is cut (a description or codes, not what a customer would write). */
    private const MAX_NAME_LENGTH = 60;

    private const INSTRUCTIONS = <<<'TXT'
        You write a short Google review that a shop's customer can copy, change and post as their own.
        Write it in English, in the first person, as the customer, in 2 to 4 sentences and under 350 characters.
        Mention the shop by name and, if given, the products bought, in a natural way that suits the kind of products
        (for example fresh and tasty for food, comfortable for clothes, strong for tools).
        Do not invent anything beyond what is given: no prices, discounts, delivery, dates or staff names.
        No star ratings, numbers of stars, emojis, hashtags or quotation marks.
        Reply with the review text only.
        TXT;

    public function isConfigured(): bool
    {
        return filled(config('services.gemini.key'));
    }

    public function write(Store $store, Order $order, ?string $differentFrom = null): string
    {
        $model = (string) config('services.gemini.model');

        try {
            $response = Http::withHeaders(['x-goog-api-key' => (string) config('services.gemini.key')])
                ->acceptJson()
                ->connectTimeout(5)
                ->timeout(max(1, (int) config('services.gemini.timeout', 15)))
                ->post(sprintf(self::ENDPOINT, rawurlencode($model)), $this->body($store, $order, $differentFrom));
        } catch (Throwable $e) {
            throw $this->failed($store, 'no answer (' . class_basename($e) . ')');
        }

        if (!$response->successful()) {
            throw $this->failed($store, 'HTTP ' . $response->status() . ' ' . mb_substr((string) $response->json('error.status'), 0, 60));
        }

        if ($blocked = $response->json('promptFeedback.blockReason')) throw $this->failed($store, "prompt blocked ({$blocked})");
        $finish = (string) $response->json('candidates.0.finishReason');
        if ($finish !== 'STOP') throw $this->failed($store, 'finish reason ' . ($finish ?: 'missing'));

        $text = collect((array) $response->json('candidates.0.content.parts'))
            ->reject(fn ($part) => !is_array($part) || !empty($part['thought']))
            ->map(fn ($part) => (string) ($part['text'] ?? ''))
            ->implode('');
        $text = self::clean($text);

        $length = mb_strlen($text);
        if ($length < self::MIN_LENGTH || $length > ReviewDraft::MAX_LENGTH) throw $this->failed($store, "answer of {$length} characters");

        return $text;
    }

    /** The generateContent request: the instructions, then the shop and what was bought (and the text to differ from). */
    private function body(Store $store, Order $order, ?string $differentFrom): array
    {
        $shop = self::clean($store->getSetting('shop_name')) ?: self::clean($store->name);
        $names = $this->productNames($order);

        $ask = "Shop: {$shop}\nProducts bought: " . ($names ? implode(', ', $names) : '(not given)');
        if (filled($differentFrom)) {
            $ask .= "\nWrite a clearly different review from this one: " . self::clean($differentFrom);
        }

        return [
            'systemInstruction' => ['parts' => [['text' => self::INSTRUCTIONS]]],
            'contents' => [['role' => 'user', 'parts' => [['text' => $ask]]]],
            // room for the model's (minimal) thinking too: it counts against this limit
            'generationConfig' => ['maxOutputTokens' => 1024],
        ];
    }

    /** @return string[] at most two distinct product names, in the order's line order (free reward lines left out) */
    private function productNames(Order $order): array
    {
        $order->loadMissing('items.product');
        $names = [];
        foreach ($order->items as $item) {
            if ($item->is_reward) continue;
            $name = mb_substr(self::clean($item->product?->name), 0, self::MAX_NAME_LENGTH);
            if ($name === '') continue;
            $names[mb_strtolower($name)] ??= $name;
            if (count($names) === 2) break;
        }

        return array_values($names);
    }

    private function failed(Store $store, string $detail): ReviewWriterFailed
    {
        Log::warning('Review suggestion: Gemini gave no usable review', [
            'store_id' => $store->id, 'model' => (string) config('services.gemini.model'), 'detail' => $detail,
        ]);

        return new ReviewWriterFailed($detail);
    }

    /** One line, no surrounding quotes (the model is asked for none; some still add them). */
    private static function clean(?string $value): string
    {
        $value = trim(preg_replace('/\s+/u', ' ', (string) $value));

        return trim(preg_replace('/^["“”\'‘’]+|["“”\'‘’]+$/u', '', $value));
    }
}
