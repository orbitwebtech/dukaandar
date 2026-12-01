<?php

namespace App\Support;

/**
 * Orders audit H4: the one definition of a valid customer WhatsApp number and of the messages about it, shared by the
 * order form's quick-add customer and the customers form. Numbers are first normalised by
 * Customer::normalizeWhatsapp() (unchanged); a valid result is "+" followed by 8-15 digits (15 = the international
 * maximum), so numbers of any country are accepted.
 */
final class WhatsappNumber
{
    public const INVALID = 'Enter a valid WhatsApp number.';

    /** A NORMALISED number (see Customer::normalizeWhatsapp) that can be stored. */
    public static function isValid(?string $normalized): bool
    {
        return is_string($normalized) && preg_match('/^\+\d{8,15}\z/', $normalized) === 1;
    }

    /**
     * Quick-add refusal when one of this store's active customers already has the number. $name is that customer's
     * name; null only if it can't be read (a simultaneous request's customer not visible to this transaction).
     */
    public static function alreadyBelongsTo(?string $name): string
    {
        return 'This WhatsApp number already belongs to ' . ($name ?? 'another customer') . '. Select them from the customer list instead.';
    }
}
