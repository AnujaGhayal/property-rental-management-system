<?php

namespace App\Services;

use App\Enums\ApprovalStatus;
use App\Enums\ApprovalType;
use App\Enums\RentalStatus;
use App\Enums\RentalType;
use App\Enums\RequestStatus;
use App\Models\Rental;
use App\Models\RenewalRequest;
use App\Models\User;
use App\Support\Audit;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Renewal: an existing tenant extends the same unit. Creates a NEW linked rental + agreement; history is never overwritten. */
class RenewalService
{
    public function __construct(
        private ApprovalService $approvals, private NotificationService $notifier, private SettingsService $settings,
        private InstalmentCalculator $calc, private InstalmentService $instalments, private AgreementService $agreements,
    ) {}

    /** Proposed end date is calculated from start date + duration (not typed by the user). */
    public static function endFor(Carbon|string $start, int $months): Carbon
    {
        return Carbon::parse($start)->startOfDay()->addMonthsNoOverflow($months)->subDay();
    }

    public function submit(User $tenant, Rental $rental, array $data): RenewalRequest
    {
        if ($rental->tenant_id !== $tenant->id) throw new AuthorizationException('This is not your rental.');
        $rental->refresh();
        if ($rental->status !== RentalStatus::Active || today()->gt($rental->end_date)) {
            throw ValidationException::withMessages(['rental' => 'Only an active rental that has not yet expired can be renewed.']);
        }
        $window = $this->settings->int('renewal_window_days');
        if ($rental->daysUntilExpiry() > $window) throw ValidationException::withMessages(['rental' => "Renewal requests open {$window} days before expiry."]);
        if ($rental->renewalRequests()->whereIn('status', [RequestStatus::Submitted->value, RequestStatus::InfoRequested->value, RequestStatus::Counteroffered->value, RequestStatus::Accepted->value])->exists()
            || $rental->nextRental()->whereNotIn('status', [RentalStatus::Cancelled->value])->exists()) {
            throw ValidationException::withMessages(['rental' => 'This rental already has a renewal in progress.']);
        }

        $start = Carbon::parse($data['proposed_start_date'])->startOfDay();
        $months = (int) $data['duration_months'];
        $count = InstalmentCalculator::countFor($data['payment_plan'] ?? null, $months, (int) ($data['proposed_instalment_count'] ?? 1));
        $errors = [];
        if ($start->lte($rental->end_date)) $errors['proposed_start_date'] = 'The renewal must start after the current agreement ends ('.$rental->end_date->format('d M Y').').';
        if ($months < 1 || $months > $this->settings->int('max_duration_months')) $errors['duration_months'] = 'Invalid duration.';
        if ($months >= 1 && ! InstalmentCalculator::validCount($count, $months)) $errors['proposed_instalment_count'] = 'Choose 1 to 12 instalments (not more than the months), or the monthly plan.';
        if ((float) ($data['proposed_annual_rent'] ?? 0) <= 0) $errors['proposed_annual_rent'] = 'Rent must be greater than zero.';
        if ((float) ($data['proposed_security_deposit'] ?? -1) < 0) $errors['proposed_security_deposit'] = 'The deposit cannot be negative.';
        if ($errors) throw ValidationException::withMessages($errors);

        return DB::transaction(function () use ($tenant, $rental, $data, $start, $months, $count) {
            $req = RenewalRequest::create([
                'rental_id' => $rental->id, 'tenant_id' => $tenant->id, 'landlord_id' => $rental->landlord_id,
                'proposed_start_date' => $start, 'proposed_end_date' => self::endFor($start, $months), 'proposed_annual_rent' => $data['proposed_annual_rent'],
                'proposed_security_deposit' => $data['proposed_security_deposit'], 'proposed_instalment_count' => $count, 'message' => $data['message'] ?? null,
                'status' => RequestStatus::Submitted,
            ]);
            $this->approvals->request(ApprovalType::Renewal, $req, $rental->landlord, $tenant,
                "{$tenant->name} requests to renew {$rental->unit->full_label} from {$start->format('d M Y')} for {$months} months at ".\App\Support\Money::format($req->proposed_annual_rent).' per year.');
            $this->notifier->notify($tenant, 'renewal_submitted', 'Renewal request sent', 'Your renewal request was sent to the landlord.');
            return $req;
        });
    }

