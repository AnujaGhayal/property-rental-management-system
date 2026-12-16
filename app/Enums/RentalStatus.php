<?php

namespace App\Enums;

use App\Enums\Concerns\EnumHelpers;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum RentalStatus: string implements HasLabel, HasColor
{
    use EnumHelpers;

    case PendingAgreement = 'pending_agreement';
    case PendingStart = 'pending_start';
    case Active = 'active';
    case Expired = 'expired';
    case Terminated = 'terminated';
    case Renewed = 'renewed';
    case Cancelled = 'cancelled';

    public function colors(): array
    {
        return ['pending_agreement'=>'warning','pending_start'=>'info','active'=>'success','expired'=>'gray','terminated'=>'danger','renewed'=>'gray','cancelled'=>'gray'];
    }
}
