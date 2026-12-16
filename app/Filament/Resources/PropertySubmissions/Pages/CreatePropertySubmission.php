<?php

namespace App\Filament\Resources\PropertySubmissions\Pages;

use App\Filament\Resources\PropertySubmissions\PropertySubmissionResource;
use App\Filament\Support\Service;
use App\Services\PropertySubmissionService;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class CreatePropertySubmission extends CreateRecord
{
    protected static string $resource = PropertySubmissionResource::class;
    protected static bool $canCreateAnother = false;

    public function getTitle(): string { return 'Add a property'; }

    protected function handleRecordCreation(array $data): Model
    {
        try {
            return app(PropertySubmissionService::class)->submit(auth()->user(), $data);
        } catch (ValidationException $e) {
            Notification::make()->danger()->title('Not submitted')->body(Service::errors($e))->send();
            throw ValidationException::withMessages(collect($e->errors())->mapWithKeys(fn ($m, $k) => ['data.'.$k => $m])->all());
        }
    }

    protected function getCreatedNotificationTitle(): ?string { return 'Sent to the landlord for approval'; }
    protected function getCreateFormAction(): \Filament\Actions\Action { return parent::getCreateFormAction()->label('Send to landlord'); }
}
