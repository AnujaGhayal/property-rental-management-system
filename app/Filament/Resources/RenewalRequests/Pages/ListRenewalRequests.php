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

    public function getSubheading(): ?string
    {
        return \App\Filament\Support\Viewer::is('staff') ? 'Renewal: a tenant asks to extend a rental that is about to end. (Applying for a different unit is a New Rental application.)' : null;
    }
}
