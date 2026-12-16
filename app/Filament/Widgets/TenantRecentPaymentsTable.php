<?php

namespace App\Filament\Widgets;

use App\Filament\Support\Viewer;
use App\Models\Payment;
use App\Support\Money;
use Filament\Actions\Action;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

class TenantRecentPaymentsTable extends TableWidget
{
    protected static ?int $sort = 3;
    protected int|string|array $columnSpan = ['default' => 'full', 'xl' => 2];

    public static function canView(): bool { return Viewer::is('tenant'); }

    public function table(Table $table): Table
    {
        return $table
            ->heading('Recent payments')
            ->query(fn () => Payment::query()->with('instalment')->whereHas('rental', fn ($r) => $r->where('tenant_id', auth()->id()))->latest('id'))
            ->columns([
                TextColumn::make('reference'),
                TextColumn::make('amount')->formatStateUsing(fn ($state) => Money::format($state)),
                TextColumn::make('status')->badge(),
                TextColumn::make('paid_at')->label('Paid')->dateTime('d M Y')->placeholder('—'),
            ])
            ->recordActions([
                Action::make('receipt')->label('Receipt')->icon('heroicon-o-document-arrow-down')
                    ->visible(fn (Payment $p) => $p->status->value === 'succeeded')->url(fn (Payment $p) => route('payments.receipt', $p), true),
            ])
            ->emptyStateHeading('No payments yet')
            ->paginated(false)->defaultPaginationPageOption(5);
    }
}
