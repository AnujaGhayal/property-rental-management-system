<?php

namespace App\Services;

use App\Enums\ApplicationStatus;
use App\Enums\ApprovalStatus;
use App\Enums\ApprovalType;
use App\Enums\PropertyStatus;
use App\Enums\RentalStatus;
use App\Enums\RentalType;
use App\Enums\UnitStatus;
use App\Models\ApprovalRequest;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\Unit;
use App\Models\User;
use App\Support\Audit;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** New Rental workflow: apply → landlord decision → agreement → signatures → activation. */
class RentalApplicationService
{
    public function __construct(
        private ApprovalService $approvals, private NotificationService $notifier, private SettingsService $settings,
        private InstalmentCalculator $calc, private InstalmentService $instalments, private AgreementService $agreements,
    ) {}

    public function submit(User $tenant, Unit|int $unit, array $data): RentalApplication
    {
        $unitId = $unit instanceof Unit ? $unit->id : $unit;
        if (! $tenant->isTenant()) throw ValidationException::withMessages(['tenant' => 'Only tenants can apply for a rental.']);

        $start = Carbon::parse($data['desired_start_date'] ?? null)->startOfDay();
        $months = (int) ($data['duration_months'] ?? 12);
        $count = InstalmentCalculator::countFor($data['payment_plan'] ?? null, $months, (int) ($data['instalment_count'] ?? 1));
        $errors = [];
        if ($start->lt(today())) $errors['desired_start_date'] = 'The start date cannot be in the past.';
        if ($months < 1 || $months > $this->settings->int('max_duration_months')) $errors['duration_months'] = 'Duration must be between 1 and '.$this->settings->int('max_duration_months').' months.';
        if ($months >= 1 && ! InstalmentCalculator::validCount($count, $months)) $errors['instalment_count'] = 'Choose 1 to 12 instalments (not more than the months), or the monthly plan.';
        if (($data['occupants_count'] ?? 1) < 1) $errors['occupants_count'] = 'At least one occupant is required.';
        if ($errors) throw ValidationException::withMessages($errors);

        return DB::transaction(function () use ($tenant, $unitId, $data, $start, $months, $count) {
            // Pessimistic lock: two tenants applying at the same moment are serialised here.
            $unit = Unit::with('property')->whereKey($unitId)->lockForUpdate()->firstOrFail();

            if ((int) $unit->property->owner_id === (int) $tenant->id) throw ValidationException::withMessages(['unit' => 'You cannot apply to rent a property you own.']);
            if ($unit->property->status !== PropertyStatus::Verified) throw ValidationException::withMessages(['unit' => 'This property is not available for rent.']);
            if ($unit->status !== UnitStatus::Available) throw ValidationException::withMessages(['unit' => 'This unit is no longer available — it may have just been reserved by another applicant.']);
            if (RentalApplication::where('unit_id', $unit->id)->where('tenant_id', $tenant->id)->whereIn('status', RentalApplication::OPEN)->exists()) {
                throw ValidationException::withMessages(['unit' => 'You already have an open application for this unit.']);
            }
            $end = $start->copy()->addMonthsNoOverflow($months)->subDay();
            if (Rental::overlapping($unit->id, $start, $end)->exists()) throw ValidationException::withMessages(['desired_start_date' => 'The unit is already rented during that period.']);
            if ($unit->available_from && $start->lt($unit->available_from)) throw ValidationException::withMessages(['desired_start_date' => 'The unit is only available from '.$unit->available_from->format('d M Y').'.']);

            $app = RentalApplication::create([
                'unit_id' => $unit->id, 'tenant_id' => $tenant->id, 'landlord_id' => $unit->property->owner_id,
                'desired_start_date' => $start, 'duration_months' => $months, 'instalment_count' => $count,
                'occupants_count' => $data['occupants_count'] ?? 1, 'has_pets' => $data['has_pets'] ?? false,
                'employer' => $data['employer'] ?? null,
                'monthly_income' => $data['monthly_income'] ?? null, 'message' => $data['message'] ?? null,
                'status' => ApplicationStatus::Submitted,
                'reservation_expires_at' => now()->addHours($this->settings->int('reservation_hours')),
            ]);
            $unit->update(['status' => UnitStatus::Reserved]);

            $this->approvals->request(ApprovalType::NewRental, $app, $unit->property->owner, $tenant,
                "{$tenant->name} applied to rent {$unit->full_label} from {$start->format('d M Y')} for {$months} months.");
            $this->notifier->notify($tenant, 'application_submitted', 'Application received', "Your application for {$unit->full_label} was sent to the landlord. The unit is reserved for you until ".$app->reservation_expires_at->format('d M Y H:i').'.');
            return $app;
        });
    }

    public function applyDecision(RentalApplication $app, string $decision, ?string $comment, User $actor): void
    {
        $app->update(['decided_by' => $actor->id, 'decided_at' => now(), 'decision_notes' => $comment]);
        match ($decision) {
            'approved' => $this->accept($app, $actor),
            'rejected' => $this->reject($app, $comment),
            'info_requested' => $this->requestInfo($app, $comment),
        };
    }

