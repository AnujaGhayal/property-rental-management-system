<?php

namespace App\Enums;

use App\Enums\Concerns\EnumHelpers;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/** Exactly four business roles. No other role exists in the system. */
enum Role: string implements HasLabel, HasColor
{
    use EnumHelpers;

    case Superadmin = 'superadmin';
    case Admin = 'admin';
    case Landlord = 'landlord';
    case Tenant = 'tenant';

    public function colors(): array
    {
        return ['superadmin' => 'danger', 'admin' => 'warning', 'landlord' => 'info', 'tenant' => 'success'];
    }
}
