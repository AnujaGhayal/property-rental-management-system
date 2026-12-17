<?php

namespace App\Filament\Resources\PropertySubmissions\Pages;

use App\Filament\Resources\PropertySubmissions\PropertySubmissionResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListPropertySubmissions extends ListRecords
{
    protected static string $resource = PropertySubmissionResource::class;
    protected function getHeaderActions(): array { return [CreateAction::make()->label('Add a property')]; }

    public function getSubheading(): ?string
    {
        return \App\Filament\Support\Viewer::is('staff') ? 'Properties that tenants have suggested. Each goes to its owner for approval; once approved it appears under Properties and in the listings.' : null;
    }
}
