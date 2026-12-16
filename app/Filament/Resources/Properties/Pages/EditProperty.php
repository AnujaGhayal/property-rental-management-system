<?php

namespace App\Filament\Resources\Properties\Pages;

use App\Filament\Resources\Properties\PropertyResource;
use App\Filament\Support\DecisionActions;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;

class EditProperty extends EditRecord
{
    protected static string $resource = PropertyResource::class;

    protected function getHeaderActions(): array
    {
        return [ViewAction::make(), PropertyResource::submitAction(), ...DecisionActions::property(), DeleteAction::make()];
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        unset($data['owner_id'], $data['status'], $data['owner_name'], $data['status_display']);   // ownership and status are never edited here

        return $data;
    }
}
