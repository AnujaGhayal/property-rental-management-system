<?php

namespace App\Enums;

use App\Enums\Concerns\EnumHelpers;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum RequestStatus: string implements HasLabel, HasColor
{
    use EnumHelpers;

    case Submitted = 'submitted';
    case InfoRequested = 'info_requested';
    case Counteroffered = 'counteroffered';
    case Accepted = 'accepted';
    case Rejected = 'rejected';
    case Withdrawn = 'withdrawn';
    case Expired = 'expired';
    case Completed = 'completed';

    public function colors(): array
    {
        return ['submitted'=>'info','info_requested'=>'warning','counteroffered'=>'warning','accepted'=>'success','rejected'=>'danger','withdrawn'=>'gray','expired'=>'gray','completed'=>'success'];
    }
}
