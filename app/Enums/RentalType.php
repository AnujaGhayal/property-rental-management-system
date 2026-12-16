<?php

namespace App\Enums;

use App\Enums\Concerns\EnumHelpers;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/** The three rental workflows. Values are used verbatim in the database. */
enum RentalType: string implements HasLabel, HasColor
{
    use EnumHelpers;

    case Midterm = 'Midterm';
    case NewRental = 'New Rental';
    case Renewal = 'Renewal';

    public function getLabel(): string
    {
        return $this->value;
    }

    public function colors(): array
    {
        return ['Midterm' => 'warning', 'New Rental' => 'success', 'Renewal' => 'info'];
    }
}
