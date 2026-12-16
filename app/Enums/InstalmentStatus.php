<?php

namespace App\Enums;

use App\Enums\Concerns\EnumHelpers;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum InstalmentStatus: string implements HasLabel, HasColor
{
    use EnumHelpers;

    case Scheduled = 'scheduled';
    case PartiallyPaid = 'partially_paid';
    case Paid = 'paid';
    case Overdue = 'overdue';
    case Waived = 'waived';
    case Cancelled = 'cancelled';

    public function colors(): array
    {
        return ['scheduled'=>'info','partially_paid'=>'warning','paid'=>'success','overdue'=>'danger','waived'=>'gray','cancelled'=>'gray'];
    }
}
