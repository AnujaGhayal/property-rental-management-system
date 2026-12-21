<?php

namespace App\Filament\Resources\Properties\Pages;

use App\Enums\PropertyStatus;
use App\Enums\VerificationStatus;
use App\Filament\Resources\Properties\PropertyResource;
use App\Models\Attachment;
use App\Models\Property;
use App\Models\User;
use App\Services\AttachmentService;
use App\Services\VerificationService;
use App\Support\Audit;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CreateProperty extends CreateRecord
{
    protected static string $resource = PropertyResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $u = auth()->user();
        if ($u->isLandlord()) {
            if ($u->landlordDetail?->verification_status !== VerificationStatus::Verified) {
                Notification::make()->danger()->title('Your landlord account is not verified yet')
                    ->body('An administrator must verify your landlord profile before you can add a property.')->send();
                $this->halt();
            }
            $data['owner_id'] = $u->id;                                // never taken from the request
        } else {
            $owner = User::find($data['owner_id'] ?? 0);
            if (! $owner || ! $owner->holdsRole(\App\Enums\Role::Landlord)) {
                throw ValidationException::withMessages(['data.owner_id' => 'Select a landlord as the owner.']);
            }
        }
        $data['status'] = $u->isStaff() ? PropertyStatus::Verified->value : PropertyStatus::Draft->value;
        if ($u->isStaff()) {
            $data['verified_by'] = $u->id;
            $data['verified_at'] = now();
            $data['verification_notes'] = 'Created and approved by staff with title deed on file.';
        }
        unset($data['owner_name'], $data['status_display']);

        return $data;
    }

    protected function handleRecordCreation(array $data): Model
    {
        $u = auth()->user();
        $deedPath = Arr::pull($data, 'title_deed_document');

        if (blank($deedPath)) {
            throw ValidationException::withMessages(['data.title_deed_document' => 'Upload the title deed before submitting this property.']);
        }

        $property = DB::transaction(function () use ($data, $deedPath, $u): Property {
            /** @var Property $property */
            $property = static::getModel()::create($data);

            app(AttachmentService::class)->attachStored($property, $deedPath, 'title_deed', $u);

            if ($u->isStaff()) {
                Audit::log('property.created_and_verified', $property, null, ['owner_id' => $property->owner_id], null, $u);
            }

            if ($u->isLandlord()) {
                // Same transaction: if the hand-off to the administrators fails, no draft property is left behind.
                app(VerificationService::class)->submitProperty($property, $u);
            }

            return $property;
        });

        return $property;
    }
}
