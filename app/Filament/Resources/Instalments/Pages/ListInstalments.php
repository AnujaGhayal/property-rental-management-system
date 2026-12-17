<?php

namespace App\Filament\Resources\Instalments\Pages;

use App\Filament\Resources\Instalments\InstalmentResource;
use Filament\Resources\Pages\ListRecords;

class ListInstalments extends ListRecords
{
    protected static string $resource = InstalmentResource::class;

    public function getSubheading(): ?string
    {
        return \App\Filament\Support\Viewer::is('staff') ? 'Instalments come from the rental’s payment schedule. Staff can use “Record offline payment” on a row for cash, bank transfer or cheque.' : null;
    }
}