    private function accept(RentalApplication $app, User $actor): void
    {
        // Lock the unit so two applications for it cannot both be accepted at the same moment.
        $unit = Unit::whereKey($app->unit_id)->lockForUpdate()->firstOrFail();
        $start = $app->desired_start_date->copy();
        $end = $start->copy()->addMonthsNoOverflow($app->duration_months)->subDay();
        if (Rental::overlapping($unit->id, $start, $end)->exists()) {
            throw ValidationException::withMessages(['decision' => 'The unit is already rented during the requested period, so this application cannot be accepted.']);
        }
        $rental = Rental::create([
            'type' => RentalType::NewRental, 'unit_id' => $unit->id, 'property_id' => $unit->property_id, 'landlord_id' => $app->landlord_id,
            'tenant_id' => $app->tenant_id, 'application_id' => $app->id, 'status' => RentalStatus::PendingAgreement,
            'original_start_date' => $start, 'start_date' => $start, 'end_date' => $end, 'duration_months' => $app->duration_months,
            'annual_rent' => $unit->annual_rent, 'security_deposit' => $unit->security_deposit, 'instalment_count' => $app->instalment_count,
            'registered_by' => $actor->id,
        ]);
        $this->instalments->createSchedule($rental, $this->calc->generate($start, $app->duration_months, $unit->annual_rent, $app->instalment_count));
        $agreement = $this->agreements->generate($rental, 'original', null, [], null, $actor);
        $app->update(['status' => ApplicationStatus::Accepted, 'rental_id' => $rental->id,
            'reservation_expires_at' => now()->addHours($this->settings->int('reservation_hours') * 3)]);
        $this->notifier->notify($app->tenant, 'application_accepted', 'Application accepted', "The landlord accepted your application for {$unit->full_label}. Please review and sign the agreement.");
        $this->agreements->requestSignatures($agreement, $actor);
    }

    private function reject(RentalApplication $app, ?string $comment): void
    {
        $app->update(['status' => ApplicationStatus::Rejected, 'reservation_expires_at' => null]);
        $this->releaseUnit($app);
        $this->notifier->notify($app->tenant, 'application_rejected', 'Application declined', 'The landlord declined your application. '.$comment);
    }

    private function requestInfo(RentalApplication $app, ?string $comment): void
    {
        $app->update(['status' => ApplicationStatus::InfoRequested, 'info_request' => $comment,
            'reservation_expires_at' => now()->addHours($this->settings->int('reservation_hours'))]);
        $this->notifier->notify($app->tenant, 'application_info_requested', 'More information needed', 'The landlord asked: '.$comment, url('/portal'));
    }

    /** Tenant answers an information request; the landlord is asked again. */
    public function respond(RentalApplication $app, User $tenant, string $response): RentalApplication
    {
        if ($app->tenant_id !== $tenant->id) throw new \Illuminate\Auth\Access\AuthorizationException;
        if ($app->status !== ApplicationStatus::InfoRequested) throw ValidationException::withMessages(['response' => 'No information is being requested.']);
        if (mb_strlen(trim($response)) < 5) throw ValidationException::withMessages(['response' => 'Please provide a response.']);
        DB::transaction(function () use ($app, $response) {
            $app->update(['status' => ApplicationStatus::Submitted, 'info_response' => $response]);
            $this->approvals->request(ApprovalType::NewRental, $app, $app->landlord, $app->tenant, "{$app->tenant->name} responded to your question: {$response}");
        });
        return $app->refresh();
    }

    public function withdraw(RentalApplication $app, User $tenant): void
    {
        if ($app->tenant_id !== $tenant->id) throw new \Illuminate\Auth\Access\AuthorizationException;
        if (! $app->isOpen()) throw ValidationException::withMessages(['application' => 'This application can no longer be withdrawn.']);
        $this->closeOpen($app, ApplicationStatus::Withdrawn);
        Audit::log('application.withdrawn', $app, null, null, null, $tenant);
    }

    /** Release reservations whose deadline has passed. */
    public function expireReservations(): int
    {
        $n = 0;
        RentalApplication::with(['rental', 'tenant', 'unit'])->whereIn('status', RentalApplication::OPEN)->where('reservation_expires_at', '<', now())->get()->each(function ($app) use (&$n) {
            // an accepted application whose agreement is fully signed is no longer a reservation
            if ($app->status === ApplicationStatus::Accepted && $app->rental && app(RentalLifecycleService::class)->agreementIsSigned($app->rental)) return;
            $this->closeOpen($app, ApplicationStatus::Expired);
            $this->notifier->notify($app->tenant, 'reservation_expired', 'Reservation expired', "Your application for {$app->unit->full_label} expired and the unit was released.");
            $n++;
        });
        return $n;
    }

    private function closeOpen(RentalApplication $app, ApplicationStatus $status): void
    {
        DB::transaction(function () use ($app, $status) {
            $app->update(['status' => $status, 'reservation_expires_at' => null]);
            $app->approvals()->where('status', ApprovalStatus::Pending->value)->update(['status' => ApprovalStatus::Cancelled->value]);
            if ($app->rental && in_array($app->rental->status, [RentalStatus::PendingAgreement], true)) {
                $app->rental->update(['status' => RentalStatus::Cancelled]);
                $app->rental->agreements()->whereNull('locked_at')->update(['status' => 'void']);
                $app->rental->agreements->each(fn ($a) => $a->approvals()->where('status', ApprovalStatus::Pending->value)->update(['status' => ApprovalStatus::Cancelled->value]));
            }
            $this->releaseUnit($app);
        });
    }

    private function releaseUnit(RentalApplication $app): void
    {
        $stillHeld = RentalApplication::where('unit_id', $app->unit_id)->where('id', '!=', $app->id)->whereIn('status', RentalApplication::OPEN)->exists();
        if (! $stillHeld) Unit::whereKey($app->unit_id)->where('status', UnitStatus::Reserved->value)->update(['status' => UnitStatus::Available->value]);
    }
}
