<?php

namespace App\Models;

use App\Enums\Furnishing;
use App\Enums\PropertyStatus;
use App\Enums\UnitStatus;
use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Validation\ValidationException;

class Unit extends Model
{
    use SoftDeletes, Auditable;

    protected static function booted(): void
    {
        static::saving(function (Unit $unit): void {
            if (is_numeric($unit->unit_number) && (float) $unit->unit_number <= 0) {
                throw ValidationException::withMessages(['unit_number' => 'Unit number must be greater than 0.']);
            }
        });
    }

    protected $guarded = ['id'];
    protected function casts(): array
    {
        return [
            'amenities' => 'array', 'available_from' => 'date', 'annual_rent' => 'decimal:2', 'security_deposit' => 'decimal:2',
            'area_sqm' => 'decimal:2', 'status' => UnitStatus::class, 'furnishing' => Furnishing::class,
        ];
    }

    public function property() { return $this->belongsTo(Property::class); }
    /** Legacy reference retained only to preserve pre-consolidation building data. */
    public function legacyBuilding() { return $this->belongsTo(Building::class, 'legacy_building_id'); }
    public function rentals() { return $this->hasMany(Rental::class); }
    public function applications() { return $this->hasMany(RentalApplication::class); }
    public function attachments() { return $this->morphMany(Attachment::class, 'attachable'); }

    public function getFullLabelAttribute(): string
    {
        return trim($this->property?->name.' — Unit '.$this->unit_number);
    }

    /** Units tenants may search: available, in a verified property. */
    public function scopeSearchable(Builder $q): Builder
    {
        return $q->where('status', UnitStatus::Available->value)
            ->whereHas('property', fn ($p) => $p->where('status', PropertyStatus::Verified->value));
    }
}
