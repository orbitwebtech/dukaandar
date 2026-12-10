<?php

namespace App\Support;

/**
 * Orders audit H4: the one definition of a valid customer WhatsApp number and of the messages about it, shared by the
 * order form's quick-add customer and the customers form. Numbers are first normalised by
 * Customer::normalizeWhatsapp(); a valid result is "+" followed by 8-15 digits (15 = the international maximum), so
 * numbers of any country are accepted - and, since Customers audit CU-H1, an Indian number has exactly 10 digits.
 */
final class WhatsappNumber
{
    public const INVALID = 'Enter a valid WhatsApp number.';

    /** Customers NEW-1: the refusal of a new "+" and 10 digits number read as an old Indian number (lacksCountryCode). */
    public const NEEDS_COUNTRY_CODE = 'Enter the number with its country code, e.g. +91 98765 43210.';

    /*
     * Customers Phase A (FA-L6 / FA-M1 / NF-1): country calling codes, taken from Google libphonenumber's numbering-plan
     * metadata (resources/PhoneNumberMetadata.xml, commit 260ac1d of 2026-12-02), looking at subscriber numbers only -
     * fixed-line, mobile and VoIP, the numbers that can have WhatsApp (not toll-free or other service numbers).
     * resources/js/lib/whatsapp.js keeps the same code
     * list and mobile-pattern table, and tests/fixtures/whatsapp_normalization.json checks both copies.
     */

    /**
     * FA-L6: codes whose "0" right after the code is a national trunk prefix: every territory of the code dials 0 before
     * a national number, and no number of the code starts with 0 - so "+44 07911 123456" is "+447911123456". India (+91)
     * also uses a trunk 0 but has its own rule (Customer::normalizeWhatsapp). Not listed - the 0 is kept - where it is
     * part of the number (e.g. +39 Italy, +378 San Marino, +225 Côte d'Ivoire, +229 Benin, +241 Gabon, +242 Congo,
     * +250 Rwanda, +226 Burkina Faso) or where the trunk prefix is not 0 or there is none (e.g. +1, +7, +34, +36, +65).
     */
    public const TRUNK_ZERO_CODES = [
        '20', '211', '212', '213', '218', '231', '232', '233', '234', '243', '249', '251', '252', '254', '255', '256',
        '260', '261', '262', '263', '264', '265', '27', '291', '31', '32', '33', '353', '355', '358', '359', '370',
        '373', '374', '377', '380', '381', '382', '383', '385', '386', '387', '389', '40', '41', '421', '423', '43',
        '44', '46', '49', '508', '51', '53', '54', '55', '57', '58', '590', '591', '593', '594', '595', '596', '598',
        '60', '61', '62', '63', '64', '66', '686', '81', '82', '84', '850', '855', '856', '86', '880', '886', '90',
        '92', '93', '94', '95', '961', '962', '963', '964', '966', '967', '970', '971', '972', '976', '977',
        '98', '994', '995', '996',
    ];

