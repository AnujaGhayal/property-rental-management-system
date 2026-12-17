<?php

namespace App\Filament\Resources\Payments\Pages;

use App\Filament\Resources\Payments\PaymentResource;
use Filament\Resources\Pages\ListRecords;

class ListPayments extends ListRecords
{
    protected static string $resource = PaymentResource::class;

    public function getSubheading(): ?string
    {
        return \App\Filament\Support\Viewer::is('staff') ? 'Payments are created when a tenant pays an instalment. To enter cash, a bank transfer or a cheque, open Payments → Instalments and use “Record offline payment” on the instalment.' : null;
    }
}
