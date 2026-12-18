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

    /** The only property types offered in dropdowns and filters. The other cases stay in the enum so old records still load. */
    public static function residentialOptions(): array
    {
        return collect([self::Apartment, self::Villa, self::Townhouse])->mapWithKeys(fn ($c) => [$c->value => $c->getLabel()])->all();
    }

    public function colors(): array
    {
        return [];
    }
}
