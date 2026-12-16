<?php

namespace App\Enums;

use App\Enums\Concerns\EnumHelpers;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum PropertyStatus: string implements HasLabel, HasColor
{
    use EnumHelpers;

    case Draft = 'draft';
    case PendingVerification = 'pending_verification';
    case Verified = 'verified';
    case Rejected = 'rejected';
    case InfoRequested = 'info_requested';
    case Suspended = 'suspended';

    public function colors(): array
    {
        return ['draft'=>'gray','pending_verification'=>'warning','verified'=>'success','rejected'=>'danger','info_requested'=>'info','suspended'=>'danger'];
    }
}
