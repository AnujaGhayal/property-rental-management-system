<?php

namespace App\Services;

use App\Enums\ApprovalType;
use App\Enums\MidTermRequestType as T;
use App\Enums\RentalStatus;
use App\Enums\RequestStatus;
use App\Models\AgreementAmendment;
use App\Models\MidTermRequest;
use App\Models\Rental;
use App\Models\User;
use App\Support\Audit;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Mid-term Requests: tenant-initiated changes to an ACTIVE rental (separate from the "Midterm" registration workflow). */
class MidTermRequestService
{
    public function __construct(private ApprovalService $approvals, private NotificationService $notifier, private AgreementService $agreements) {}

    /** Shared validation: rental must be active and not expired; effective date inside [today, end date]. */
    public function assertEligible(Rental $rental, Carbon $effective): void
    {
        $rental->refresh();
        if ($rental->status !== RentalStatus::Active) throw ValidationException::withMessages(['rental' => 'Requests can only be made against an active rental.']);
        if (today()->gt($rental->end_date)) throw ValidationException::withMessages(['rental' => 'This rental has expired. Submit a renewal or a new application instead.']);
        if ($effective->lt(today())) throw ValidationException::withMessages(['effective_date' => 'The effective date cannot be in the past.']);
        if ($effective->gt($rental->end_date)) throw ValidationException::withMessages(['effective_date' => 'The effective date must be on or before the agreement end date ('.$rental->end_date->format('d M Y').').']);
    }

    public function validatePayload(Rental $rental, T $type, array $p): array
    {
        $e = [];
        switch ($type) {
            case T::AddOccupant:
                if (empty($p['full_name'])) $e['payload.full_name'] = 'Occupant name is required.';
                if (empty($p['relationship'])) $e['payload.relationship'] = 'Relationship is required.';
                break;
            case T::RemoveOccupant:
                if (! $rental->occupants()->whereNull('moved_out_on')->whereKey($p['occupant_id'] ?? 0)->exists()) $e['payload.occupant_id'] = 'Select a current occupant.';
                break;
            case T::ChangeRent:
                if ((float) ($p['new_annual_rent'] ?? 0) <= 0) $e['payload.new_annual_rent'] = 'Enter the proposed annual rent.';
                elseif (round((float) $p['new_annual_rent'], 2) === round((float) $rental->annual_rent, 2)) $e['payload.new_annual_rent'] = 'The proposed rent equals the current rent.';
                break;
            case T::ChangePaymentPlan:
                $n = ($p['new_instalment_count'] ?? null) === 'monthly' ? 1 : (int) ($p['new_instalment_count'] ?? 0);   // 'monthly' is resolved against the remaining months when applied
                if ($n < 1 || $n > InstalmentCalculator::MAX) $e['payload.new_instalment_count'] = 'Choose 1 to 12 instalments, or the monthly plan.';
                try { $end = ! empty($p['end_date']) ? Carbon::parse($p['end_date'])->startOfDay() : null; } catch (\Throwable) { $end = null; }
                if (! $end) $e['payload.end_date'] = 'Choose the end date.';
                elseif ($end->gt($rental->end_date)) $e['payload.end_date'] = 'The end date must be on or before the agreement end date ('.$rental->end_date->format('d M Y').').';
                break;
            case T::EarlyTermination:
                if (empty($p['reason'])) $e['payload.reason'] = 'Give a reason for the early termination.';
                break;
            default:
                if (empty($p['terms_text'])) $e['payload.terms_text'] = 'Describe the requested change.';
        }
        return $e;
    }

    /** Friendly early checks for a payment-plan request (the same rules are enforced again when the amendment is applied). */
    private function assertPlanFits(Rental $rental, Carbon $effective, array $p): void
    {
        $open = $rental->instalments()->where('status', 'scheduled')->whereDate('due_date', '>=', $effective)->count();
        if ($open === 0) throw ValidationException::withMessages(['rental' => 'There are no unpaid instalments left to change the payment plan for.']);
        $until = ! empty($p['end_date']) ? Carbon::parse($p['end_date'])->startOfDay() : $rental->end_date->copy();
        $months = max(1, (int) ceil($effective->copy()->floatDiffInMonths($until->copy()->addDay())));
        $n = ($p['new_instalment_count'] ?? null) === 'monthly' ? $months : (int) ($p['new_instalment_count'] ?? 0);
        if (! InstalmentCalculator::validCount($n, $months)) {
            throw ValidationException::withMessages(['payload.new_instalment_count' => "Only {$months} month(s) remain; choose at most ".min(12, $months).' instalments, or Monthly.']);
        }
    }

