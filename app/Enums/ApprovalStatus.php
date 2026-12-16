<?php

namespace App\Enums;

use App\Enums\Concerns\EnumHelpers;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum ApprovalStatus: string implements HasLabel, HasColor
{
    use EnumHelpers;

    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case InfoRequested = 'info_requested';
    case Expired = 'expired';
    case Cancelled = 'cancelled';
    case Counteroffered = 'counteroffered';

    public function colors(): array
    {
        return ['pending'=>'warning','approved'=>'success','rejected'=>'danger','info_requested'=>'info','expired'=>'gray','cancelled'=>'gray','counteroffered'=>'warning'];
    }
}