    /**
     * FA-M1 / NF-1 (correction M1): the MOBILE number pattern of every code whose mobile numbers can be "+" and 10 digits
     * in total - the national number after the code, exactly as libphonenumber's <mobile><nationalNumberPattern> of
     * the code's territories (joined with "|" where they differ: +599 BQ / CW; the same for +47 NO / SJ, +358 FI / AX).
     * A "+" and 10 digits value is that country's number only when the digits after the code match the pattern in full
     * (e.g. Singapore +65 9123 4567) - not because of the code alone. Any other "+" and 10 digits value is read as a
     * 10-digit Indian number saved before CU-H1 without +91 (e.g. "+9876543210", "+9512345678").
     * Codes not listed (e.g. +60, +62, +63, +66, +82, +86, +880) have no 10-digit-in-total mobile numbers in that data -
     * only landlines - so their "+" and 10 digits values stay Indian, as before.
     * Same table in resources/js/lib/whatsapp.js; tests/fixtures/whatsapp_normalization.json checks both copies.
     */
    public const TEN_DIGIT_MOBILE_PATTERNS = [
        '220' => '(?:(?:[23679]\d|4[015]|8(?:(?:3[35]|6[68]|99)\d|7(?:[27]\d|4[015])))\d|5(?:[0-489]\d|56))\d{4}|8[4-7]\d{5}', // GM
        '231' => '(?:(?:(?:22|33)0|555|7(?:6[01]|7\d)|88\d)\d|4(?:240|[67]))\d{5}|[56]\d{6}', // LR
        '238' => '(?:36|5[1-37-9]|9\d)\d{5}', // CV
        '239' => '900[5-9]\d{3}|9(?:0[1-9]|[89]\d)\d{4}', // ST
        '241' => '(?:(?:0[2-7]|7[467])\d|6(?:0[0-4]|10|[256]\d))\d{5}|[2-7]\d{6}', // GA
        '243' => '88\d{5}|(?:8[0-79]|9[016-9])\d{7}', // CD
        '246' => '38\d{5}', // IO
        '248' => '2[125-8]\d{5}', // SC
        '252' => '(?:(?:15|(?:3[59]|4[89]|6\d|7[0-35-9]|8[08])\d|9(?:0\d|[2-9]))\d|2(?:4\d|8))\d{5}|(?:[67]\d\d|904)\d{5}', // SO
        '269' => '[34]\d{6}', // KM
        '27' => '(?:1(?:3492[0-25]|4495[0235]|549(?:20|5[01]))|4[34]492[01])\d{3}|8[1-4]\d{3,7}|(?:2[27]|47|54)4950\d{3}|(?:1(?:049[2-4]|9[12]\d\d)|(?:50[0-2]|[67]\d\d)\d\d|8(?:5\d{3}|7(?:08[67]|158|28[5-9]|310)))\d{4}|(?:1[6-8]|28|3[2-69]|4[025689]|5[36-8])4920\d{3}|(?:12|[2-5]1)492\d{4}', // ZA
        '291' => '(?:17[1-3]|7\d\d)\d{4}', // ER
        '297' => '(?:290|5[69]\d|6(?:[03]0|22|4[0-2]|[69]\d)|7(?:[34]\d|7[07])|9(?:6[45]|9[4-8]))\d{4}', // AW
        '354' => '(?:38[589]\d\d|6(?:1[1-8]|2[0-6]|3[026-9]|4[014679]|5[0159]|6[0-69]|70|8[06-8]|9\d)|7(?:5[057]|[6-9]\d)|8(?:2[0-59]|[3-69]\d|8[238]))\d{4}', // IS
        '358' => '(?:4[0-8]|50)\d{4,8}', // FI / AX
        '372' => '(?:5\d{5}|8(?:1(?:0(?:0(?:00|[178]\d)|[3-9]\d\d)|(?:1(?:0[2-6]|1\d)|[2-79]\d\d)\d)|2(?:0(?:0(?:00|4\d)|[1-7]\d\d)|(?:(?:[124-69]\d|3[5-9])\d|7(?:[0-79]\d|8[013-9])|8(?:[2-6]\d|7[01]))\d)|[349]\d{4}))\d\d|5(?:(?:[02]\d|5[0-478])\d|1(?:[0-8]\d|95)|4[67]0|6(?:4[0-4]|5[1-589]))\d{3}', // EE
        '423' => '(?:6(?:(?:4[5-9]|5\d)\d|6(?:[024-68]\d|1[01]|3[7-9]|7[02]))\d|7(?:[37-9]\d|42|56))\d{4}', // LI
        '43' => '6(?:485|(?:5[0-3579]|6[013-9]|[7-9]\d)\d)\d{3,9}', // AT
        '45' => '(?:2[6-8]|6[78]|96)\d{6}|(?:2[0-59]|3[0-689]|[457]\d|6[0-69]|8[126-9]|9[1-47-9])[1-9]\d{5}', // DK
        '47' => '45(?:[0-24-9]\d|3[0-57-9])\d{4}|(?:4[016-8]|9\d)\d{6}', // NO / SJ
        '501' => '6[0-35-7]\d{5}', // BZ
        '507' => '(?:1[16]1|21[89]|6\d{3}|8(?:1[01]|7[23]))\d{4}', // PA
        '53' => '(?:5\d|6[2-4])\d{6}', // CU
        '592' => '(?:6\d\d|7(?:[0-6]\d|7[089]|8[016-9]))\d{4}', // GY
        '597' => '(?:6[08]|7[1-79]|8[1-9])\d{5}', // SR
        '599' => '(?:31(?:8[14-8]|9[14578])|416[14-9]|7(?:0[01]|7[07]|8\d|9[056])\d)\d{3}|953[01]\d{4}|9(?:5[12467]|6[5-9])\d{5}', // BQ | CW
        '64' => '2(?:[0-27-9]\d|6)\d{6,7}|2(?:1\d|75)\d{5}', // NZ
        '65' => '80[1-9]\d{5}|(?:8[1-9]|9[0-8])\d{6}', // SG
        '673' => '(?:22[89]|[78]\d\d)\d{4}', // BN
        '674' => '(?:222|55[3-9]|666|777|8\d\d|999)\d{4}', // NR
        '676' => '(?:5(?:4[0-5]|5[4-6])|6(?:[09]\d|3[02]|8[15-9])|(?:7\d|8[46-9])\d|999)\d{4}', // TO
        '677' => '(?:48|99[0-8]\d)\d{3}|(?:6[89]|7[1-9]|8[4-9]|9[0-8])\d{5}', // SB
        '678' => '(?:[58]\d|7[0-7])\d{5}', // VU
        '679' => '(?:[279]\d|45|5[01568]|8[034679])\d{5}', // FJ
        '680' => '(?:(?:46|83)[0-5]|(?:6[2-4689]|78)0)\d{4}|(?:45|77|88)\d{5}', // PW
        '683' => '(?:[56]|888[1-9])\d{3}', // NU
        '685' => '(?:7[1-35-8]|8(?:[3-7]|9\d{3}))\d{5}', // WS
        '688' => '(?:7[01]\d|90)\d{4}', // TV
        '690' => '7[2-4]\d{2,5}', // TK
        '691' => '31(?:00[67]|208|309)\d\d|(?:3(?:[2357]0[1-9]|602|804|905)|(?:820|9[2-7]\d)\d)\d{3}', // FM
        '692' => '(?:(?:23|54)5|329|45[35-8])\d{4}', // MH
        '95' => '(?:17[01]|9(?:2(?:[0-4]|[56]\d\d)|(?:3(?:[0-36]|4\d)|(?:6\d|8[89]|9[4-8])\d|7(?:3|40|[5-9]\d))\d|4(?:(?:[0245]\d|[1379])\d|88)|5[0-6])\d)\d{4}|9[69]1\d{6}|9(?:[68]\d|9[089])\d{5}', // MM
        '960' => '(?:46[46]|[79]\d\d)\d{4}', // MV
        '961' => '(?:(?:3|81)\d|7(?:[01]\d|6[013-9]|8[7-9]|9[0-4]))\d{5}', // LB
    ];

