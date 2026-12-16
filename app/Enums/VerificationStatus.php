<?php

namespace App\Enums;

use App\Enums\Concerns\EnumHelpers;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum VerificationStatus: string implements HasLabel, HasColor
{
    use EnumHelpers;

    case Pending = 'pending';
    case Verified = 'verified';
    case Rejected = 'rejected';
    case InfoRequested = 'info_requested';

    public function colors(): array
    {
        return ['pending'=>'warning','verified'=>'success','rejected'=>'danger','info_requested'=>'info'];
    }
}
