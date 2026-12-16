<?php

namespace App\Enums;

use App\Enums\Concerns\EnumHelpers;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum ApplicationStatus: string implements HasLabel, HasColor
{
    use EnumHelpers;

    case Submitted = 'submitted';
    case InfoRequested = 'info_requested';
    case Accepted = 'accepted';
    case Rejected = 'rejected';
    case Withdrawn = 'withdrawn';
    case Expired = 'expired';
    case Converted = 'converted';

    public function colors(): array
    {
        return ['submitted'=>'info','info_requested'=>'warning','accepted'=>'success','rejected'=>'danger','withdrawn'=>'gray','expired'=>'gray','converted'=>'success'];
    }
}
