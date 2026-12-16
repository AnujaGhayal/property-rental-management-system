<?php

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Users\Concerns\PersistsUserExtras;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Support\DecisionActions;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class EditUser extends EditRecord
{
    use PersistsUserExtras;

    protected static string $resource = UserResource::class;

    protected function getHeaderActions(): array
    {
        return [ViewAction::make(), ...DecisionActions::landlord(), UserResource::suspendAction()];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        return $this->fillUserExtras($data, $this->getRecord());
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        abort_unless(auth()->user()?->can('update', $record), 403);
        $data = $this->splitUserData($data, $record);

        return DB::transaction(function () use ($record, $data) {
            $record->update($data);
            $this->persistExtras($record);

            return $record;
        });
    }
}
