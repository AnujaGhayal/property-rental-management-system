<?php

namespace App\Filament\Resources\Rentals\Support;

use App\Services\InstalmentCalculator;
use App\Services\MidtermCalculator;
use App\Support\Money;
use Carbon\Carbon;

/** Live, derived numbers for the Midterm registration wizard (never typed in by the user). */
final class MidtermMath
{
    /** Whole months between the dates (both days inclusive), or null when the period is not a valid whole-month agreement. */
    public static function months(mixed $start, mixed $end): ?int
    {
        if (blank($start) || blank($end)) return null;
        try {
            $s = Carbon::parse($start)->startOfDay();
            $e = Carbon::parse($end)->startOfDay();
        } catch (\Throwable) {
            return null;
        }
        if ($e->lte($s)) return null;
        $months = (int) round($s->diffInDays($e->copy()->addDay()) / 30.4375);
        if ($months < 1 || $months > 36 || ! $s->copy()->addMonthsNoOverflow($months)->subDay()->equalTo($e)) return null;

        return $months;
    }

    public static function periodSummary(mixed $start, mixed $end): ?array
    {
        if (! self::months($start, $end)) return null;

        return app(MidtermCalculator::class)->summarise($start, $end, []);
    }

    public static function contractTotal(mixed $start, mixed $end, mixed $annualRent): ?string
    {
        $m = self::months($start, $end);

        return $m && is_numeric($annualRent) ? app(InstalmentCalculator::class)->contractTotal((string) $annualRent, $m) : null;
    }

    /** @param array<int|string, array<string,mixed>> $rows repeater rows */
    public static function scheduleRows(array $rows): array
    {
        return collect($rows)->filter(fn ($r) => ! empty($r['due_date']) && is_numeric($r['amount'] ?? null))->map(fn ($r) => [
            'due_date' => Carbon::parse($r['due_date'])->toDateString(),
            'amount' => (string) $r['amount'],
            'paid_amount' => (string) (is_numeric($r['paid_amount'] ?? null) ? $r['paid_amount'] : 0),
            'paid_at' => ! empty($r['paid_at']) ? Carbon::parse($r['paid_at'])->toDateString() : null,
        ])->values()->all();
    }

    public static function scheduleSummary(mixed $start, mixed $end, array $rows): ?array
    {
        $rows = self::scheduleRows($rows);
        if (! $rows || ! self::months($start, $end)) return null;

        return app(MidtermCalculator::class)->summarise($start, $end, $rows);
    }

    public static function fmtDate(?string $d): string
    {
        return $d ? Carbon::parse($d)->format('d M Y') : '—';
    }

    public static function money(?string $v): string
    {
        return $v === null ? '—' : Money::format($v);
    }
}
