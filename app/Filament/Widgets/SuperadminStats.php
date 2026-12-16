<?php

namespace App\Filament\Widgets;

use App\Enums\ApprovalStatus;
use App\Enums\InstalmentStatus;
use App\Enums\PaymentStatus;
use App\Enums\RentalStatus;
use App\Filament\Support\Viewer;
use App\Models\ApprovalRequest;
use App\Models\Building;
use App\Models\Instalment;
use App\Models\Payment;
use App\Models\Property;
use App\Models\Rental;
use App\Models\Unit;
use App\Models\User;
use App\Support\Money;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class SuperadminStats extends StatsOverviewWidget
{
    protected static ?int $sort = 1;
    protected ?string $heading = 'System overview';
    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool { return Viewer::is('superadmin'); }

    protected function getStats(): array
    {
        $role = fn (string $r) => User::role($r)->count();
        $overdue = Instalment::whereIn('status', [InstalmentStatus::Scheduled->value, InstalmentStatus::PartiallyPaid->value])->whereDate('due_date', '<', today());
        return [
            Stat::make('Users', User::count()),
            Stat::make('Admins', $role('admin')),
            Stat::make('Landlords', $role('landlord')),
            Stat::make('Tenants', $role('tenant')),
            Stat::make('Properties', Property::count()),
            Stat::make('Buildings', Building::count()),
            Stat::make('Units', Unit::count()),
            Stat::make('Active rentals', Rental::where('status', RentalStatus::Active->value)->count())->color('success'),
            Stat::make('Expiring within 30 days', Rental::where('status', RentalStatus::Active->value)->whereBetween('end_date', [today(), today()->addDays(30)])->count())->color('warning'),
            Stat::make('Pending approvals', ApprovalRequest::where('status', ApprovalStatus::Pending->value)->where('expires_at', '>', now())->count())->color('warning'),
            Stat::make('Payments received', Money::format(Payment::where('status', PaymentStatus::Succeeded->value)->sum('amount')))->description('Simulated + manual, succeeded'),
            Stat::make('Overdue instalments', (clone $overdue)->count())->description(Money::format((clone $overdue)->sum('amount') - (clone $overdue)->sum('paid_amount')).' outstanding')->color('danger'),
        ];
    }
}
