<?php

namespace App\Enums;

use App\Enums\Concerns\EnumHelpers;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum Furnishing: string implements HasLabel, HasColor
{
    use EnumHelpers;

    case Unfurnished = 'unfurnished';
    case SemiFurnished = 'semi_furnished';
    case Furnished = 'furnished';

    public function colors(): array
    {
        return [];
    }
}
