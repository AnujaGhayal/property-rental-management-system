<?php

namespace App\Enums;

enum Emirate: string
{
    case AbuDhabi = 'Abu Dhabi';
    case Dubai = 'Dubai';
    case Sharjah = 'Sharjah';
    case Ajman = 'Ajman';
    case UmmAlQuwain = 'Umm Al Quwain';
    case RasAlKhaimah = 'Ras Al Khaimah';
    case Fujairah = 'Fujairah';

    /** @return array<string, string> */
    public static function options(): array
    {
        return collect(self::cases())->mapWithKeys(fn (self $emirate) => [$emirate->value => $emirate->value])->all();
    }
}
