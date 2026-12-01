<?php

namespace App\Support;

/**
 * P1: a finite-number validation rule. A JSON number too large for PHP (1e400, -1e400) arrives as INF / -INF: `numeric`
 * accepts it, but Laravel's min / max rules can't compare it (brick/math throws an exception those rules don't catch - an
 * HTTP 500). Placed right after `numeric`, in a rule list with `bail`, this refuses INF, -INF and NAN with Laravel's usual
 * message for a value that is not a number ("The cost field must be a number."), naming the field the way Laravel does.
 * Integer fields don't need it: `integer` already refuses a non-finite number, and `bail` stops there.
 */
final class FiniteNumber
{
    public static function rule(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail): void {
            if (is_float($value) && !is_finite($value)) {
                // translated with its :attribute placeholder intact, so the validator fills in the field's display name
                $fail('validation.numeric')->translate();
            }
        };
    }
}
