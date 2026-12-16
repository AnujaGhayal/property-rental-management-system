<?php

namespace App\Filament\Resources\Payments;

use App\Enums\PaymentStatus;
use App\Filament\Resources\Payments\Pages\ListPayments;
use App\Filament\Support\Viewer;
use App\Models\Payment;
use App\Support\Money;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Summarizers\Summarizer;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class PaymentResource extends Resource
{
    protected static ?string $model = Payment::class;
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedReceiptPercent;
    protected static string|\UnitEnum|null $navigationGroup = 'Payments';
    protected static ?string $navigationLabel = 'Payments';
    protected static ?int $navigationSort = 2;

    public static function canCreate(): bool { return false; }
    public static function canEdit($record): bool { return false; }
    public static function canDelete($record): bool { return false; }

    public static function getEloquentQuery(): Builder
    {
        $u = auth()->user();
        $q = parent::getEloquentQuery();
        return match (true) {
            ! $u => $q->whereRaw('1 = 0'),
            $u->isTenant() => $q->whereHas('rental', fn ($r) => $r->where('tenant_id', $u->id)),
            $u->isLandlord() => $q->whereHas('rental', fn ($r) => $r->where('landlord_id', $u->id)),
            Viewer::can('payments.manage') => $q,
            default => $q->whereRaw('1 = 0'),
        };
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['instalment', 'rental.unit.property', 'rental.unit.building', 'rental.tenant']))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('reference')->searchable()->copyable(),
                TextColumn::make('receipt_number')->label('Receipt no.')->placeholder('—')->searchable(),
                TextColumn::make('rental.unit.full_label')->label('Unit')->wrap(),
                TextColumn::make('rental.tenant.name')->label('Tenant')->visible(fn () => ! Viewer::is('tenant')),
                TextColumn::make('instalment.label')->label('Instalment')->state(fn (Payment $p) => $p->instalment?->label ?: 'Instalment '.$p->instalment?->sequence),
                TextColumn::make('amount')->formatStateUsing(fn ($state) => Money::format($state))
                    ->summarize(Summarizer::make()->label('Succeeded total')->using(fn ($query) => Money::format((clone $query)->reorder()->where('payments.status', 'succeeded')->sum('payments.amount')))),
                TextColumn::make('method')->badge()->formatStateUsing(fn ($state) => ['dummy_card' => 'Dummy card', 'dummy_bank' => 'Dummy bank', 'manual' => 'Manual'][$state] ?? $state),
                TextColumn::make('status')->badge(),
                TextColumn::make('failure_reason')->label('Failure reason')->placeholder('—')->wrap(),
                TextColumn::make('paid_at')->label('Paid')->dateTime('d M Y H:i')->placeholder('—')->sortable(),
                TextColumn::make('created_at')->label('Created')->dateTime('d M Y H:i')->sortable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')->options(PaymentStatus::options()),
                SelectFilter::make('method')->options(['dummy_card' => 'Dummy card', 'dummy_bank' => 'Dummy bank', 'manual' => 'Manual']),
                Filter::make('created')->label('Date range')->schema([DatePicker::make('from')->native(false), DatePicker::make('until')->native(false)])
                    ->query(fn (Builder $query, array $data) => $query->when($data['from'] ?? null, fn ($query, $v) => $query->whereDate('created_at', '>=', $v))->when($data['until'] ?? null, fn ($query, $v) => $query->whereDate('created_at', '<=', $v))),
            ])
            ->recordActions([
                Action::make('receipt')->label('Receipt')->icon('heroicon-o-document-arrow-down')
                    ->visible(fn (Payment $p) => $p->status === PaymentStatus::Succeeded)->url(fn (Payment $p) => route('payments.receipt', $p), true),
            ])
            ->emptyStateHeading('No payments yet');
    }

    public static function getPages(): array
    {
        return ['index' => ListPayments::route('/')];
    }
}
