<?php

namespace App\Filament\Resources\Instalments;

use App\Enums\InstalmentStatus;
use App\Filament\Resources\Instalments\Pages\ListInstalments;
use App\Filament\Support\Service;
use App\Filament\Support\Ui;
use App\Filament\Support\Viewer;
use App\Models\Instalment;
use App\Models\Rental;
use App\Services\PaymentService;
use App\Support\Money;
use BackedEnum;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Html;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Summarizers\Summarizer;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

class InstalmentResource extends Resource
{
    protected static ?string $model = Instalment::class;
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;
    protected static string|\UnitEnum|null $navigationGroup = 'Payments';
    protected static ?string $navigationLabel = 'Instalments';
    protected static ?string $modelLabel = 'instalment';
    protected static ?int $navigationSort = 1;

    public static function canCreate(): bool { return false; }
    public static function canEdit($record): bool { return false; }
    public static function canDelete($record): bool { return false; }

    public const UNPAID = ['scheduled', 'partially_paid'];

    public static function getNavigationBadge(): ?string
    {
        $u = auth()->user();
        if (! $u || ! $u->isTenant()) return null;
        $n = static::getEloquentQuery()->whereIn('status', self::UNPAID)->whereDate('due_date', '<', today())->count();
        return $n ? (string) $n : null;
    }

    public static function getNavigationBadgeColor(): string|array|null { return 'danger'; }
    public static function getNavigationBadgeTooltip(): ?string { return 'Overdue instalments'; }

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

    public static function payNowAction(): Action
    {
        return Action::make('pay')->label('Pay now')->icon('heroicon-o-credit-card')->color('success')
            ->visible(fn (Instalment $i) => (bool) auth()->user()?->can('pay', $i))
            ->modalHeading('Pay now (simulation)')->modalWidth('lg')->modalSubmitActionLabel('Simulate payment')
            ->schema(fn (Instalment $i) => [
                Html::make(Ui::note('This is a SIMULATION. No real money moves and you must NOT enter any card or bank details — none are asked for. Choose how the simulated payment should end to test the flow. Amount: '.Money::format($i->outstanding).' ('.$i->label.').', 'warning')),
                Hidden::make('idempotency_key')->default(fn () => (string) Str::uuid()),
                Select::make('method')->label('Payment method')->required()->default('dummy_card')->options(['dummy_card' => 'Dummy card (simulated)', 'dummy_bank' => 'Dummy bank transfer (simulated)']),
                Radio::make('outcome')->label('Simulate outcome')->required()->default('success')
                    ->options(['success' => 'Success'] + array_map(fn ($m) => ucfirst(str_replace('Simulated: ', '', $m)), PaymentService::FAILURES)),
                Checkbox::make('confirm')->label('I understand this is a simulated payment and no real money will be charged.')->accepted()->dehydrated(false),
            ])
            ->action(function (Instalment $i, array $data) {
                $payment = Service::run(fn () => app(PaymentService::class)->payNow($i, auth()->user(), $data['outcome'], $data['method'], auth()->id().'-'.$data['idempotency_key']));
                if (! $payment || $payment === true) return;
                if ($payment->status->value === 'succeeded') {
                    Notification::make()->success()->title('Payment successful (simulated)')->body('Receipt '.$payment->receipt_number.'. No real money was charged.')
                        ->actions([Action::make('receipt')->label('Download receipt')->url(route('payments.receipt', $payment), true)->button()])->persistent()->send();
                } else {
                    Notification::make()->danger()->title('Payment failed (simulated)')->body(($payment->failure_reason ?: 'The payment failed.').' The instalment is still due; you can try again.')->persistent()->send();
                }
            });
    }

    public static function recordManualAction(): Action
    {
        return Action::make('record_manual')->label('Record offline payment')->icon('heroicon-o-plus-circle')->color('primary')
            ->visible(fn (Instalment $i) => Viewer::can('payments.manage') && $i->isPayable())
            ->modalHeading('Record an offline payment')->modalDescription('For cash, bank transfer or cheque received outside the system. A receipt is issued, the tenant is notified, and it is audited.')
            ->schema(fn (Instalment $i) => [
                TextInput::make('amount')->label('Amount received')->numeric()->required()->minValue(0.01)->maxValue((float) $i->outstanding)->step(0.01)->default($i->outstanding)
                    ->prefix(app(\App\Services\SettingsService::class)->currency())->helperText('At most the outstanding '.Money::format($i->outstanding).'.'),
                Select::make('offline_method')->label('How was it paid?')->required()->native(false)->options(['cash' => 'Cash', 'bank_transfer' => 'Bank transfer', 'cheque' => 'Cheque'])->default('bank_transfer'),
                DatePicker::make('paid_at')->label('Date received')->required()->native(false)->default(today())->maxDate(today()),
                Textarea::make('reason')->label('Reason / reference')->required()->minLength(5)->maxLength(1000)->rows(3),
                Checkbox::make('confirm')->label('I confirm this payment was actually received.')->accepted()->dehydrated(false),
            ])
            ->action(fn (Instalment $i, array $data) => Service::run(fn () => app(PaymentService::class)->recordManual($i, auth()->user(), (string) $data['amount'], '['.ucfirst(str_replace('_', ' ', $data['offline_method'] ?? 'offline')).'] '.$data['reason'], Carbon::parse($data['paid_at'])), 'Payment recorded'));
    }

