<?php

namespace App\Filament\Resources\Buildings\Pages;

use App\Filament\Resources\Buildings\BuildingResource;
use App\Filament\Support\PropertyScope;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditBuilding extends EditRecord
{
    protected static string $resource = BuildingResource::class;

    protected function getHeaderActions(): array
    {
        return [DeleteAction::make()];
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $p = PropertyScope::assertProperty($data['property_id'] ?? null, 'buildings.manage');
        if ((int) $p->id !== (int) $this->getRecord()->property_id && $this->getRecord()->units()->exists()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['data.property_id' => 'A building that already has units cannot be moved to another property.']);
        }

        return $data;
    }
}
