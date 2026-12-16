<?php

namespace App\Filament\Resources\Units\Concerns;

use App\Enums\UnitStatus;
use App\Filament\Support\PropertyScope;
use App\Models\Unit;
use Illuminate\Validation\ValidationException;

/** Server-side rules for unit forms: the form's option lists are never trusted. */
trait GuardsUnitData
{
    protected array $newImages = [];

    protected function guardUnit(array $data, ?Unit $unit): array
    {
        $property = PropertyScope::assertProperty($data['property_id'] ?? null, 'units.manage');
        $building = PropertyScope::assertBuilding($data['building_id'] ?? null, $property);
        $data['building_id'] = $building?->id;

        if ($unit && (int) $unit->property_id !== (int) $property->id && $unit->rentals()->exists()) {
            throw ValidationException::withMessages(['data.property_id' => 'A unit with rentals cannot be moved to another property.']);
        }

        $dup = Unit::withTrashed()->where('property_id', $property->id)->where('unit_number', $data['unit_number'])
            ->when($building, fn ($q) => $q->where('building_id', $building->id), fn ($q) => $q->whereNull('building_id'))
            ->when($unit, fn ($q) => $q->where('id', '!=', $unit->id))->exists();
        if ($dup) {
            throw ValidationException::withMessages(['data.unit_number' => 'A unit numbered “'.$data['unit_number'].'” already exists here. Unit numbers must be unique.']);
        }

        if ($unit && in_array($unit->status, [UnitStatus::Reserved, UnitStatus::Occupied], true)) {
            unset($data['status']);                                   // system-controlled
        } elseif (! in_array($data['status'] ?? 'available', [UnitStatus::Available->value, UnitStatus::Unavailable->value], true)) {
            throw ValidationException::withMessages(['data.status' => 'Units can only be set to available or unavailable. Reserved and occupied are controlled by the rental workflow.']);
        }

        $this->newImages = array_values(array_filter((array) ($data['images'] ?? [])));
        unset($data['images']);

        return $data;
    }

    protected function storeImages(Unit $unit): void
    {
        if ($this->newImages) app(\App\Services\AttachmentService::class)->attachStored($unit, $this->newImages, 'images', auth()->user());
        $this->newImages = [];
    }
}
