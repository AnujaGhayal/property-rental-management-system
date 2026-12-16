<?php

namespace App\Services;

use App\Support\Money;
use Carbon\Carbon;
use Carbon\CarbonInterface;

/**
 * Computes everything about an existing (Midterm) agreement that the system can derive from the actual
 * agreement dates and the actual instalment schedule — nothing is entered twice, nothing is divided blindly.
 */
class MidtermCalculator
{
    /**
     * @param array<int, array{due_date:string, amount:string|float, paid_amount?:string|float, paid_at?:?string, period_start?:?string, period_end?:?string}> $schedule
     */
    public function summarise(CarbonInterface|string $start, CarbonInterface|string $end, array $schedule, CarbonInterface|string|null $today = null): array
    {
        $start = Carbon::parse($start)->startOfDay();
        $end = Carbon::parse($end)->startOfDay();
        $today = Carbon::parse($today ?? today())->startOfDay();

        $totalDays = (int) $start->diffInDays($end) + 1;               // inclusive of both boundary days
        $elapsedDays = $today->lt($start) ? 0 : min($totalDays, (int) $start->diffInDays($today) + 1);
        $remainingDays = $totalDays - $elapsedDays;

        $sched = collect($schedule)->map(function ($r, $i) {
            $amount = Money::toCents($r['amount']);
            $paid = min($amount, Money::toCents($r['paid_amount'] ?? 0));
            return $r + ['_i' => $i, '_amount' => $amount, '_paid' => $paid, '_due' => Carbon::parse($r['due_date'])->startOfDay()];
        })->sortBy('_due')->values();

        $contractTotal = $sched->sum('_amount');
        $paidTotal = $sched->sum('_paid');
        $unpaid = $sched->filter(fn ($r) => $r['_paid'] < $r['_amount']);
        $overdue = $unpaid->filter(fn ($r) => $r['_due']->lt($today));
        $upcoming = $unpaid->filter(fn ($r) => $r['_due']->gte($today));
        $next = $unpaid->first();                                     // earliest unpaid instalment (overdue or upcoming)
        $paidDates = $sched->filter(fn ($r) => $r['_paid'] > 0 && ! empty($r['paid_at']))->map(fn ($r) => Carbon::parse($r['paid_at'])->startOfDay());

        // "paid through": end of the covered period of the last instalment in an unbroken run of fully paid instalments
        $paidThrough = null;
        foreach ($sched as $r) {
            if ($r['_paid'] < $r['_amount']) break;
            $paidThrough = ! empty($r['period_end']) ? Carbon::parse($r['period_end']) : $this->periodEnd($sched, $r, $end);
        }

        return [
            'total_days' => $totalDays,
            'total_duration' => $this->breakdown($start, $end->copy()->addDay()),
            'elapsed_days' => $elapsedDays,
            'elapsed' => $elapsedDays ? $this->breakdown($start, $start->copy()->addDays($elapsedDays)) : $this->breakdown($start, $start),
            'remaining_days' => $remainingDays,
            'remaining' => $remainingDays ? $this->breakdown($start->copy()->addDays($elapsedDays), $end->copy()->addDay()) : $this->breakdown($start, $start),
            'contract_total' => Money::fromCents($contractTotal),
            'amount_paid' => Money::fromCents($paidTotal),
            'outstanding_balance' => Money::fromCents($contractTotal - $paidTotal),
            'remaining_contractual_balance' => Money::fromCents($contractTotal - $paidTotal),
            'overdue_amount' => Money::fromCents($overdue->sum(fn ($r) => $r['_amount'] - $r['_paid'])),
            'last_payment_date' => $paidDates->max()?->toDateString(),
            'rent_paid_through' => $paidThrough?->toDateString(),
            'next_due_date' => $next ? $next['_due']->toDateString() : null,
            'next_instalment_amount' => $next ? Money::fromCents($next['_amount'] - $next['_paid']) : null,
            'upcoming' => $upcoming->map(fn ($r) => ['due_date' => $r['_due']->toDateString(), 'amount' => Money::fromCents($r['_amount'] - $r['_paid'])])->values()->all(),
            'overdue' => $overdue->map(fn ($r) => ['due_date' => $r['_due']->toDateString(), 'amount' => Money::fromCents($r['_amount'] - $r['_paid'])])->values()->all(),
            'instalments_paid' => $sched->filter(fn ($r) => $r['_paid'] >= $r['_amount'])->count(),
            'instalments_total' => $sched->count(),
        ];
    }

    private function periodEnd($sched, $row, Carbon $end): Carbon
    {
        $next = $sched->first(fn ($r) => $r['_i'] > $row['_i']);
        return $next ? $next['_due']->copy()->subDay() : $end;
    }

    /** @return array{years:int, months:int, days:int, total_days:int, text:string} */
    public function breakdown(Carbon $from, Carbon $to): array
    {
        $d = $from->diff($to);
        $parts = [];
        if ($d->y) $parts[] = $d->y.' '.str('year')->plural($d->y);
        if ($d->m) $parts[] = $d->m.' '.str('month')->plural($d->m);
        if ($d->d || ! $parts) $parts[] = $d->d.' '.str('day')->plural($d->d);
        return ['years' => $d->y, 'months' => $d->m, 'days' => $d->d, 'total_days' => (int) $d->days, 'text' => implode(', ', $parts)];
    }
}
