<?php

namespace App\Enums;

use App\Enums\Concerns\EnumHelpers;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum PropertyType: string implements HasLabel, HasColor
{
    use EnumHelpers;

    case Apartment = 'apartment';
    case Villa = 'villa';
    case Townhouse = 'townhouse';
    case Studio = 'studio';
    case Penthouse = 'penthouse';
    case Office = 'office';
    case Shop = 'shop';
    case Warehouse = 'warehouse';

    public function colors(): array
    {
        return [];
    }
}
