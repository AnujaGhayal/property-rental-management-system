<?php

namespace App\Enums;

use App\Enums\Concerns\EnumHelpers;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum AgreementStatus: string implements HasLabel, HasColor
{
    use EnumHelpers;

    case Draft = 'draft';
    case PendingSignatures = 'pending_signatures';
    case Signed = 'signed';
    case Superseded = 'superseded';
    case Void = 'void';

    public function colors(): array
    {
        return ['draft'=>'gray','pending_signatures'=>'warning','signed'=>'success','superseded'=>'gray','void'=>'danger'];
    }
}
