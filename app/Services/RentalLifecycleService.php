<?php

namespace App\Services;

use App\Enums\AgreementStatus;
use App\Enums\RentalStatus;
use App\Enums\UnitStatus;
use App\Enums\RequestStatus;
use App\Models\Agreement;
use App\Models\Rental;
use App\Models\User;
use App\Support\Audit;
use Carbon\Carbon;
use Carbon\CarbonInterface;

/**
 * Date- and condition-driven rental status:
 *  pending_agreement → (agreement signed) → pending_start → (start date reached + deposit received) → active
 *  active → (after end date, inclusive) → expired / renewed ; terminated rentals release the unit after the effective date.
 */
class RentalLifecycleService
{
    public function __construct(private NotificationService $notifier, private AmendmentApplier $amendments) {}

    public function onAgreementSigned(Agreement $agreement): void
    {
        if ($agreement->kind === 'amendment') {
            $this->amendments->apply($agreement);
            return;
        }
        $this->sync($agreement->rental->refresh());
    }

    public function markDepositReceived(Rental $rental, User $by): void
    {
        $rental->update(['deposit_received_at' => now()]);
        Audit::log('rental.deposit_received', $rental, null, null, null, $by);
        $this->sync($rental);
    }

    public function confirmMoveIn(Rental $rental, User $by): void
    {
        $rental->update(['move_in_confirmed_at' => now()]);
        Audit::log('rental.move_in_confirmed', $rental, null, null, null, $by);
    }

    public function agreementIsSigned(Rental $rental): bool
    {
        return $rental->agreements()->where('status', AgreementStatus::Signed->value)->whereNull('deleted_at')
            ->whereIn('kind', ['original', 'renewal'])->exists();
    }

    public function sync(Rental $rental, CarbonInterface|string|null $today = null): Rental
    {
        $today = Carbon::parse($today ?? today())->startOfDay();
        $rental->refresh();
        $status = $rental->status;

        if ($status === RentalStatus::PendingAgreement && $this->agreementIsSigned($rental)) {
            $rental->update(['status' => $status = RentalStatus::PendingStart]);
        }
        if ($status === RentalStatus::PendingStart && $today->gte($rental->start_date) && $rental->deposit_received_at) {
            $rental->update(['status' => $status = RentalStatus::Active, 'activated_at' => now()]);
            $this->setUnit($rental, UnitStatus::Occupied);
            Audit::log('rental.activated', $rental);
            $this->notifier->notify($rental->tenant, 'rental_active', 'Your rental is now active', "Your tenancy of {$rental->unit->full_label} started on {$rental->start_date->format('d M Y')}.");
            if ($rental->previous_rental_id) {
                $prev = Rental::find($rental->previous_rental_id);
                if ($prev && $prev->status === RentalStatus::Active && $prev->end_date->lt($today)) $prev->update(['status' => RentalStatus::Renewed]);
            }
        }
        if ($status === RentalStatus::Active && $today->gt($rental->end_date)) {
            $renewed = $rental->nextRental()->whereIn('status', [RentalStatus::PendingStart->value, RentalStatus::Active->value])->exists();
            $rental->update(['status' => $status = $renewed ? RentalStatus::Renewed : RentalStatus::Expired]);
            Audit::log('rental.expired', $rental);
            if (! $renewed) $this->releaseUnit($rental);
        }
        if ($status === RentalStatus::Terminated && $rental->termination_effective_date && $today->gt($rental->termination_effective_date)) {
            $this->releaseUnit($rental);
        }
        return $rental;
    }

    /** Run for every non-final rental (scheduled daily). */
    public function syncAll(CarbonInterface|string|null $today = null): int
    {
        $n = 0;
        Rental::whereIn('status', [RentalStatus::PendingAgreement->value, RentalStatus::PendingStart->value, RentalStatus::Active->value, RentalStatus::Terminated->value])
            ->each(function ($r) use ($today, &$n) { $this->sync($r, $today); $n++; });
        return $n;
    }

    public function terminate(Rental $rental, CarbonInterface $effective, ?User $by = null, ?string $reason = null): void
    {
        $rental->update(['status' => RentalStatus::Terminated, 'terminated_at' => now(), 'termination_effective_date' => $effective->toDateString()]);
        app(InstalmentService::class)->cancelAfter($rental, Carbon::parse($effective));
        Audit::log('rental.terminated', $rental, null, ['effective' => $effective->toDateString()], $reason, $by);
        $this->sync($rental);
    }

    private function setUnit(Rental $rental, UnitStatus $status): void
    {
        $rental->unit()->update(['status' => $status->value]);
    }

    /** Unit becomes available again unless another rental occupies it today or is about to. */
    private function releaseUnit(Rental $rental): void
    {
        $busy = Rental::where('unit_id', $rental->unit_id)->where('id', '!=', $rental->id)
            ->whereIn('status', [RentalStatus::Active->value, RentalStatus::PendingStart->value, RentalStatus::PendingAgreement->value])->exists();
        if (! $busy && $rental->unit->status === UnitStatus::Occupied) $this->setUnit($rental, UnitStatus::Available);
    }
}
