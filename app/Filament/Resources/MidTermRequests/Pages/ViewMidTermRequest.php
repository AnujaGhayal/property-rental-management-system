<?php

namespace App\Filament\Resources\MidTermRequests\Pages;

use App\Filament\Resources\MidTermRequests\MidTermRequestResource;
use Filament\Resources\Pages\ViewRecord;

class ViewMidTermRequest extends ViewRecord
{
    protected static string $resource = MidTermRequestResource::class;

    protected function getHeaderActions(): array
    {
        return MidTermRequestResource::actions();
    }
}
