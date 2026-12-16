<?php

namespace App\Services\Review;

use App\Models\Order;
use App\Models\Store;
use App\Support\BusinessTime;
use Illuminate\Support\Facades\Cache;

/**
 * Review suggestion (user decision 2026-12-16): when the order page's "Suggest a review" may ask the writer (Gemini, free
 * tier - one quota for every shop). It is disabled, with the reason, when:
 *  - the writer has no key;
 *  - the writer failed in the last PAUSE_SECONDS (for every shop: the service is shared) - nobody keeps clicking a service
 *    that is down;
 *  - the shop asked DAILY_LIMIT times today (the shop's calendar day), so one shop can't use up the shared free quota.
 * Both counters live in the cache (no table).
 */
class ReviewSuggester
{
    public const DAILY_LIMIT = 100;
    public const PAUSE_SECONDS = 120;

    public const NOT_SET_UP = 'Review suggestions are not set up.';
    public const PAUSED = "Couldn't write a review right now. Try again in a few minutes.";
    public const LIMIT_REACHED = 'Daily limit of review suggestions reached. Try again tomorrow.';

    private const PAUSE_KEY = 'review-suggest:paused-until';

    public function __construct(private ReviewWriter $writer)
    {
    }

    /** Why "Suggest a review" is disabled for the store now, or null. */
    public function unavailableReason(Store $store): ?string
    {
        if (!$this->writer->isConfigured()) return self::NOT_SET_UP;
        if ((int) Cache::get(self::PAUSE_KEY, 0) > now()->getTimestamp()) return self::PAUSED;
        if ((int) Cache::get($this->countKey($store), 0) >= self::DAILY_LIMIT) return self::LIMIT_REACHED;

        return null;
    }

    /** @throws ReviewWriterFailed with the reason to show (the writer's own detail is in the log) */
    public function suggest(Store $store, Order $order, ?string $current): string
    {
        if ($reason = $this->unavailableReason($store)) throw new ReviewWriterFailed($reason);

        $key = $this->countKey($store);
        Cache::add($key, 0, now()->addDays(2));
        Cache::increment($key); // every request counts, a failed one too (it used the quota)

        try {
            return $this->writer->write($store, $order, $current);
        } catch (ReviewWriterFailed $e) {
            Cache::put(self::PAUSE_KEY, now()->addSeconds(self::PAUSE_SECONDS)->getTimestamp(), self::PAUSE_SECONDS);
            throw new ReviewWriterFailed(self::PAUSED, 0, $e);
        }
    }

    private function countKey(Store $store): string
    {
        return 'review-suggest:count:' . $store->id . ':' . BusinessTime::today();
    }
}
