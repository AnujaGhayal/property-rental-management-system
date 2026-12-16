<?php

namespace App\Filament\Widgets;

use App\Enums\InstalmentStatus;
use App\Enums\RentalStatus;
use App\Filament\Support\Viewer;
use App\Models\Agreement;
use App\Models\Instalment;
use App\Models\MidTermRequest;
use App\Models\NotificationLog;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\RenewalRequest;
use App\Support\Money;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class TenantStats extends StatsOverviewWidget
{
    protected static ?int $sort = 1;
    protected ?string $heading = 'My tenancy';
    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool { return Viewer::is('tenant'); }

    protected function getStats(): array
    {
        $me = auth()->id();
        $rental = Rental::where('tenant_id', $me)->where('status', RentalStatus::Active->value)->with('unit.property')->orderBy('end_date')->first();
        $agreement = $rental?->currentAgreement();
        $due = Instalment::whereHas('rental', fn ($r) => $r->where('tenant_id', $me))->whereIn('status', [InstalmentStatus::Scheduled->value, InstalmentStatus::PartiallyPaid->value]);
        $next = (clone $due)->orderBy('due_date')->first();
        $open = ['submitted', 'info_requested', 'counteroffered'];

        return [
            Stat::make('My rental', $rental?->unit?->full_label ?? 'No active rental')->description($rental ? 'Until '.$rental->end_date->format('d M Y') : null),
            Stat::make('My agreement', $agreement ? $agreement->status->getLabel() : '—')->description($agreement?->reference),
            Stat::make('Instalments due', (clone $due)->count())->color('warning'),
            Stat::make('Next due amount', $next ? Money::format($next->outstanding) : '—')->description($next ? 'Due '.$next->due_date->format('d M Y') : null)
                ->color($next && $next->due_date->lt(today()) ? 'danger' : 'info'),
            Stat::make('Pending applications', RentalApplication::where('tenant_id', $me)->whereIn('status', RentalApplication::OPEN)->count()),
            Stat::make('Pending renewals', RenewalRequest::where('tenant_id', $me)->whereIn('status', $open)->count()),
            Stat::make('Pending requests', MidTermRequest::where('tenant_id', $me)->whereIn('status', ['submitted', 'info_requested'])->count()),
            Stat::make('Unread notifications', NotificationLog::where('user_id', $me)->where('channel', 'in_app')->whereNull('read_at')->count()),
        ];
    }
}
