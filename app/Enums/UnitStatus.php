<?php

namespace App\Enums;

use App\Enums\Concerns\EnumHelpers;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum UnitStatus: string implements HasLabel, HasColor
{
    use EnumHelpers;

    case Available = 'available';
    case Reserved = 'reserved';
    case Occupied = 'occupied';
    case Unavailable = 'unavailable';

    public function colors(): array
    {
        return ['available'=>'success','reserved'=>'warning','occupied'=>'info','unavailable'=>'gray'];
    }
}
