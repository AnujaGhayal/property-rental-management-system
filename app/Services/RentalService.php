<?php

namespace App\Services;

use App\Enums\InstalmentStatus;
use App\Enums\RentalStatus;
use App\Enums\RentalType;
use App\Enums\PaymentStatus;
use App\Enums\UnitStatus;
use App\Models\Agreement;
use App\Models\Payment;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\Unit;
use App\Models\User;
use App\Support\Audit;
use App\Support\Money;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RentalService
{
    public function __construct(
        private InstalmentCalculator $calc, private InstalmentService $instalments, private MidtermCalculator $midterm,
        private RentalLifecycleService $lifecycle, private AttachmentService $attachments, private NotificationService $notifier,
    ) {}

    /**
     * Midterm: register a rental that began before it was entered here.
     * $data keys: unit_id, tenant_id, original_start_date, end_date, annual_rent, security_deposit, schedule[] (explicit rows with
     * due_date, amount, paid_amount, paid_at) | instalment_count, agreement_documents[], notes.
     * Landlord, property and building come from the unit; duration, balances and dates are calculated.
     */
    public function registerMidterm(User $registeredBy, array $data): Rental
    {
        $unit = Unit::with(['property.owner', 'building'])->find($data['unit_id'] ?? 0);
        $tenant = User::find($data['tenant_id'] ?? 0);
        $errors = [];
        if (! $unit) $errors['unit_id'] = 'Select a valid unit.';
        if (! $tenant || ! $tenant->holdsRole(\App\Enums\Role::Tenant)) $errors['tenant_id'] = 'Select an existing tenant account.';
        if ($unit && ! $unit->property->owner?->holdsRole(\App\Enums\Role::Landlord)) $errors['unit_id'] = 'The unit has no valid landlord.';
        if ($errors) throw ValidationException::withMessages($errors);

        $start = Carbon::parse($data['original_start_date'])->startOfDay();
        $end = Carbon::parse($data['end_date'])->startOfDay();
        $rent = (string) ($data['annual_rent'] ?? 0);
        $deposit = (string) ($data['security_deposit'] ?? 0);
        if ($end->lte($start)) $errors['end_date'] = 'The end date must be after the start date.';
        if ((float) $rent <= 0) $errors['annual_rent'] = 'Rent must be greater than zero.';
        if ((float) $deposit < 0) $errors['security_deposit'] = 'The deposit cannot be negative.';
        if ($errors) throw ValidationException::withMessages($errors);

        $months = (int) round($start->diffInDays($end->copy()->addDay()) / 30.4375);
        if ($months < 1 || $months > 36 || ! $start->copy()->addMonthsNoOverflow($months)->subDay()->equalTo($end)) {
            throw ValidationException::withMessages(['end_date' => 'The agreement must cover whole months (e.g. 15 Jan 2026 – 14 Jan 2027), up to 36 months.']);
        }

        $schedule = $data['schedule'] ?? null;
        if (! $schedule) {
            $n = InstalmentCalculator::countFor($data['payment_plan'] ?? null, $months, (int) ($data['instalment_count'] ?? 1));
            if (! InstalmentCalculator::validCount($n, $months)) throw ValidationException::withMessages(['instalment_count' => 'Choose 1 to 12 instalments (not more than the months), or the monthly plan.']);
            $schedule = $this->calc->generate($start, $months, $rent, $n);
        }
        $schedule = array_values($schedule);
        $total = $this->calc->contractTotal($rent, $months);
        if ($e = $this->calc->validateSchedule($schedule, $total, $start, $end)) throw ValidationException::withMessages(['schedule' => $e]);

        return DB::transaction(function () use ($registeredBy, $unit, $tenant, $data, $start, $end, $months, $rent, $deposit, $schedule) {
            Unit::whereKey($unit->id)->lockForUpdate()->first();

            if (Rental::overlapping($unit->id, $start, $end)->exists()) {
                $dup = Rental::where('unit_id', $unit->id)->where('tenant_id', $tenant->id)->whereDate('start_date', $start)->exists();
                throw ValidationException::withMessages(['unit_id' => $dup ? 'This rental is already registered (same unit, tenant and start date).' : 'The unit already has a rental overlapping those dates.']);
            }
            $covers = today()->betweenIncluded($start, $end);
            if ($covers && RentalApplication::where('unit_id', $unit->id)->whereIn('status', RentalApplication::OPEN)->exists()) {
                throw ValidationException::withMessages(['unit_id' => 'The unit is currently reserved by an open rental application.']);
            }

            $rental = Rental::create([
                'type' => RentalType::Midterm, 'unit_id' => $unit->id, 'property_id' => $unit->property_id, 'landlord_id' => $unit->property->owner_id,
                'tenant_id' => $tenant->id, 'status' => RentalStatus::PendingStart, 'original_start_date' => $start, 'start_date' => $start, 'end_date' => $end,
                'duration_months' => $months, 'annual_rent' => $rent, 'security_deposit' => $deposit, 'instalment_count' => count($schedule),
                'deposit_received_at' => $start, 'move_in_confirmed_at' => $start, 'notes' => $data['notes'] ?? null,
                'agreement_document_missing' => empty($data['agreement_documents']), 'registered_by' => $registeredBy->id,
            ]);
            $this->instalments->createSchedule($rental, $schedule);

            // Imported payment history: every recorded payment becomes a Payment row.
            foreach ($rental->instalments as $i) {
                if (Money::toCents($i->paid_amount) > 0) {
                    Payment::create(['instalment_id' => $i->id, 'rental_id' => $rental->id, 'payer_id' => $tenant->id, 'recorded_by' => $registeredBy->id,
                        'reference' => 'IMP-'.strtoupper(\Illuminate\Support\Str::random(10)), 'amount' => $i->paid_amount, 'currency' => app(SettingsService::class)->currency(),
                        'method' => 'manual', 'status' => PaymentStatus::Succeeded, 'paid_at' => $i->paid_at, 'notes' => 'Historical payment imported by Midterm registration']);
                }
            }

            // Record of the pre-existing agreement (signed offline before this system). Locked and hashed so it cannot be altered.
            $terms = ['source' => 'midterm_registration', 'signature_source' => 'offline_before_system', 'landlord' => ['id' => $rental->landlord_id, 'name' => $unit->property->owner->name],
                'tenant' => ['id' => $tenant->id, 'name' => $tenant->name], 'start_date' => $start->toDateString(), 'end_date' => $end->toDateString(),
                'duration_months' => $months, 'annual_rent' => $rent, 'security_deposit' => $deposit, 'currency' => app(SettingsService::class)->currency(),
                'instalments' => collect($schedule)->map(fn ($r, $k) => ['sequence' => $k + 1, 'due_date' => $r['due_date'], 'amount' => $r['amount']])->all()];
            $agreement = Agreement::create([
                'rental_id' => $rental->id, 'reference' => 'TMP-'.uniqid(), 'kind' => 'original', 'version' => 1, 'status' => 'signed',
                'title' => 'Existing tenancy agreement (registered) — '.$unit->full_label,
                'body' => '<p>Existing agreement registered on '.now()->format('d M Y').' by the administrator. The original was signed outside this system'.
                    ($rental->agreement_document_missing ? ' and <strong>no agreement document has been uploaded yet</strong>.' : '; the uploaded document is the record.').'</p>',
                'terms' => $terms, 'start_date' => $start, 'end_date' => $end, 'created_by' => $registeredBy->id,
            ]);
            $agreement->forceFill(['reference' => sprintf('AGR-%s-%06d', now()->format('Y'), $agreement->id), 'content_hash' => hash('sha256', $agreement->body.json_encode($terms)), 'locked_at' => now()])->save();
            if (! empty($data['agreement_documents'])) $this->attachments->attachStored($agreement, $data['agreement_documents'], 'agreement', $registeredBy);

            Audit::log('rental.midterm_registered', $rental, null, ['unit_id' => $unit->id, 'tenant_id' => $tenant->id, 'document_missing' => $rental->agreement_document_missing], null, $registeredBy);
            $this->lifecycle->sync($rental);
            if ($rental->refresh()->status === RentalStatus::Active) $unit->update(['status' => UnitStatus::Occupied]);

            foreach ([$tenant, $unit->property->owner] as $u) {
                $this->notifier->notify($u, 'midterm_registered', 'Existing rental registered', "Your rental of {$unit->full_label} ({$start->format('d M Y')} – {$end->format('d M Y')}) was registered in the system.".
                    ($rental->agreement_document_missing ? ' Note: the agreement document is still missing.' : ''));
            }
            return $rental;
        });
    }

    /** Preview used by the Midterm form and detail view (all values derived from the real schedule). */
    public function summary(Rental $rental, $today = null): array
    {
        $rows = $rental->instalments()->where('status', '!=', InstalmentStatus::Cancelled->value)->get()->map(fn ($i) => [
            'due_date' => $i->due_date->toDateString(), 'amount' => (string) $i->amount, 'paid_amount' => (string) $i->paid_amount,
            'paid_at' => $i->paid_at?->toDateString(), 'period_start' => $i->period_start?->toDateString(), 'period_end' => $i->period_end?->toDateString(),
        ])->all();
        return $this->midterm->summarise($rental->start_date, $rental->end_date, $rows, $today);
    }
}
