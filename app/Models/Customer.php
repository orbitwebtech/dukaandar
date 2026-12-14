<?php

namespace App\Models;

use App\Models\Concerns\SerializesDateOnly;
use App\Support\WhatsappNumber;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Deleted customers are soft-deleted (Orders audit C2): they leave every customer list and can't be picked for a
 * new order, while their orders, invoices and coupon history stay intact. Order history reaches them through
 * Order::customer(), which includes deleted customers.
 */
class Customer extends Model
{
    use SoftDeletes;
    use SerializesDateOnly;

    // Orders M11: date-only columns sent to the browser as the plain stored day (Concerns\SerializesDateOnly)
    protected array $dateOnlyAttributes = ['birthdate', 'anniversary', 'last_order_date'];

    protected $fillable = [
        'store_id', 'name', 'whatsapp', 'city', 'address', 'birthdate', 'anniversary', 'size_pref',
        'type', 'notes', 'total_orders', 'total_spent',
        'last_order_date', 'review_prompt_counter', 'reviewed_at',
    ];

    protected $casts = [
        'size_pref' => 'array',
        'total_spent' => 'decimal:2',
        'birthdate' => 'date',
        'anniversary' => 'date',
        'last_order_date' => 'date',
        'reviewed_at' => 'datetime',
    ];

    // MariaDB only (migration 000040): customers.active_flag exists just for the active-customer WhatsApp unique
    // index - it is never written by the app and is not page data
    protected $hidden = ['active_flag'];

    /** Customers Phase A (FA-L2): the size preferences a customer can have - the customers form's choices. */
    public const SIZES = ['S', 'M', 'L', 'XL', 'XXL', 'Custom'];

    /** Customers Phase A (CU-L4): the longest note, in characters (the form's limit too). */
    public const NOTES_MAX_LENGTH = 5000;

    /** Customers Phase A (FA-L3): the earliest birthdate / anniversary accepted. */
    public const EARLIEST_DATE = '1900-01-01';

    /**
     * Canonicalise a WhatsApp number to "+<countrycode><national>" (digits only). Shared by the customer
     * controllers and the backfill migration so stored values stay consistent.
     *
     * Customers audit CU-H1 (the forms' copy is normalizeWhatsapp() in resources/js/lib/whatsapp.js - keep in step;
     * tests/fixtures/whatsapp_normalization.json checks both):
     *  - a number with "+" keeps its country code; a number without one is an Indian number (+91);
     *  - an Indian number loses a trunk 0 or the country code typed again ("+91 0...", "+91 91...", "0091..."),
     *    which the forms used to save as part of the number (e.g. "+9109876543210", "+91919876543210").
     * Customers Phase A (FA-L6): another country's number loses ONE trunk 0 typed right after its code, only for the
     * codes whose 0 is a trunk prefix (WhatsappNumber::TRUNK_ZERO_CODES): "+44 07911 123456" -> "+447911123456". Any
     * other number is unchanged - a 0 that is part of the number (e.g. +39 06 ..., +225 07 ...) is kept.
     * Correction H1: a "+" and 10 digits number that is not a real mobile number of another country is a 10-digit
     * Indian number saved before CU-H1 without +91 (WhatsappNumber::isOldIndianNumber - the links read it as Indian
     * too): it keeps every digit, so saving that customer never changes it ("+9405123456" stays, not "+945123456").
     */
    public static function normalizeWhatsapp(?string $value): string
    {
        $raw = trim((string) $value);
        $digits = preg_replace('/\D/', '', $raw);
        if ($digits === '') {
            return '';
        }

        $international = str_starts_with($raw, '+') ? $digits : '91' . $digits;
        if (str_starts_with($international, '91')) {
            $international = '91' . self::indianNationalNumber(substr($international, 2));
        } elseif (!WhatsappNumber::isOldIndianNumber($international)) {
            $international = WhatsappNumber::withoutTrunkZero($international);
        }

        return '+' . $international;
    }

