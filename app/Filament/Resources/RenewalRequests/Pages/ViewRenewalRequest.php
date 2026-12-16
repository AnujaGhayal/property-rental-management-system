<?php

namespace App\Filament\Resources\RenewalRequests\Pages;

use App\Filament\Resources\RenewalRequests\RenewalRequestResource;
use Filament\Resources\Pages\ViewRecord;

class ViewRenewalRequest extends ViewRecord
{
    protected static string $resource = RenewalRequestResource::class;

    protected function getHeaderActions(): array
    {
        return RenewalRequestResource::actions();
    }
}
