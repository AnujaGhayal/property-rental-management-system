<?php

namespace App\Filament\Resources\RentalApplications\Pages;

use App\Filament\Resources\RentalApplications\RentalApplicationResource;
use App\Filament\Support\ApprovalActions;
use Filament\Resources\Pages\ViewRecord;

class ViewRentalApplication extends ViewRecord
{
    protected static string $resource = RentalApplicationResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ApprovalActions::review(),
            RentalApplicationResource::respondAction(),
            RentalApplicationResource::withdrawAction(),
            ApprovalActions::intervene(),
        ];
    }
}
