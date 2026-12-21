<?php

namespace App\Services;

use App\Enums\AgreementStatus;
use App\Enums\MidTermRequestType;
use App\Enums\RequestStatus;
use App\Models\Agreement;
use App\Models\Occupant;
use App\Support\Audit;
use Carbon\Carbon;

/** Applies a fully-signed amendment agreement to the live rental data. Historical agreements are never touched. */
class AmendmentApplier
{
    public function __construct(private InstalmentService $instalments) {}

    public function apply(Agreement $amendment): void
    {
        $rental = $amendment->rental;
        $am = \App\Models\AgreementAmendment::where('amended_agreement_id', $amendment->id)->first();
        if (! $am) return;
        $type = $am->type;
        $eff = Carbon::parse($am->effective_date)->startOfDay();
        $c = $am->changes ?? [];

        match ($type) {
            MidTermRequestType::AddOccupant => Occupant::create(['rental_id' => $rental->id, 'full_name' => $c['full_name'], 'relationship' => $c['relationship'] ?? 'Other',
                'date_of_birth' => $c['date_of_birth'] ?? null, 'nationality' => $c['nationality'] ?? null, 'id_number' => $c['id_number'] ?? null,
                'phone' => $c['phone'] ?? null, 'email' => $c['email'] ?? null, 'moved_in_on' => $eff->toDateString()]),
            MidTermRequestType::RemoveOccupant => Occupant::where('rental_id', $rental->id)->whereKey($c['occupant_id'] ?? 0)->update(['moved_out_on' => $eff->toDateString()]),
            MidTermRequestType::ChangeRent => $this->changeRent($rental, $eff, (string) $c['new_annual_rent']),
            MidTermRequestType::ChangePaymentPlan => $this->instalments->replanRemaining($rental, $eff, ($c['new_instalment_count'] ?? null) === 'monthly' ? 0 : (int) $c['new_instalment_count'], ! empty($c['end_date']) ? Carbon::parse($c['end_date'])->startOfDay() : null),
            MidTermRequestType::EarlyTermination => app(RentalLifecycleService::class)->terminate($rental, $eff, null, 'Early termination agreed via amendment '.$amendment->reference),
            default => null, // change_terms / other: recorded in the signed amendment only
        };

        // The amended agreement version supersedes its parent; the parent stays on file, signed and unchanged.
        if ($amendment->parent && $amendment->parent->status === AgreementStatus::Signed) $amendment->parent->update(['status' => AgreementStatus::Superseded]);
        if ($am->mid_term_request_id) $am->request?->update(['status' => RequestStatus::Completed]);
        Audit::log('amendment.applied', $amendment, null, ['type' => $type->value, 'effective' => $eff->toDateString()]);
    }

    private function changeRent($rental, Carbon $eff, string $newAnnual): void
    {
        $old = (string) $rental->annual_rent;
        $this->instalments->rescaleUnpaid($rental, $eff, $old, $newAnnual);
        $rental->update(['annual_rent' => $newAnnual]);
    }
}
