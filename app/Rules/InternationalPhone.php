<?php

namespace App\Rules;

use App\Services\OtpService;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** E.164 mobile number (+ country code, 8-15 digits). Spaces, dashes, dots and brackets are tolerated; letters are not. */
class InternationalPhone implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '') return;
        if (! is_string($value) || ! preg_match('/^[+0-9().\s-]+$/', $value) || ! OtpService::isValidPhone(OtpService::normalise($value))) {
            $fail('Enter the number in international format with the country code, e.g. +971501234567.');
        }
    }
}
