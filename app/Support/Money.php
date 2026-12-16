<?php

namespace App\Support;

class Money
{
    public static function format(string|int|float|null $amount, ?string $currency = null): string
    {
        $currency ??= app(\App\Services\SettingsService::class)->currency();
        return $currency.' '.number_format((float) ($amount ?? 0), 2);
    }

    /** Convert a decimal string to integer cents without float rounding errors. */
    public static function toCents(string|int|float $amount): int
    {
        return (int) round(((float) $amount) * 100);
    }

    public static function fromCents(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }
}