    /**
     * WhatsApp W2: the digits WhatsApp is addressed with (no "+") for a stored number - exactly what the wa.me links use
     * (normalizePhone() in resources/js/lib/whatsapp.js; keep in step - tests/fixtures/whatsapp_normalization.json "links"
     * checks both), so a message sent from the server reaches the same chat as the link. '' when there are no digits.
     */
    public static function whatsappLinkDigits(?string $value): string
    {
        $raw = trim((string) $value);
        $digits = preg_replace('/\D/', '', $raw);
        if ($digits === '') {
            return '';
        }
        $international = str_starts_with($raw, '+');

        if (strlen($digits) === 10 && !($international && WhatsappNumber::isTenDigitCountryNumber($digits))) {
            return '91' . $digits;
        }
        if (strlen($digits) === 11 && str_starts_with($digits, '0')) {
            return '91' . substr($digits, 1);
        }
        if (str_starts_with($digits, '91')) {
            return '91' . self::indianNationalNumber(substr($digits, 2));
        }

        return $international ? WhatsappNumber::withoutTrunkZero($digits) : $digits;
    }

    /**
     * CU-H1: the digits after +91 without a leading trunk 0 or a repeated country code. Indian numbers have 10 digits,
     * so only a longer number is shortened: by a leading "0", or by "91" followed by at least 10 digits - a 10-digit
     * number is never touched (e.g. 91987 65432 stays). A number left at another length is refused by
     * WhatsappNumber::isValid().
     */
    private static function indianNationalNumber(string $national): string
    {
        while (strlen($national) > 10) {
            if (str_starts_with($national, '0')) {
                $national = substr($national, 1);
            } elseif (strlen($national) >= 12 && str_starts_with($national, '91')) {
                $national = substr($national, 2);
            } else {
                break;
            }
        }

        return $national;
    }

    /**
     * CU-H1: the stored values that are the same customer as this normalised number, for the duplicate checks. For a
     * valid Indian number that is the number plus the three wrong forms the forms saved before the fix - trunk 0 kept
     * ("+910..."), country code pasted again ("+9191..."), a plain number read as another country's ("+" + the 10
     * digits) - so a customer saved wrongly is still found without changing their row. Otherwise just the number.
     * Customers Phase A:
     *  - NF-1: "+" and the 10 digits is left out when it is a real mobile number of another country (e.g. +91 65912 34567
     *    and Singapore's +65 9123 4567 - WhatsappNumber::isTenDigitCountryNumber, correction M1: the country's mobile
     *    pattern, not the code alone): two different customers;
     *  - FA-L6: a number of a trunk-0 country also matches its form with the trunk 0, as saved before FA-L6
     *    ("+447911123456" and "+4407911123456") - not when that form is an old Indian number (correction H1).
     *
     * @return list<string>
     */
    public static function whatsappLookupValues(string $normalized): array
    {
        if (preg_match('/^\+91([1-9]\d{9})\z/', $normalized, $m) !== 1) {
            $withTrunkZero = WhatsappNumber::withTrunkZero($normalized);

            return $withTrunkZero === null ? [$normalized] : [$normalized, $withTrunkZero];
        }

        $values = [$normalized, '+910' . $m[1], '+9191' . $m[1]];
        if (!WhatsappNumber::isTenDigitCountryNumber($m[1])) {
            $values[] = '+' . $m[1];
        }

        return $values;
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /** Customers audit CU-M5: the coupons issued to this customer (the customer list counts the active ones). */
    public function couponIssuances(): HasMany
    {
        return $this->hasMany(CouponIssuance::class);
    }

    public function updateStats(): void
    {
        // Orders audit C1: only orders of the customer's OWN store count, so an order of another store (one saved
        // before C1 could point at this customer) never inflates their stats or type.
        $this->total_orders = $this->orders()->where('store_id', $this->store_id)->whereIn('status', ['confirmed', 'delivered'])->count();
        $this->total_spent = $this->orders()->where('store_id', $this->store_id)->whereIn('status', ['confirmed', 'delivered'])->sum('total');
        $this->last_order_date = $this->orders()->where('store_id', $this->store_id)->whereIn('status', ['confirmed', 'delivered'])->max('order_date');

        if ($this->total_orders >= 5) {
            $this->type = 'vip';
        } elseif ($this->total_orders >= 2) {
            $this->type = 'regular';
        }

        $this->save();
    }
}
