<?php

namespace App\Filament\Resources\Properties\Pages;

use App\Enums\PropertyStatus;
use App\Filament\Resources\Properties\PropertyResource;
use App\Models\User;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Validation\ValidationException;

class CreateProperty extends CreateRecord
{
    protected static string $resource = PropertyResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $u = auth()->user();
        if ($u->isLandlord()) {
            $data['owner_id'] = $u->id;                                // never taken from the request
        } else {
            $owner = User::find($data['owner_id'] ?? 0);
            if (! $owner || ! $owner->holdsRole(\App\Enums\Role::Landlord)) {
                throw ValidationException::withMessages(['data.owner_id' => 'Select a landlord as the owner.']);
            }
        }
        $data['status'] = PropertyStatus::Draft->value;
        unset($data['owner_name'], $data['status_display']);

        return $data;
    }
}
