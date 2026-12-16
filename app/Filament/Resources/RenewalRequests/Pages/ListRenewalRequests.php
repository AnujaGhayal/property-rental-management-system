<?php

namespace App\Filament\Resources\RenewalRequests\Pages;

use App\Filament\Resources\RenewalRequests\RenewalRequestResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListRenewalRequests extends ListRecords
{
    protected static string $resource = RenewalRequestResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('Request a renewal')];
    }
}
