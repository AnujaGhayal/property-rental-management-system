<?php

namespace App\Enums;

use App\Enums\Concerns\EnumHelpers;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum MidTermRequestType: string implements HasLabel, HasColor
{
    use EnumHelpers;

    case AddOccupant = 'add_occupant';
    case RemoveOccupant = 'remove_occupant';
    case ChangeTerms = 'change_terms';
    case ChangeRent = 'change_rent';
    case ChangePaymentPlan = 'change_payment_plan';
    case EarlyTermination = 'early_termination';
    case Other = 'other';

    public function colors(): array
    {
        return ['add_occupant'=>'info','remove_occupant'=>'info','change_terms'=>'warning','change_rent'=>'warning','change_payment_plan'=>'warning','early_termination'=>'danger','other'=>'gray'];
    }
}
