<?php

namespace App\Filament\Resources\RenewalRequests\Pages;

use App\Filament\Resources\RenewalRequests\RenewalRequestResource;
use App\Filament\Support\Service;
use App\Models\Rental;
use App\Services\RenewalService;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class CreateRenewalRequest extends CreateRecord
{
    protected static string $resource = RenewalRequestResource::class;
    protected static bool $canCreateAnother = false;

    public function getTitle(): string { return 'Request a renewal'; }

    protected function handleRecordCreation(array $data): Model
    {
        $rental = Rental::where('tenant_id', auth()->id())->findOrFail($data['rental_id']);
        unset($data['rental_id']);
        try {
            return app(RenewalService::class)->submit(auth()->user(), $rental, $data);
        } catch (ValidationException $e) {
            Notification::make()->danger()->title('Renewal not submitted')->body(Service::errors($e))->send();
            throw ValidationException::withMessages(collect($e->errors())->mapWithKeys(fn ($m, $k) => ['data.'.($k === 'rental' ? 'rental_id' : $k) => $m])->all());
        }
    }

    protected function getCreatedNotificationTitle(): ?string { return 'Renewal request sent to the landlord'; }
    protected function getCreateFormAction(): \Filament\Actions\Action { return parent::getCreateFormAction()->label('Submit renewal request'); }
}