    /**
     * FA-L6: the digits of an international number ("+" left out) without the trunk 0 typed after a TRUNK_ZERO_CODES
     * code - one 0 only ("4407911123456" -> "447911123456"); any other number unchanged. Calling codes never begin
     * with one another, so at most one code matches.
     */
    public static function withoutTrunkZero(string $digits): string
    {
        $code = self::leadingCode($digits, self::TRUNK_ZERO_CODES);

        return ($code !== null && ($digits[strlen($code)] ?? '') === '0')
            ? $code . substr($digits, strlen($code) + 1)
            : $digits;
    }

    /**
     * FA-L6: a normalised number of a TRUNK_ZERO_CODES country as it was saved before FA-L6, with the trunk 0 kept
     * ("+447911123456" -> "+4407911123456"); null for any other number. Correction H1: also null when that form would
     * be "+" and 10 digits read as an old Indian number (isOldIndianNumber) - such a stored value is that Indian
     * customer, never normalised to this number (e.g. "+945123456" is not "+9405123456", an Indian 94051 23456).
     */
    public static function withTrunkZero(string $normalized): ?string
    {
        $digits = ltrim($normalized, '+');
        $code = self::leadingCode($digits, self::TRUNK_ZERO_CODES);
        if ($code === null || ($digits[strlen($code)] ?? '0') === '0') {
            return null;
        }
        $withZero = $code . '0' . substr($digits, strlen($code));

        return self::isOldIndianNumber($withZero) ? null : '+' . $withZero;
    }

