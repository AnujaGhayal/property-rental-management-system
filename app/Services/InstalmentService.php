<?php

namespace App\Services;

use App\Enums\InstalmentStatus;
use App\Models\Agreement;
use App\Models\Instalment;
use App\Models\Rental;
use Illuminate\Support\Facades\DB;
use App\Support\Audit;
use App\Support\Money;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;

/** Persists and re-plans instalment schedules. Paid instalments are never rewritten. */
class InstalmentService
{
    public function __construct(private InstalmentCalculator $calc) {}

    /** @param array<int, array> $rows rows from InstalmentCalculator::generate() or an explicit schedule */
    public function createSchedule(Rental $rental, array $rows, ?Agreement $agreement = null): void
    {
        foreach ($rows as $i => $r) {
            $amount = Money::toCents($r['amount']);
            $paid = min($amount, Money::toCents($r['paid_amount'] ?? 0));
            Instalment::create([
                'rental_id' => $rental->id, 'agreement_id' => $agreement?->id, 'sequence' => $r['sequence'] ?? $i + 1,
                'period_start' => $r['period_start'] ?? null, 'period_end' => $r['period_end'] ?? null,
                'due_date' => $r['due_date'], 'amount' => Money::fromCents($amount), 'paid_amount' => Money::fromCents($paid),
                'status' => $paid >= $amount ? InstalmentStatus::Paid : ($paid > 0 ? InstalmentStatus::PartiallyPaid : InstalmentStatus::Scheduled),
                'paid_at' => $paid > 0 ? ($r['paid_at'] ?? now()) : null, 'label' => $r['label'] ?? 'Instalment '.($r['sequence'] ?? $i + 1),
            ]);
        }
    }

    /** Scale unpaid instalments due on/after $from by newAnnual/oldAnnual (used for "change rent" amendments). */
    public function rescaleUnpaid(Rental $rental, Carbon $from, string $oldAnnual, string $newAnnual): void
    {
        $old = Money::toCents($oldAnnual);
        $new = Money::toCents($newAnnual);
        $rows = $rental->instalments()->whereIn('status', [InstalmentStatus::Scheduled->value])->whereDate('due_date', '>=', $from)->get();
        foreach ($rows as $i) {
            $before = $i->amount;
            $i->update(['amount' => Money::fromCents((int) round(Money::toCents($i->amount) * $new / $old))]);
            Audit::log('instalment.rescaled', $i, ['amount' => $before], ['amount' => $i->amount]);
        }
    }

    /**
     * Replace the unpaid, not-yet-started instalments on/after $from with $count new ones covering the same
     * remaining balance across the remaining months of the rental ("change payment plan" amendments).
     */
    public function replanRemaining(Rental $rental, Carbon $from, int $count, ?Carbon $until = null): void
    {
        // Atomic on its own: cancel + re-create happen together, and the rental row lock serialises concurrent re-plans.
        DB::transaction(function () use ($rental, $from, $count, $until) {
            Rental::whereKey($rental->id)->lockForUpdate()->firstOrFail();
            $this->replanRemainingLocked($rental, $from, $count, $until);
        });
    }

    private function replanRemainingLocked(Rental $rental, Carbon $from, int $count, ?Carbon $until): void
    {
        $open = $rental->instalments()->where('status', InstalmentStatus::Scheduled->value)->whereDate('due_date', '>=', $from)->get();
        if ($open->isEmpty()) throw ValidationException::withMessages(['instalments' => 'There are no unpaid instalments left to re-plan.']);
        $until = ($until && $until->lte($rental->end_date) ? $until : $rental->end_date)->copy()->startOfDay();   // the tenant's chosen end date, never past the agreement end
        $months = max(1, (int) ceil($from->copy()->startOfDay()->floatDiffInMonths($until->copy()->addDay())));
        if ($count === 0) $count = $months;   // 0 = monthly plan: one payment per remaining month
        if (! InstalmentCalculator::validCount($count, $months)) {
            throw ValidationException::withMessages(['instalments' => "Only {$months} month(s) remain; choose at most ".min(12, $months).' instalments, or the monthly plan.']);
        }
        $balance = $open->sum(fn ($i) => Money::toCents($i->amount));
        $startSeq = (int) $rental->instalments()->max('sequence');
        $open->each(function ($i) { $i->update(['status' => InstalmentStatus::Cancelled]); });

        $base = intdiv($balance, $count);
        $rem = $balance - $base * $count;
        for ($k = 0; $k < $count; $k++) {
            $due = $from->copy()->addMonthsNoOverflow(intdiv($k * $months, $count));
            $nextDue = $k + 1 < $count ? $from->copy()->addMonthsNoOverflow(intdiv(($k + 1) * $months, $count)) : null;
            Instalment::create([
                'rental_id' => $rental->id, 'sequence' => $startSeq + $k + 1, 'due_date' => $due->toDateString(), 'period_start' => $due->toDateString(),
                'period_end' => ($nextDue ? $nextDue->copy()->subDay() : $until)->toDateString(),
                'amount' => Money::fromCents($base + ($k < $rem ? 1 : 0)), 'status' => InstalmentStatus::Scheduled, 'label' => 'Revised instalment '.($k + 1),
            ]);
        }
        $rental->update(['instalment_count' => $rental->instalments()->where('status', '!=', InstalmentStatus::Cancelled->value)->count()]);
    }

    /** Cancel unpaid instalments due after the termination date. */
    public function cancelAfter(Rental $rental, Carbon $date): int
    {
        return $rental->instalments()->where('status', InstalmentStatus::Scheduled->value)->whereDate('due_date', '>', $date)
            ->update(['status' => InstalmentStatus::Cancelled->value]);
    }

    public function totals(Rental $rental): array
    {
        $rows = $rental->instalments()->whereNotIn('status', [InstalmentStatus::Cancelled->value, InstalmentStatus::Waived->value])->get();
        $total = $rows->sum(fn ($i) => Money::toCents($i->amount));
        $paid = $rows->sum(fn ($i) => Money::toCents($i->paid_amount));
        return ['total' => Money::fromCents($total), 'paid' => Money::fromCents($paid), 'outstanding' => Money::fromCents($total - $paid)];
    }
}
