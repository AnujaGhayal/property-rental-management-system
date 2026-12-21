<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** UAE Emirates ID: 15 digits starting with 784, written 784-YYYY-NNNNNNN-N (dashes/spaces optional). */
class EmiratesId implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '') return;
        if (! is_string($value) || ! preg_match('/^784[\s-]?\d{4}[\s-]?\d{7}[\s-]?\d$/', trim($value))) {
            $fail('Enter a valid Emirates ID, e.g. 784-1990-1234567-1.');
        }
    }
}