    /**
     * FA-M1 / NF-1 (correction M1): whether 10 digits ("+" left out) are a real mobile number of another country - the
     * digits after the code match that code's TEN_DIGIT_MOBILE_PATTERNS pattern in full.
     */
    public static function isTenDigitCountryNumber(string $digits): bool
    {
        if (strlen($digits) !== 10) {
            return false;
        }
        $code = self::leadingCode($digits, array_map('strval', array_keys(self::TEN_DIGIT_MOBILE_PATTERNS)));

        return $code !== null
            && preg_match('/^(?:' . self::TEN_DIGIT_MOBILE_PATTERNS[$code] . ')\z/', substr($digits, strlen($code))) === 1;
    }

    /**
     * Correction H1: whether the digits of a "+" number ("+" left out) are "+" and 10 digits that are not a real
     * mobile number of another country (isTenDigitCountryNumber) - a 10-digit Indian number saved before CU-H1 without
     * +91 ("+9405123456"). The same test the WhatsApp links use (resources/js/lib/whatsapp.js normalizePhone): such a
     * number keeps every digit (no trunk 0 is dropped) and links to India.
     */
    public static function isOldIndianNumber(string $digits): bool
    {
        return strlen($digits) === 10 && !self::isTenDigitCountryNumber($digits);
    }

    /**
     * Customers NEW-1: whether a NORMALISED number is "+" and 10 digits read as an old Indian number (isOldIndianNumber,
     * e.g. "+9876543210" - typed with a "+" but without +91, or +98 picked with "76543210"). Such a number is stored
     * unchanged and links to India (+91 98765 43210), but the duplicate checks do not match it with that customer's
     * "+919876543210" - so a NEW or CHANGED number like this is refused (NEEDS_COUNTRY_CODE). A customer's stored,
     * unchanged number is never checked with this (F1 / NR-1), and Customer::normalizeWhatsapp is unchanged.
     */
    public static function lacksCountryCode(?string $normalized): bool
    {
        return is_string($normalized) && preg_match('/^\+\d{10}\z/', $normalized) === 1
            && self::isOldIndianNumber(substr($normalized, 1));
    }

    /** The code of $codes that $digits begin with, or null. */
    private static function leadingCode(string $digits, array $codes): ?string
    {
        foreach ($codes as $code) {
            if (str_starts_with($digits, $code)) {
                return $code;
            }
        }

        return null;
    }

    /**
     * A NORMALISED number (see Customer::normalizeWhatsapp) that can be stored. Customers audit CU-H1: no country code
     * starts with 0, and an Indian number (+91) is exactly 10 digits not starting with 0 - an incomplete or over-long
     * Indian number used to pass the 8-15 digit rule.
     */
    public static function isValid(?string $normalized): bool
    {
        if (!is_string($normalized) || preg_match('/^\+[1-9]\d{7,14}\z/', $normalized) !== 1) {
            return false;
        }

        return !str_starts_with($normalized, '+91') || preg_match('/^\+91[1-9]\d{9}\z/', $normalized) === 1;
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
