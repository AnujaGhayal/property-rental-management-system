<?php

namespace App\Filament\Widgets;

use App\Enums\PaymentStatus;
use App\Enums\RentalStatus;
use App\Enums\UnitStatus;
use App\Filament\Support\Viewer;
use App\Models\Agreement;
use App\Models\Building;
use App\Models\MidTermRequest;
use App\Models\Payment;
use App\Models\Property;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\RenewalRequest;
use App\Models\Unit;
use App\Support\Money;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class LandlordStats extends StatsOverviewWidget
{
    protected static ?int $sort = 1;
    protected ?string $heading = 'My portfolio';
    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool { return Viewer::is('landlord'); }

    protected function getStats(): array
    {
        $me = auth()->id();
        $units = Unit::whereHas('property', fn ($p) => $p->where('owner_id', $me));
        $total = (clone $units)->count();
        $occupied = (clone $units)->where('status', UnitStatus::Occupied->value)->count();
        $rentals = Rental::where('landlord_id', $me);
        $pendingStatuses = ['submitted', 'info_requested'];

        return [
            Stat::make('My properties', Property::where('owner_id', $me)->count()),
            Stat::make('Buildings', Building::whereHas('property', fn ($p) => $p->where('owner_id', $me))->count()),
            Stat::make('Units', $total),
            Stat::make('Occupancy', ($total ? round($occupied / $total * 100) : 0).'%')->description("$occupied of $total units occupied")->color('success'),
            Stat::make('New Rental applications', RentalApplication::where('landlord_id', $me)->where('status', 'submitted')->count())->description('awaiting your decision')->color('warning'),
            Stat::make('Renewal requests', RenewalRequest::where('landlord_id', $me)->whereIn('status', $pendingStatuses)->count())->description('awaiting your decision')->color('warning'),
            Stat::make('Mid-term Requests', MidTermRequest::where('landlord_id', $me)->whereIn('status', $pendingStatuses)->count())->description('awaiting your decision')->color('warning'),
            Stat::make('My tenants', (clone $rentals)->where('status', RentalStatus::Active->value)->distinct('tenant_id')->count('tenant_id')),
            Stat::make('Agreements', Agreement::whereHas('rental', fn ($r) => $r->where('landlord_id', $me))->count()),
            Stat::make('Payments received', Money::format(Payment::whereHas('rental', fn ($r) => $r->where('landlord_id', $me))->where('status', PaymentStatus::Succeeded->value)->sum('amount'))),
        ];
    }
}
