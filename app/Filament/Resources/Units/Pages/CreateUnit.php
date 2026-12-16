<?php

namespace App\Filament\Resources\Units\Pages;

use App\Filament\Resources\Units\Concerns\GuardsUnitData;
use App\Filament\Resources\Units\UnitResource;
use Filament\Resources\Pages\CreateRecord;

class CreateUnit extends CreateRecord
{
    use GuardsUnitData;

    protected static string $resource = UnitResource::class;

    public function mount(): void
    {
        parent::mount();
        if ($pid = request()->integer('property')) $this->form->fill(['property_id' => $pid, 'status' => 'available', 'bedrooms' => 1, 'bathrooms' => 1, 'furnishing' => 'unfurnished', 'security_deposit' => 0]);
    }

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return $this->guardUnit($data, null);
    }

    protected function afterCreate(): void
    {
        $this->storeImages($this->getRecord());
    }
}
