<?php

namespace App\Support;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Orders M11 (approved 2026-12-03, Option B): the shop's own clock.
 *
 * The application keeps running in UTC (config app.timezone) and every timestamp column (created_at, updated_at, ...)
 * keeps holding UTC - nothing stored is converted. What a shop calls "today", "this week / month", an hour of its day,
 * a birthday or an offer's start / end time is in the business time zone (config app.business_timezone, Asia/Kolkata):
 *  - date columns (orders.order_date, expenses.expense_date, ...) already hold the shop's calendar day, as typed;
 *  - a range of the shop's days compares with a date column as it is, and with a timestamp column through ->utc();
 *  - offer schedules (offers.starts_at / ends_at, DATETIME) are the shop's wall-clock time, as typed
 *    (App\Casts\BusinessDateTime reads them in this zone, so they are compared with the clock as the right instant).
 * Without it, from 00:00 to 05:30 IST the app's "today" was still yesterday, and an offer typed to start at 00:00
 * started at 05:30.
 */
final class BusinessTime
{
    public static function zone(): string
    {
        return (string) config('app.business_timezone', 'Asia/Kolkata');
    }

    /** Now on the shop's clock: the same instant as now(); its day, month and hour are the shop's. */
    public static function now(): Carbon
    {
        return Carbon::now(self::zone());
    }

    /** The shop's calendar day, 'Y-m-d' (the default order / expense date, a duplicated order's date, export names). */
    public static function today(): string
    {
        return self::now()->toDateString();
    }

    /**
     * The shop's calendar day as a plain date: 00:00 in the APP time zone, like the date casts give for date columns - so
     * day arithmetic with a date column (a birthday) stays in one zone.
     */
    public static function todayDate(): Carbon
    {
        return Carbon::createFromFormat('!Y-m-d', self::today());
    }

    /** A date / wall-clock time as the shop reads it ('2026-12-05', '2026-12-05T10:00', '2026-12-05 10:00:00') -> the instant. */
    public static function parse(string $value): Carbon
    {
        return Carbon::parse($value, self::zone());
    }

    /** The hour of the shop's day (0-23) at which a stored (UTC) timestamp falls. */
    public static function hourOf(CarbonInterface|string $timestamp): int
    {
        $at = $timestamp instanceof CarbonInterface
            ? Carbon::instance($timestamp)
            : Carbon::parse($timestamp, (string) config('app.timezone'));

        return (int) $at->setTimezone(self::zone())->hour;
    }
}
