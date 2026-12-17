<?php

namespace App\Filament\Resources\RentalApplications\Pages;

use App\Filament\Resources\RentalApplications\RentalApplicationResource;
use App\Filament\Support\Service;
use App\Models\Unit;
use App\Services\AttachmentService;
use App\Services\RentalApplicationService;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class CreateRentalApplication extends CreateRecord
{
    protected static string $resource = RentalApplicationResource::class;
    protected static bool $canCreateAnother = false;

    public function mount(): void
    {
        parent::mount();
        $id = request()->integer('unit');
        if ($id && ! Unit::searchable()->whereKey($id)->exists()) {
            Notification::make()->warning()->title('That unit is no longer available')->body('It may have been reserved or withdrawn. Please pick another unit.')->persistent()->send();
            $this->form->fill(['unit_id' => null, 'duration_months' => 12, 'instalment_count' => 1, 'occupants_count' => 1]);
        }
    }

    public function getTitle(): string { return \App\Filament\Support\OnBehalf::staff() ? 'New Rental application for a tenant' : 'Apply for a unit'; }

    protected function handleRecordCreation(array $data): Model
    {
        $tenant = \App\Filament\Support\OnBehalf::resolveTenant($data, 'applications.manage');
        unset($data['unit_id'], $data['tenant_id']);
        $unitId = (int) $this->data['unit_id'];

        try {
            $app = app(RentalApplicationService::class)->submit($tenant, $unitId, $data);
            \App\Filament\Support\OnBehalf::audit('rental_application.created_on_behalf', $app, $tenant);
        } catch (ValidationException $e) {
            $map = ['unit' => 'data.unit_id'];
            $errors = collect($e->errors())->mapWithKeys(fn ($m, $k) => [$map[$k] ?? 'data.'.$k => $m])->all();
            Notification::make()->danger()->title('Application not submitted')->body(Service::errors($e))->send();
            throw ValidationException::withMessages($errors);
        }
        return $app;
    }

    protected function getCreatedNotificationTitle(): ?string { return 'Application submitted'; }
    protected function getCreateFormAction(): \Filament\Actions\Action { return parent::getCreateFormAction()->label('Submit application'); }
}
