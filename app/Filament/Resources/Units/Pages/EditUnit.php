<?php

namespace App\Filament\Resources\Units\Pages;

use App\Filament\Resources\Units\Concerns\GuardsUnitData;
use App\Filament\Resources\Units\UnitResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditUnit extends EditRecord
{
    use GuardsUnitData;

    protected static string $resource = UnitResource::class;

    protected function getHeaderActions(): array
    {
        return [DeleteAction::make()];
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        return $this->guardUnit($data, $this->getRecord());
    }

    protected function afterSave(): void
    {
        $this->storeImages($this->getRecord());
    }
}