    public function submit(User $tenant, Rental $rental, array $data): MidTermRequest
    {
        if ($rental->tenant_id !== $tenant->id) throw new AuthorizationException('This is not your rental.');
        $type = T::from($data['type']);
        $effective = Carbon::parse($data['effective_date'])->startOfDay();
        $this->assertEligible($rental, $effective);
        if ($err = $this->validatePayload($rental, $type, $data['payload'] ?? [])) throw ValidationException::withMessages($err);
        if ($type !== T::ChangePaymentPlan && mb_strlen(trim($data['details'] ?? '')) < 10) throw ValidationException::withMessages(['details' => 'Please describe the request (at least 10 characters).']);
        if ($type === T::ChangePaymentPlan) $this->assertPlanFits($rental, $effective, $data['payload'] ?? []);
        if ($rental->midTermRequests()->where('type', $type->value)->whereIn('status', [RequestStatus::Submitted->value, RequestStatus::InfoRequested->value, RequestStatus::Accepted->value])->exists()) {
            throw ValidationException::withMessages(['type' => 'A similar request is already in progress for this rental.']);
        }

        return DB::transaction(function () use ($tenant, $rental, $type, $effective, $data) {
            $req = MidTermRequest::create([
                'rental_id' => $rental->id, 'tenant_id' => $tenant->id, 'landlord_id' => $rental->landlord_id, 'type' => $type, 'effective_date' => $effective,
                'title' => $data['title'] ?? $type->getLabel(), 'details' => trim((string) ($data['details'] ?? '')) !== '' ? $data['details'] : 'Payment plan change requested.', 'payload' => $data['payload'] ?? [], 'status' => RequestStatus::Submitted,
            ]);
            $this->approvals->request(ApprovalType::MidTermRequest, $req, $rental->landlord, $tenant,
                "{$tenant->name} requests: {$type->getLabel()} (effective {$effective->format('d M Y')}) for {$rental->unit->full_label}.");
            $this->notifier->notify($tenant, 'midterm_request_submitted', 'Request submitted', "Your {$type->getLabel()} request was sent to the landlord.");
            return $req;
        });
    }

    public function applyDecision(MidTermRequest $req, string $decision, ?string $comment, User $actor): void
    {
        $req->update(['decided_by' => $actor->id, 'decided_at' => now(), 'decision_notes' => $comment]);
        if ($decision === 'approved') {
            // re-validate at approval time: rental must still be active and the effective date must not have passed
            try { $this->assertEligible($req->rental, $req->effective_date); }
            catch (ValidationException $e) { throw ValidationException::withMessages(['approval' => 'Cannot approve: '.collect($e->errors())->flatten()->first()]); }
            $this->accept($req, $actor);
        } elseif ($decision === 'rejected') {
            $req->update(['status' => RequestStatus::Rejected]);
            $this->notifier->notify($req->tenant, 'midterm_request_rejected', 'Request declined', 'The landlord declined your request. '.$comment);
        } else {
            $req->update(['status' => RequestStatus::InfoRequested, 'info_request' => $comment]);
            $this->notifier->notify($req->tenant, 'midterm_request_info', 'More information needed', 'The landlord asked: '.$comment);
        }
    }

    public function respond(MidTermRequest $req, User $tenant, string $response): void
    {
        if ($req->tenant_id !== $tenant->id) throw new AuthorizationException;
        if ($req->status !== RequestStatus::InfoRequested) throw ValidationException::withMessages(['response' => 'No information is being requested.']);
        $req->update(['status' => RequestStatus::Submitted, 'details' => trim($req->details."\n\nTenant reply: ".$response)]);
        $this->approvals->request(ApprovalType::MidTermRequest, $req, $req->landlord, $tenant, "{$tenant->name} replied: {$response}");
    }

    private function accept(MidTermRequest $req, User $actor): void
    {
        $rental = $req->rental;
        $current = $rental->currentAgreement();
        $summary = "{$req->type->getLabel()} effective {$req->effective_date->format('d M Y')}: ".$this->describe($req);
        $amendment = $this->agreements->generate($rental, 'amendment', $current, ['amendment' => ['type' => $req->type->value, 'effective_date' => $req->effective_date->toDateString(), 'payload' => $req->payload]], $summary, $actor);
        AgreementAmendment::create(['agreement_id' => $current?->id ?? $amendment->id, 'amended_agreement_id' => $amendment->id, 'mid_term_request_id' => $req->id,
            'type' => $req->type, 'effective_date' => $req->effective_date, 'summary' => $summary, 'changes' => $req->payload, 'created_by' => $actor->id]);
        $req->update(['status' => RequestStatus::Accepted, 'amendment_agreement_id' => $amendment->id]);
        $this->notifier->notify($req->tenant, 'midterm_request_accepted', 'Request accepted', 'Your request was accepted. Please sign the amendment to apply it.');
        $this->agreements->requestSignatures($amendment, $actor);
    }

    private function describe(MidTermRequest $r): string
    {
        $p = $r->payload ?? [];
        return match ($r->type) {
            T::AddOccupant => 'add occupant '.($p['full_name'] ?? ''),
            T::RemoveOccupant => 'remove occupant #'.($p['occupant_id'] ?? ''),
            T::ChangeRent => 'annual rent changes to '.\App\Support\Money::format($p['new_annual_rent'] ?? 0),
            T::ChangePaymentPlan => 'remaining balance re-planned into '.(($p['new_instalment_count'] ?? '?') === 'monthly' ? 'monthly payments' : ($p['new_instalment_count'] ?? '?').' instalment(s)').(! empty($p['end_date']) ? ', fully paid by '.Carbon::parse($p['end_date'])->format('d M Y') : ''),
            T::EarlyTermination => 'tenancy ends early. '.($p['reason'] ?? ''),
            default => (string) ($p['terms_text'] ?? $r->details),
        };
    }
}