    public static function changeStatusAction(): Action
    {
        return Action::make('set_status')->label('Change status')->icon('heroicon-o-arrow-path')->color('gray')
            ->visible(fn (Instalment $i) => Viewer::can('payments.manage') && $i->status !== InstalmentStatus::Paid)
            ->modalHeading('Waive, cancel or reopen this instalment')->requiresConfirmation()
            ->schema([
                Select::make('status')->label('New status')->required()->options(['waived' => 'Waive (no payment needed)', 'cancelled' => 'Cancel', 'scheduled' => 'Reopen (back to scheduled)']),
                Textarea::make('reason')->label('Reason')->required()->minLength(5)->maxLength(1000)->rows(3),
            ])
            ->action(fn (Instalment $i, array $data) => Service::run(fn () => app(PaymentService::class)->setInstalmentStatus($i, auth()->user(), InstalmentStatus::from($data['status']), $data['reason']), 'Instalment updated'));
    }

    public static function table(Table $table): Table
    {
        $outstandingExpr = "CASE WHEN status IN ('scheduled','partially_paid') THEN amount - paid_amount ELSE 0 END";
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['rental.unit.property', 'rental.unit.building', 'rental.tenant'])
                ->orderByRaw("CASE WHEN status IN ('paid','waived','cancelled') THEN 1 ELSE 0 END")->orderBy('due_date')->orderBy('sequence'))
            ->defaultSort(fn () => null)
            ->columns([
                TextColumn::make('rental.unit.full_label')->label('Unit')->wrap(),
                TextColumn::make('rental.tenant.name')->label('Tenant')->visible(fn () => ! Viewer::is('tenant')),
                TextColumn::make('label')->label('Instalment')->state(fn (Instalment $i) => $i->label ?: 'Instalment '.$i->sequence),
                TextColumn::make('due_date')->label('Due')->date('d M Y')->sortable(),
                TextColumn::make('amount')->formatStateUsing(fn ($state) => Money::format($state)),
                TextColumn::make('paid_amount')->label('Paid')->formatStateUsing(fn ($state) => Money::format($state)),
                TextColumn::make('outstanding')->label('Outstanding')->state(fn (Instalment $i) => Money::format($i->outstanding))
                    ->summarize(Summarizer::make()->label('Total outstanding')->using(fn ($query) => Money::format((clone $query)->reorder()->selectRaw("COALESCE(SUM($outstandingExpr),0) as t")->value('t')))),
                TextColumn::make('display_status')->label('Status')->badge()->state(fn (Instalment $i) => $i->display_status),
            ])
            ->filters([
                SelectFilter::make('status')->options(InstalmentStatus::options())->query(function (Builder $query, array $data) {
                    $v = $data['value'] ?? null;
                    if (! $v) return $query;
                    return $v === 'overdue' ? $query->whereIn('status', self::UNPAID)->whereDate('due_date', '<', today()) : $query->where('status', $v);
                }),
                Filter::make('overdue')->label('Overdue only')->toggle()->query(fn (Builder $query) => $query->whereIn('status', self::UNPAID)->whereDate('due_date', '<', today())),
                SelectFilter::make('rental_id')->label('Rental')->visible(fn () => Viewer::is('staff'))->searchable()
                    ->getSearchResultsUsing(fn (string $search) => Rental::with('unit.property')->whereHas('unit.property', fn ($p) => $p->where('name', 'like', "%$search%"))->limit(30)->get()->mapWithKeys(fn ($r) => [$r->id => '#'.$r->id.' '.$r->unit->full_label])->all())
                    ->getOptionLabelUsing(fn ($value) => ($r = Rental::with('unit.property')->find($value)) ? '#'.$r->id.' '.$r->unit->full_label : $value),
                Filter::make('due_between')->label('Due date range')->schema([DatePicker::make('from')->label('Due from')->native(false), DatePicker::make('until')->label('Due until')->native(false)])
                    ->query(fn (Builder $query, array $data) => $query->when($data['from'] ?? null, fn ($query, $v) => $query->whereDate('due_date', '>=', $v))->when($data['until'] ?? null, fn ($query, $v) => $query->whereDate('due_date', '<=', $v))),
            ])
            ->recordActions([static::payNowAction(), static::recordManualAction(), static::changeStatusAction()])
            ->emptyStateHeading('No instalments');
    }

    public static function getPages(): array
    {
        return ['index' => ListInstalments::route('/')];
    }
}