    public function applyDecision(RenewalRequest $req, string $decision, ?string $comment, User $actor): void
    {
        $req->update(['decided_by' => $actor->id, 'decided_at' => now(), 'decision_notes' => $comment]);
        match ($decision) {
            'approved' => $this->accept($req, $actor, false),
            'rejected' => $this->reject($req, $comment),
            'info_requested' => $this->infoRequested($req, $comment),
        };
    }

    private function reject(RenewalRequest $req, ?string $comment): void
    {
        $req->update(['status' => RequestStatus::Rejected]);
        $this->notifier->notify($req->tenant, 'renewal_rejected', 'Renewal declined', 'The landlord declined your renewal request. '.$comment);
    }

    private function infoRequested(RenewalRequest $req, ?string $comment): void
    {
        $req->update(['status' => RequestStatus::InfoRequested, 'info_request' => $comment]);
        $this->notifier->notify($req->tenant, 'renewal_info_requested', 'More information needed for renewal', 'The landlord asked: '.$comment);
    }

    /** Tenant answers an information request; the landlord is asked again. */
    public function respond(RenewalRequest $req, User $tenant, string $response): void
    {
        if ($req->tenant_id !== $tenant->id) throw new AuthorizationException;
        if ($req->status !== RequestStatus::InfoRequested) throw ValidationException::withMessages(['response' => 'No information is being requested.']);
        $req->update(['status' => RequestStatus::Submitted, 'message' => trim($req->message."\n\nTenant reply: ".$response)]);
        $this->approvals->request(ApprovalType::Renewal, $req, $req->landlord, $tenant, "{$tenant->name} replied: {$response}");
    }

    /** Landlord counter-offers different terms (resolves the open approval as "counteroffered"). */
    public function counterOffer(RenewalRequest $req, User $landlord, array $terms, ?string $note = null): RenewalRequest
    {
        if ($req->landlord_id !== $landlord->id && ! $landlord->isStaff()) throw new AuthorizationException;
        if (! in_array($req->status, [RequestStatus::Submitted, RequestStatus::InfoRequested], true)) throw ValidationException::withMessages(['renewal' => 'This request can no longer be countered.']);
        $months = (int) ($terms['duration_months'] ?? 0);
        $start = Carbon::parse($terms['start_date'] ?? $req->proposed_start_date)->startOfDay();
        $count = InstalmentCalculator::countFor($terms['payment_plan'] ?? null, $months, (int) ($terms['instalment_count'] ?? $req->proposed_instalment_count));
        if ($months < 1 || (float) ($terms['annual_rent'] ?? 0) <= 0 || ! InstalmentCalculator::validCount($count, $months)) throw ValidationException::withMessages(['counter' => 'Counter-offer terms are invalid.']);
        if ($start->lte($req->rental->end_date)) throw ValidationException::withMessages(['start_date' => 'Counter start date must follow the current agreement.']);

        return DB::transaction(function () use ($req, $landlord, $terms, $note, $months, $start, $count) {
            $req->update(['status' => RequestStatus::Counteroffered, 'counter_start_date' => $start, 'counter_end_date' => self::endFor($start, $months),
                'counter_annual_rent' => $terms['annual_rent'], 'counter_security_deposit' => $terms['security_deposit'] ?? $req->proposed_security_deposit,
                'counter_instalment_count' => $count, 'decision_notes' => $note, 'decided_by' => $landlord->id, 'decided_at' => now()]);
            $req->approvals()->where('status', ApprovalStatus::Pending->value)->update(['status' => ApprovalStatus::Counteroffered->value, 'decision' => 'counteroffered',
                'decided_by' => $landlord->id, 'decided_at' => now(), 'comment' => $note]);
            Audit::log('renewal.counteroffered', $req, null, $req->only(['counter_annual_rent', 'counter_start_date']), null, $landlord);
            $this->notifier->notify($req->tenant, 'renewal_counteroffer', 'Counter-offer on your renewal', 'The landlord proposed: '.\App\Support\Money::format($req->counter_annual_rent).' per year from '.$start->format('d M Y').". {$note}");
            return $req;
        });
    }

