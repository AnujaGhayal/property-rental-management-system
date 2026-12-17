<?php

namespace App\Services;

use App\Support\Money;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use InvalidArgumentException;

/**
 * Builds payment schedules. All arithmetic is done in integer cents.
 * Rent is the ANNUAL (12-month) rent; the contract total for N months is annual * N / 12.
 */
class InstalmentCalculator
{
    public const MIN = 1;
    public const MAX = 12;          // limit for a FIXED plan (the tenant picks 1..12 payments)
    public const MAX_MONTHLY = 36;  // a MONTHLY plan pays once per month for the whole term (any term length)

    /** A plan is valid when 1..12 instalments are chosen, or one per month (monthly) for any term. */
    public static function validCount(int $count, int $months): bool
    {
        return $months >= 1 && $count >= self::MIN && $count <= $months && ($count <= self::MAX || $count === $months);
    }

    /** Number of payments for a plan choice: monthly = one per month of the term, otherwise the chosen count. */
    public static function countFor(?string $plan, int $months, int $chosen): int
    {
        return $plan === 'monthly' ? $months : $chosen;
    }

    /** Monthly = one payment per month of a multi-month term. */
    public static function isMonthly(int $count, int $months): bool { return $months > 1 && $count === $months; }

    public static function planLabel(int $count, int $months): string
    {
        return self::isMonthly($count, $months) ? "Monthly ({$count} payments)" : ($count === 1 ? '1 (pay in full)' : "{$count} instalments");
    }

    public function contractTotal(string|float $annualRent, int $months): string
    {
        return Money::fromCents((int) round(Money::toCents($annualRent) * $months / 12));
    }

    /**
     * Equal schedule: 1..12 instalments spread across the contract term.
     * Remainder cents go to the earliest instalments so the sum always equals the contract total exactly.
     * @return array<int, array{sequence:int, period_start:string, period_end:string, due_date:string, amount:string}>
     */
    public function generate(CarbonInterface|string $start, int $months, string|float $annualRent, int $count): array
    {
        if ($months < 1) throw new InvalidArgumentException('Duration must be at least one month.');
        if ($count > $months) throw new InvalidArgumentException('Instalments cannot exceed the number of months in the agreement.');
        if (! self::validCount($count, $months)) throw new InvalidArgumentException('Choose 1 to 12 instalments, or the monthly plan (one payment per month).');

        $start = Carbon::parse($start)->startOfDay();
        $end = $start->copy()->addMonthsNoOverflow($months)->subDay();
        $total = Money::toCents($this->contractTotal($annualRent, $months));
        $base = intdiv($total, $count);
        $rem = $total - $base * $count;

        $rows = [];
        for ($i = 0; $i < $count; $i++) {
            $ps = $start->copy()->addMonthsNoOverflow(intdiv($i * $months, $count));
            $nextStart = $i + 1 < $count ? $start->copy()->addMonthsNoOverflow(intdiv(($i + 1) * $months, $count)) : null;
            $rows[] = [
                'sequence' => $i + 1,
                'period_start' => $ps->toDateString(),
                'period_end' => ($nextStart ? $nextStart->copy()->subDay() : $end)->toDateString(),
                'due_date' => $ps->toDateString(),
                'amount' => Money::fromCents($base + ($i < $rem ? 1 : 0)),
            ];
        }
        return $rows;
    }

    /**
     * Validate an explicit (possibly unequal) schedule against the agreed contract total.
     * @return string[] error messages (empty when valid)
     */
    public function validateSchedule(array $rows, string|float $expectedTotal, CarbonInterface|string $start, CarbonInterface|string $end): array
    {
        $errors = [];
        $n = count($rows);
        $start = Carbon::parse($start)->startOfDay();
        $end = Carbon::parse($end)->startOfDay();
        $months = max(1, (int) round($start->floatDiffInMonths($end->copy()->addDay())));
        // 1..12 payments, or one per month (monthly plan) for longer terms
        if ($n < self::MIN || ($n > self::MAX && $n !== $months)) return ['The payment schedule must contain between 1 and 12 instalments, or one per month for a monthly plan.'];
        $sum = 0;
        foreach ($rows as $i => $r) {
            $label = 'Instalment '.($i + 1);
            if (empty($r['due_date'])) { $errors[] = "$label: due date is required."; continue; }
            if (! isset($r['amount']) || ! is_numeric($r['amount']) || (float) $r['amount'] <= 0) { $errors[] = "$label: amount must be greater than zero."; continue; }
            $due = Carbon::parse($r['due_date'])->startOfDay();
            if ($due->lt($start->copy()->subYear()) || $due->gt($end)) $errors[] = "$label: due date is outside the agreement period.";
            $paid = (float) ($r['paid_amount'] ?? 0);
            if ($paid < 0 || $paid > (float) $r['amount'] + 0.001) $errors[] = "$label: paid amount cannot exceed the instalment amount.";
            if ($paid > 0 && empty($r['paid_at'])) $errors[] = "$label: a payment date is required when an amount has been paid.";
            if (! empty($r['paid_at']) && Carbon::parse($r['paid_at'])->isFuture()) $errors[] = "$label: payment date cannot be in the future.";
            $sum += Money::toCents($r['amount']);
        }
        $dues = array_map(fn ($r) => $r['due_date'] ?? '', $rows);
        $sorted = $dues; sort($sorted);
        if ($dues !== $sorted) $errors[] = 'Instalments must be listed in due-date order.';
        if ($sum !== Money::toCents($expectedTotal)) {
            $errors[] = 'Instalment amounts total '.Money::format(Money::fromCents($sum)).' but the agreed contract rent is '.Money::format($expectedTotal).'.';
        }
        return $errors;
    }
}
