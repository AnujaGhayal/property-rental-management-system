<?php

namespace App\Filament\Widgets;

use App\Enums\RentalStatus;
use App\Filament\Support\Viewer;
use App\Models\Rental;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

/** Upcoming agreement expirations, strictly scoped to the viewer (landlord: own rentals, tenant: own rentals). */
class UpcomingExpirationsTable extends TableWidget
{
    protected static ?int $sort = 4;
    protected int|string|array $columnSpan = ['default' => 'full', 'xl' => 2];

    public static function canView(): bool { return Viewer::is('landlord') || Viewer::is('tenant'); }

    public function table(Table $table): Table
    {
        return $table
            ->heading('Upcoming expirations (next 90 days)')
            ->query(fn () => Rental::query()->with(['unit.property', 'tenant'])->visibleTo(auth()->user())
                ->where('status', RentalStatus::Active->value)->whereBetween('end_date', [today(), today()->addDays(90)])->orderBy('end_date'))
            ->columns([
                TextColumn::make('unit.full_label')->label('Unit')->wrap(),
                TextColumn::make('tenant.name')->label('Tenant')->visible(fn () => Viewer::is('landlord')),
                TextColumn::make('end_date')->label('Ends')->date('d M Y')->sortable(),
                TextColumn::make('days')->label('Days left')->state(fn (Rental $r) => $r->daysUntilExpiry())->badge()
                    ->color(fn ($state) => $state <= 30 ? 'danger' : 'warning'),
            ])
            ->emptyStateHeading('No agreements expire soon')
            ->paginated(false);
    }
}
