<?php

namespace App\Filament\Resources\MidTermRequests\Pages;

use App\Filament\Resources\MidTermRequests\MidTermRequestResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListMidTermRequests extends ListRecords
{
    protected static string $resource = MidTermRequestResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('New request')];
    }
}
