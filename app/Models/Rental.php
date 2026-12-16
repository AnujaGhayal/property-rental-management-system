<?php

namespace App\Models;

use App\Enums\RentalStatus;
use App\Enums\RentalType;
use App\Models\Concerns\Auditable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Rental extends Model
{
    use SoftDeletes, Auditable;

    /** Statuses that occupy the unit for overlap checks. */
    public const BLOCKING = ['pending_agreement', 'pending_start', 'active', 'expired', 'terminated', 'renewed'];

    protected $guarded = ['id'];
    protected function casts(): array
    {
        return [
            'type' => RentalType::class, 'status' => RentalStatus::class,
            'original_start_date' => 'date', 'start_date' => 'date', 'end_date' => 'date', 'termination_effective_date' => 'date',
            'annual_rent' => 'decimal:2', 'security_deposit' => 'decimal:2', 'agreement_document_missing' => 'boolean',
            'deposit_received_at' => 'datetime', 'move_in_confirmed_at' => 'datetime', 'activated_at' => 'datetime', 'terminated_at' => 'datetime',
        ];
    }

    public function unit() { return $this->belongsTo(Unit::class); }
    public function property() { return $this->belongsTo(Property::class); }
    public function landlord() { return $this->belongsTo(User::class, 'landlord_id'); }
    public function tenant() { return $this->belongsTo(User::class, 'tenant_id'); }
    public function previousRental() { return $this->belongsTo(Rental::class, 'previous_rental_id'); }
    public function nextRental() { return $this->hasOne(Rental::class, 'previous_rental_id'); }
    public function application() { return $this->belongsTo(RentalApplication::class, 'application_id'); }
    public function agreements() { return $this->hasMany(Agreement::class)->orderBy('id'); }
    public function instalments() { return $this->hasMany(Instalment::class)->orderBy('due_date')->orderBy('sequence'); }
    public function payments() { return $this->hasMany(Payment::class); }
    public function occupants() { return $this->hasMany(Occupant::class); }
    public function renewalRequests() { return $this->hasMany(RenewalRequest::class); }
    public function midTermRequests() { return $this->hasMany(MidTermRequest::class); }
    public function attachments() { return $this->morphMany(Attachment::class, 'attachable'); }
    public function registrar() { return $this->belongsTo(User::class, 'registered_by'); }

    public function currentAgreement(): ?Agreement
    {
        return $this->agreements()->whereNotIn('status', ['superseded', 'void'])->latest('id')->first();
    }

    /** Last day the unit is occupied under this rental (early termination shortens it). */
    public function effectiveEndDate(): CarbonInterface
    {
        return $this->termination_effective_date && $this->termination_effective_date->lt($this->end_date)
            ? $this->termination_effective_date : $this->end_date;
    }

    /** Rentals whose (effective) period overlaps [start, end] for the same unit. */
    public function scopeOverlapping(Builder $q, int $unitId, CarbonInterface|string $start, CarbonInterface|string $end, ?int $ignoreId = null): Builder
    {
        return $q->where('unit_id', $unitId)
            ->whereIn('status', self::BLOCKING)
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->where('start_date', '<=', $end)
            ->whereRaw('COALESCE(LEAST(end_date, termination_effective_date), end_date) >= ?', [\Carbon\Carbon::parse($start)->toDateString()]);
    }

    public function scopeActive(Builder $q): Builder { return $q->where('status', RentalStatus::Active->value); }

    public function scopeVisibleTo(Builder $q, User $u): Builder
    {
        return match (true) {
            $u->isStaff() => $q,
            $u->isLandlord() => $q->where('landlord_id', $u->id),
            $u->isTenant() => $q->where('tenant_id', $u->id),
            default => $q->whereRaw('1 = 0'),
        };
    }

    /** Days until the end date (negative once expired). */
    public function daysUntilExpiry(?CarbonInterface $today = null): int
    {
        $today = ($today ?? now())->copy()->startOfDay();
        return (int) $today->diffInDays($this->end_date->copy()->startOfDay(), false);
    }

    /** Whether the agreement is within its term on $today (both boundaries inclusive). */
    public function isWithinTerm(?CarbonInterface $today = null): bool
    {
        $today = ($today ?? now())->copy()->startOfDay();
        return $today->betweenIncluded($this->start_date, $this->effectiveEndDate());
    }
}
