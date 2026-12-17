<?php

namespace App\Filament\Resources\RentalApplications\Pages;

use App\Filament\Resources\RentalApplications\RentalApplicationResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListRentalApplications extends ListRecords
{
    protected static string $resource = RentalApplicationResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('New application')];
    }

    public function getSubheading(): ?string
    {
        return \App\Filament\Support\Viewer::is('staff') ? 'New Rental: a tenant applies for an available unit and the landlord decides. (Extending an existing rental is a Renewal request.)' : null;
    }
}
