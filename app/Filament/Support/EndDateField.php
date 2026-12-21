<?php

namespace App\Filament\Support;

use App\Filament\Resources\Rentals\Support\MidtermMath;
use App\Services\RenewalService;
use App\Services\SettingsService;
use Carbon\Carbon;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;

/**
 * Asks for an END DATE instead of a duration dropdown. The number of months is worked out from the two dates
 * and kept in a hidden `duration_months` field, so the services and previews keep working unchanged.
 */
final class EndDateField
{
    public static function make(string $startKey, string $name = 'end_date'): DatePicker
    {
        return DatePicker::make($name)->label('End date')->required()->native(false)->displayFormat('d M Y')->live()
            ->minDate(fn (Get $get) => filled($get($startKey)) ? Carbon::parse($get($startKey))->addDay() : null)
            ->helperText(fn (Get $get) => (filled($get($startKey)) ? 'A 12-month rental starting '.Carbon::parse($get($startKey))->format('d M Y').' ends on '.RenewalService::endFor($get($startKey), 12)->format('d M Y').'. ' : '')
                .'Pick the last day of the rental (whole months, up to '.app(SettingsService::class)->int('max_duration_months').'). If you pick the same date a year later we adjust it to the last day for you.')
            ->rules([fn (Get $get) => function (string $attribute, $value, \Closure $fail) use ($get, $startKey) {
                $m = MidtermMath::months($get($startKey), $value);
                $max = app(SettingsService::class)->int('max_duration_months');
                if (! $m) {
                    $near = filled($get($startKey)) && filled($value) ? max(1, (int) round(Carbon::parse($get($startKey))->startOfDay()->diffInDays(Carbon::parse($value)->startOfDay()) / 30.4375)) : 12;
                    $fail('The rental must cover whole months. '.(filled($get($startKey)) ? 'Nearest valid end date: '.RenewalService::endFor($get($startKey), $near)->format('d M Y').'.' : 'Choose the start date first.'));
                }
                elseif ($m > $max) $fail("The agreement cannot be longer than {$max} months.");
            }])
            ->afterStateUpdated(function (Get $get, Set $set) use ($startKey, $name) {
                // Friendly: the exact anniversary (start + N months) is taken to mean "N months" and moved to the true last day (one day earlier).
                if (filled($get($startKey)) && filled($get($name))) {
                    $s = Carbon::parse($get($startKey))->startOfDay();
                    $e = Carbon::parse($get($name))->startOfDay();
                    $n = (int) round($s->diffInDays($e) / 30.4375);
                    if ($n >= 1 && $s->copy()->addMonthsNoOverflow($n)->equalTo($e)) $set($name, $e->copy()->subDay()->toDateString());
                }
                $set('duration_months', MidtermMath::months($get($startKey), $get($name)) ?? 0);
            });
    }

    public static function hiddenMonths(): Hidden
    {
        return Hidden::make('duration_months')->default(12)->dehydrated();
    }

    /** Call from the start-date field: suggest a 12-month end date when none is set yet, and refresh the month count. */
    public static function suggest(Get $get, Set $set, string $startKey, string $name = 'end_date'): void
    {
        if (blank($get($startKey))) return;
        if (blank($get($name))) $set($name, RenewalService::endFor($get($startKey), 12)->toDateString());
        $set('duration_months', MidtermMath::months($get($startKey), $get($name)) ?? 0);
    }
}
