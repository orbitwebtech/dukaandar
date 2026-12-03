<?php

namespace App\Casts;

use App\Support\BusinessTime;
use DateTimeInterface;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Orders M11: a DATETIME column that holds the shop's wall-clock time (offers.starts_at / ends_at, "stored as entered",
 * migration 000044). Read in the business time zone (App\Support\BusinessTime), so "5 Dec 00:00" is 00:00 IST, not
 * 00:00 UTC (05:30 IST) - and compared with now() as that instant. The stored text never changes:
 *  - a string is the shop's wall-clock time and is kept as it reads ('2026-12-05T10:00' -> '2026-12-05 10:00:00');
 *  - a date object keeps its instant and is written as the shop's wall-clock time of that instant.
 */
class BusinessDateTime implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?Carbon
    {
        return $value === null || $value === '' ? null : BusinessTime::parse((string) $value);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $at = $value instanceof DateTimeInterface ? Carbon::instance($value) : BusinessTime::parse((string) $value);

        return $at->setTimezone(BusinessTime::zone())->format('Y-m-d H:i:s');
    }
}
