<?php

namespace App\Support;

/**
 * Preset reasons of a manual stock adjustment (Adjust Stock, approved decisions D7 / C6). A reason is mandatory and
 * must belong to the chosen direction; "Other" also needs a note. The key is stored in stock_movements.reason.
 */
final class StockAdjustmentReasons
{
    public const OTHER = 'other';

    public const INCREASE = [
        'received_without_bill' => 'Received without purchase bill',
        'found_in_count' => 'Found during stock count',
        'customer_return' => 'Returned by customer',
        'count_correction' => 'Stock count correction',
        self::OTHER => 'Other',
    ];

    public const DECREASE = [
        'damaged' => 'Damaged',
        'expired' => 'Expired',
        'lost_or_stolen' => 'Lost or stolen',
        'used_internally' => 'Used internally / sample',
        'returned_to_supplier' => 'Returned to supplier',
        'count_correction' => 'Stock count correction',
        self::OTHER => 'Other',
    ];

    /** Valid reason keys for a direction ('increase' / 'decrease'); none for anything else. */
    public static function keysFor(?string $direction): array
    {
        return array_keys(match ($direction) {
            'increase' => self::INCREASE,
            'decrease' => self::DECREASE,
            default => [],
        });
    }

    /** The label of a stored reason key (either direction), or null for keys that are not presets. */
    public static function label(?string $key): ?string
    {
        return $key === null ? null : (self::INCREASE[$key] ?? self::DECREASE[$key] ?? null);
    }

    /** For the Adjust Stock form: ['increase' => [['value' => key, 'label' => text], ...], 'decrease' => [...]] (in display order). */
    public static function forForm(): array
    {
        $list = fn (array $reasons) => array_map(fn ($key, $label) => ['value' => $key, 'label' => $label], array_keys($reasons), $reasons);

        return ['increase' => $list(self::INCREASE), 'decrease' => $list(self::DECREASE)];
    }
}
