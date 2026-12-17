<?php

namespace App\Services;

use App\Enums\UnitStatus;
use App\Models\Property;
use App\Models\Unit;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Creates many identical units in one go (e.g. 70 × 1-bedroom, then 30 × 2-bedroom).
 * Numbers are generated as  <prefix><floor><position padded to 2 digits>  — floor 3, position 7 → "307".
 * All-or-nothing: if any generated number already exists, nothing is created and the clashes are listed.
 */
class UnitBulkService
{
    public const MAX_PER_BATCH = 500;

    /** @return array<int, string> the unit numbers that would be created */
    public function numbers(array $d): array
    {
        $from = (int) ($d['floor_from'] ?? 1);
        $to = (int) ($d['floor_to'] ?? $from);
        $perFloor = (int) ($d['units_per_floor'] ?? 1);
        $first = (int) ($d['first_position'] ?? 1);
        $prefix = trim((string) ($d['prefix'] ?? ''));
        $errors = [];
        if ($to < $from) $errors['floor_to'] = 'The last floor must not be below the first floor.';
        if ($perFloor < 1) $errors['units_per_floor'] = 'Enter at least one unit per floor.';
        if ($first < 0 || $first + $perFloor - 1 > 99) $errors['units_per_floor'] = 'Positions run 01–99 on each floor (first position + units per floor must stay within 99).';
        if (! $errors && ($to - $from + 1) * $perFloor > self::MAX_PER_BATCH) $errors['units_per_floor'] = 'At most '.self::MAX_PER_BATCH.' units can be created in one batch.';
        if ($errors) throw ValidationException::withMessages($errors);

        $out = [];
        for ($f = $from; $f <= $to; $f++) {
            for ($p = $first; $p < $first + $perFloor; $p++) {
                $out[] = $prefix.($f === 0 ? '' : $f).str_pad((string) $p, 2, '0', STR_PAD_LEFT);
            }
        }

        return $out;
    }

    public function create(Property $property, ?int $buildingId, array $d, $actor): int
    {
        $numbers = $this->numbers($d);
        if (! filled($d['annual_rent'] ?? null) || (float) $d['annual_rent'] <= 0) throw ValidationException::withMessages(['annual_rent' => 'Enter the annual rent.']);
        if ((float) ($d['security_deposit'] ?? 0) > (float) $d['annual_rent']) throw ValidationException::withMessages(['security_deposit' => 'The deposit cannot exceed the annual rent.']);

        return DB::transaction(function () use ($property, $buildingId, $d, $numbers, $actor) {
            $taken = Unit::withTrashed()->where('property_id', $property->id)
                ->when($buildingId, fn ($q) => $q->where('building_id', $buildingId), fn ($q) => $q->whereNull('building_id'))
                ->whereIn('unit_number', $numbers)->pluck('unit_number')->all();
            if ($taken) {
                throw ValidationException::withMessages(['units' => count($taken).' of these numbers already exist ('.implode(', ', array_slice($taken, 0, 8)).(count($taken) > 8 ? ', …' : '').'). Nothing was created — change the prefix or first position.']);
            }
            $from = (int) ($d['floor_from'] ?? 1);
            $perFloor = (int) $d['units_per_floor'];
            foreach ($numbers as $i => $number) {
                Unit::create([
                    'property_id' => $property->id, 'building_id' => $buildingId, 'unit_number' => $number,
                    'floor' => $from + intdiv($i, $perFloor),
                    'bedrooms' => (int) ($d['bedrooms'] ?? 1), 'bathrooms' => (int) ($d['bathrooms'] ?? 1),
                    'area_sqm' => filled($d['area_sqm'] ?? null) ? $d['area_sqm'] : null, 'furnishing' => $d['furnishing'] ?? 'unfurnished',
                    'amenities' => $d['amenities'] ?? null, 'description' => $d['description'] ?? null,
                    'annual_rent' => $d['annual_rent'], 'security_deposit' => $d['security_deposit'] ?? 0,
                    'available_from' => $d['available_from'] ?? null, 'status' => UnitStatus::Available,
                ]);
            }
            Audit::log('units.bulk_created', $property, null, ['count' => count($numbers), 'building_id' => $buildingId, 'first' => $numbers[0], 'last' => end($numbers)], null, $actor);

            return count($numbers);
        });
    }
}
