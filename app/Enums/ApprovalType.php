<?php

namespace App\Enums;

use App\Enums\Concerns\EnumHelpers;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum ApprovalType: string implements HasLabel, HasColor
{
    use EnumHelpers;

    case LandlordVerification = 'landlord_verification';
    case PropertyVerification = 'property_verification';
    case NewRental = 'new_rental';
    case Renewal = 'renewal';
    case MidTermRequest = 'mid_term_request';
    case AgreementSigning = 'agreement_signing';
    case PropertySubmission = 'property_submission';

    public function colors(): array
    {
        return ['landlord_verification'=>'info','property_verification'=>'info','new_rental'=>'success','renewal'=>'warning','mid_term_request'=>'warning','agreement_signing'=>'primary','property_submission'=>'success'];
    }
}