    /** Tenant responds to a counter-offer. */
    public function respondToCounter(RenewalRequest $req, User $tenant, bool $accept): void
    {
        if ($req->tenant_id !== $tenant->id) throw new AuthorizationException;
        if ($req->status !== RequestStatus::Counteroffered) throw ValidationException::withMessages(['renewal' => 'There is no counter-offer to answer.']);
        if ($accept) {
            $this->accept($req, $tenant, true);
        } else {
            $req->update(['status' => RequestStatus::Rejected, 'decision_notes' => trim($req->decision_notes."\nTenant declined the counter-offer.")]);
            $this->notifier->notify($req->landlord, 'renewal_counter_declined', 'Counter-offer declined', "{$tenant->name} declined your counter-offer.");
        }
    }

    private function accept(RenewalRequest $req, User $actor, bool $useCounter): void
    {
        $prev = $req->rental()->lockForUpdate()->first();
        $start = Carbon::parse($useCounter ? $req->counter_start_date : $req->proposed_start_date)->startOfDay();
        $end = Carbon::parse($useCounter ? $req->counter_end_date : $req->proposed_end_date)->startOfDay();
        $rent = $useCounter ? $req->counter_annual_rent : $req->proposed_annual_rent;
        $deposit = $useCounter ? $req->counter_security_deposit : $req->proposed_security_deposit;
        $count = $useCounter ? $req->counter_instalment_count : $req->proposed_instalment_count;
        $months = (int) round($start->diffInDays($end->copy()->addDay()) / 30.4375);

        // re-validate at acceptance time
        if (in_array($prev->status, [RentalStatus::Terminated, RentalStatus::Cancelled], true) || \App\Models\Rental::overlapping($prev->unit_id, $start, $end, $prev->id)->exists()) {
            throw ValidationException::withMessages(['renewal' => 'The renewal period conflicts with another rental or the rental is no longer active.']);
        }
        $rental = Rental::create([
            'type' => RentalType::Renewal, 'unit_id' => $prev->unit_id, 'property_id' => $prev->property_id, 'landlord_id' => $prev->landlord_id, 'tenant_id' => $prev->tenant_id,
            'previous_rental_id' => $prev->id, 'status' => RentalStatus::PendingAgreement, 'original_start_date' => $prev->original_start_date,
            'start_date' => $start, 'end_date' => $end, 'duration_months' => $months, 'annual_rent' => $rent, 'security_deposit' => $deposit, 'instalment_count' => $count,
            // an unchanged / reduced deposit is carried over from the previous rental; an increase must be topped up first
            'deposit_received_at' => (float) $deposit <= (float) $prev->security_deposit ? $prev->deposit_received_at : null, 'registered_by' => $actor->id,
        ]);
        $this->instalments->createSchedule($rental, $this->calc->generate($start, $months, $rent, $count));
        $prevAgreement = $prev->agreements()->whereIn('kind', ['original', 'renewal'])->whereIn('status', ['signed', 'superseded'])->latest('id')->first();
        $agreement = $this->agreements->generate($rental, 'renewal', $prevAgreement, [], null, $actor);
        $req->update(['status' => RequestStatus::Accepted, 'new_rental_id' => $rental->id]);
        $this->notifier->notify($req->tenant, 'renewal_accepted', 'Renewal accepted', 'Your renewal was accepted. Please review and sign the new agreement.');
        $this->notifier->notify($req->landlord, 'renewal_accepted', 'Renewal agreed', 'The renewal agreement is ready for signature.');
        $this->agreements->requestSignatures($agreement, $actor);
    }
}
