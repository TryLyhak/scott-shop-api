<?php

namespace App\Http\Requests;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A date that MySQL can store. TIMESTAMP columns only hold 1970 to 19 January 2038 (UTC),
 * so other dates must get a clear 422 instead of a database error (500).
 * Use it together with 'date' or 'date_format', which check that the value is a real date.
 */
class StorableDate implements ValidationRule
{
    // Whole days inside the real limits, so a time zone (at most 14 hours) can never cross them
    private const FIRST = '1970-01-02 00:00:00 UTC';

    private const END = '2038-01-01 00:00:00 UTC'; // the first moment that is refused

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $time = is_scalar($value) ? strtotime((string) $value) : false;
        if ($time === false) {
            return; // not a date: the 'date' rule already says so
        }

        // Only digits ("20300101000000") would be saved as a number of seconds, not as this date
        if (is_numeric($value) || $time < strtotime(self::FIRST) || $time >= strtotime(self::END)) {
            $fail(__('shop.date.out_of_range'));
        }
    }
}
