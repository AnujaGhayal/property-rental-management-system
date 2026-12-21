<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** A human name: letters (any script), spaces, apostrophes, dots and hyphens. Same rule as registration. */
class PersonName implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '') return;
        if (! is_string($value) || ! preg_match("/^[\pL\pM .’'\-]+$/u", trim($value))) {
            $fail('The :attribute may contain letters, spaces, apostrophes, dots and hyphens only.');
        }
    }
}
