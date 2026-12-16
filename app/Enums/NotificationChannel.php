<?php

namespace App\Enums;

use App\Enums\Concerns\EnumHelpers;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum NotificationChannel: string implements HasLabel, HasColor
{
    use EnumHelpers;

    case Email = 'email';
    case Sms = 'sms';
    case Both = 'both';

    public function colors(): array
    {
        return [];
    }
}
