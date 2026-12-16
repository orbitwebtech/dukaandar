<?php

namespace App\Services\Review;

use App\Models\Order;
use App\Models\Store;

/**
 * The built-in review writer (user decision 2026-12-16: free, no AI service, nothing leaves the server): one sentence picked
 * at random from each list - opening (with the shop name), the products bought (at most two product names; general
 * wording when the order has none), the shop, closing - 8 x 8 x 8 x 8 combinations. English only. No star rating or other
 * score is ever written; the customer is asked on the page to change the text to describe their own experience.
 */
class PhraseReviewWriter implements ReviewWriter
{
    private const OPENINGS = [
        'Had a really good shopping experience at {shop}.',
        'Very happy with my recent purchase from {shop}.',
        '{shop} is now one of my favourite places to shop.',
        'I recently shopped at {shop} and I am glad I did.',
        'Great experience shopping at {shop}.',
        'Really enjoyed shopping at {shop}.',
        'My visit to {shop} was a pleasant one.',
        'Happy customer of {shop}!',
    ];

    // {items} one or two product names; {is} / {it} / {looks} agree with how many
    private const ITEM_LINES = [
        'The {items} I bought {is} exactly what I was looking for.',
        'I bought the {items} and the quality is really good.',
        'Loved the {items}, great quality for the price.',
        'The {items} {is} even better than I expected.',
        'Really happy with the {items}. The finish and quality are very nice.',
        'I picked up the {items} and I am very pleased with {it}.',
        'The {items} {looks} great and the quality feels premium.',
        'Got the {items} and I would happily recommend {it}.',
    ];

    private const GENERAL_ITEM_LINES = [
        'The products are of really good quality.',
        'Everything I bought is great quality and good value for money.',
        'Really happy with what I bought, the quality is very nice.',
        'The quality of the products is excellent.',
        'What I bought is exactly what I was looking for.',
        'The things I bought are even better than I expected.',
        'Very pleased with my purchase, the finish is really nice.',
        'Good quality products at a fair price.',
    ];

    private const SHOP_LINES = [
        'The staff were friendly and helped me choose.',
        'Good collection to choose from and reasonable prices.',
        'The service was quick and very polite.',
        'Prices are fair and there is a wide range.',
        'The team was patient and gave good suggestions.',
        'Everything was handled smoothly.',
        'Friendly service and a nice range of options.',
        'Billing was quick and the staff were very helpful.',
    ];

    private const CLOSINGS = [
        'Will definitely shop here again!',
        'Highly recommended.',
        'I would recommend this shop to my friends and family.',
        'Looking forward to my next visit.',
        'Thank you, and keep up the good work!',
        'Definitely worth a visit.',
        'Will be coming back for more.',
        'Very satisfied overall.',
    ];

    /** A longer product name is left out (a description or codes, not what a customer would write). */
    private const MAX_NAME_LENGTH = 40;

    public function write(Store $store, Order $order, ?string $differentFrom = null): string
    {
        $shop = self::clean($store->getSetting('shop_name')) ?: self::clean($store->name);
        $names = $this->productNames($order);

        // 4,096 combinations: a different text is found within a few tries
        for ($try = 0; $try < 20; $try++) {
            $text = $this->compose($shop, $names);
            if ($text !== $differentFrom) break;
        }

        return $text;
    }

    /** @return string[] at most two distinct product names, in the order's line order (free reward lines left out) */
    private function productNames(Order $order): array
    {
        $order->loadMissing('items.product');
        $names = [];
        foreach ($order->items as $item) {
            if ($item->is_reward) continue;
            $name = self::clean($item->product?->name);
            if ($name === '' || mb_strlen($name) > self::MAX_NAME_LENGTH) continue;
            $names[mb_strtolower($name)] ??= $name;
            if (count($names) === 2) break;
        }

        return array_values($names);
    }

    private function compose(string $shop, array $names): string
    {
        $itemLine = $names
            ? strtr(self::pick(self::ITEM_LINES), [
                '{items}' => implode(' and ', $names),
                '{is}' => count($names) > 1 ? 'are' : 'is',
                '{it}' => count($names) > 1 ? 'them' : 'it',
                '{looks}' => count($names) > 1 ? 'look' : 'looks',
            ])
            : self::pick(self::GENERAL_ITEM_LINES);

        return implode(' ', [
            strtr(self::pick(self::OPENINGS), ['{shop}' => $shop]),
            $itemLine,
            self::pick(self::SHOP_LINES),
            self::pick(self::CLOSINGS),
        ]);
    }

    private static function pick(array $list): string
    {
        return $list[random_int(0, count($list) - 1)];
    }

    private static function clean(?string $value): string
    {
        return trim(preg_replace('/\s+/u', ' ', (string) $value));
    }
}
