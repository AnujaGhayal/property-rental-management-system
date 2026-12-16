<?php

namespace App\Filament\Support;

use App\Filament\Resources\Agreements\AgreementResource;
use App\Models\Agreement;
use App\Models\Rental;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Facades\Route;

/** Links to pages that other resources own; guarded so nothing breaks when a route is not registered. */
class Links
{
    public static function rentalUrl(?Rental $rental): ?string
    {
        if (! $rental) return null;
        foreach (['filament.portal.resources.rentals.view', 'filament.portal.resources.rentals.index'] as $name) {
            if (Route::has($name)) return $name === 'filament.portal.resources.rentals.view' ? route($name, ['record' => $rental->id]) : route($name);
        }
        return null;
    }

    public static function agreementUrl(?Agreement $a): ?string
    {
        return $a && auth()->user()?->can('view', $a) ? AgreementResource::getUrl('view', ['record' => $a]) : null;
    }

    public static function anchor(?string $url, string $label): HtmlString
    {
        return new HtmlString($url ? '<a class="text-primary-600 underline" href="'.e($url).'">'.e($label).'</a>' : e($label));
    }
}
