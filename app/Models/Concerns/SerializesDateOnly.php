<?php

namespace App\Models\Concerns;

/**
 * Orders M11: date-only columns (listed in the model's $dateOnlyAttributes, each cast as 'date') reach the browser as the
 * plain stored day, 'Y-m-d' - not as Laravel's default timestamp form ('2026-12-01T00:00:00.000000Z'), which is that day's
 * 00:00 in the PHP time zone moved to UTC: with any zone ahead of UTC (IST) that reads as the day before, and a form that
 * sends it back would move the date one day on every save.
 *
 * Only the array / JSON form changes. The 'date' cast still does everything else exactly as before: what is stored, how it
 * is read ($model->order_date is a Carbon date) and whether a change makes the model dirty. (A 'date:Y-m-d' cast would
 * also change those - Laravel treats it as a custom datetime cast.)
 */
trait SerializesDateOnly
{
    public function attributesToArray()
    {
        $attributes = parent::attributesToArray();

        foreach ($this->dateOnlyAttributes ?? [] as $key) {
            if (array_key_exists($key, $attributes) && $attributes[$key] !== null) {
                $attributes[$key] = $this->getAttribute($key)?->format('Y-m-d');
            }
        }

        return $attributes;
    }
}
