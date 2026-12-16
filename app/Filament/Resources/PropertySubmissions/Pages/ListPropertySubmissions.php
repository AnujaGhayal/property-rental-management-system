<?php

namespace App\Filament\Resources\PropertySubmissions\Pages;

use App\Filament\Resources\PropertySubmissions\PropertySubmissionResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListPropertySubmissions extends ListRecords
{
    protected static string $resource = PropertySubmissionResource::class;
    protected function getHeaderActions(): array { return [CreateAction::make()->label('Add a property')]; }
}
