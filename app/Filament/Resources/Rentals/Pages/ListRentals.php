<?php

namespace App\Filament\Resources\Rentals\Pages;

use App\Filament\Resources\Rentals\RentalResource;
use App\Filament\Resources\MidTermRequests\MidTermRequestResource;
use App\Filament\Resources\RenewalRequests\RenewalRequestResource;
use App\Filament\Resources\RentalApplications\RentalApplicationResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListRentals extends ListRecords
{
    protected static string $resource = RentalResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Register Midterm rental')->icon('heroicon-o-clipboard-document-check'),
            Action::make('newRental')->label('New Rental (for a tenant)')->icon('heroicon-o-plus-circle')->color('gray')
                ->visible(fn () => RentalApplicationResource::canCreate())->url(fn () => RentalApplicationResource::getUrl('create')),
            Action::make('renewal')->label('Renewal (for a tenant)')->icon('heroicon-o-arrow-path')->color('gray')
                ->visible(fn () => RenewalRequestResource::canCreate())->url(fn () => RenewalRequestResource::getUrl('create')),
            Action::make('midterm')->label('Mid-term request (for a tenant)')->icon('heroicon-o-adjustments-horizontal')->color('gray')
                ->visible(fn () => MidTermRequestResource::canCreate())->url(fn () => MidTermRequestResource::getUrl('create')),
        ];
    }
}
