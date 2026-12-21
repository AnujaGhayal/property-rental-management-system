<?php

namespace App\Filament\Resources\RenewalRequests;

use App\Enums\RentalStatus;
use App\Enums\RequestStatus;
use App\Filament\Resources\RenewalRequests\Pages\CreateRenewalRequest;
use App\Filament\Resources\RenewalRequests\Pages\ListRenewalRequests;
use App\Filament\Resources\RenewalRequests\Pages\ViewRenewalRequest;
use App\Filament\Support\ApprovalActions;
use App\Filament\Support\Links;
use App\Filament\Support\Service;
use App\Filament\Support\Ui;
use App\Filament\Support\Viewer;
use App\Models\Rental;
use App\Models\RenewalRequest;
use App\Models\User;
use App\Services\InstalmentCalculator;
use App\Services\RenewalService;
use App\Services\SettingsService;
use App\Support\Money;
use BackedEnum;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;

class RenewalRequestResource extends Resource
{
    protected static ?string $model = RenewalRequest::class;
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowPath;
    protected static string|\UnitEnum|null $navigationGroup = 'Rentals';
    protected static ?string $navigationLabel = 'Renewal requests';
    protected static ?string $modelLabel = 'renewal request';
    protected static ?int $navigationSort = 3;

    public static function canCreate(): bool { return \App\Filament\Support\OnBehalf::canCreate('renewals.manage'); }
    public static function canEdit($record): bool { return false; }
    public static function canDelete($record): bool { return false; }

    public static function getNavigationBadge(): ?string
    {
        $u = auth()->user();
        if (! $u || ! $u->isLandlord()) return null;
        $n = RenewalRequest::where('landlord_id', $u->id)->where('status', 'submitted')->count();
        return $n ? (string) $n : null;
    }

    public static function getEloquentQuery(): Builder
    {
        $u = auth()->user();
        $q = parent::getEloquentQuery();
        return match (true) {
            ! $u => $q->whereRaw('1 = 0'),
            $u->isTenant() => $q->where('tenant_id', $u->id),
            $u->isLandlord() => $q->where('landlord_id', $u->id),
            Viewer::can('renewals.manage') => $q,
            default => $q->whereRaw('1 = 0'),
        };
    }

    /** Active rentals of the tenant that RenewalService would accept right now. */
    public static function eligibleRentals(User $tenant)
    {
        $window = app(SettingsService::class)->int('renewal_window_days');
        return Rental::with(['unit.property'])->where('tenant_id', $tenant->id)->where('status', RentalStatus::Active->value)
            ->whereDate('end_date', '>=', today())->get()
            ->filter(fn (Rental $r) => $r->daysUntilExpiry() <= $window
                && ! $r->renewalRequests()->whereIn('status', ['submitted', 'info_requested', 'counteroffered', 'accepted'])->exists()
                && ! $r->nextRental()->where('status', '!=', 'cancelled')->exists());
    }

    private static function rentalOf(Get $get): ?Rental
    {
        return $get('rental_id') ? Rental::with(['unit.property'])->where('tenant_id', \App\Filament\Support\OnBehalf::tenantId($get))->find($get('rental_id')) : null;
    }

    private static function monthsBetween($start, $end): int
    {
        return max(1, (int) round(Carbon::parse($start)->diffInDays(Carbon::parse($end)->addDay()) / 30.4375));
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Current rental')->columnSpanFull()->columns(['default' => 1, 'md' => 2])->schema([
                \App\Filament\Support\OnBehalf::tenantSelect(),
                Select::make('rental_id')->label('Rental to renew')->required()->live()
                    ->options(fn (Get $get) => ($tid = \App\Filament\Support\OnBehalf::tenantId($get)) ? static::eligibleRentals(\App\Models\User::findOrFail($tid))->mapWithKeys(fn (Rental $r) => [$r->id => $r->unit->full_label.' (ends '.$r->end_date->format('d M Y').')'])->all() : [])
                    ->helperText(fn () => 'Only active rentals ending within '.app(SettingsService::class)->int('renewal_window_days').' days, with no renewal in progress, can be renewed.')
                    ->afterStateUpdated(function ($state, Get $get, Set $set) {
                        $r = Rental::where('tenant_id', \App\Filament\Support\OnBehalf::tenantId($get))->find($state);
                        if (! $r) return;
                        $set('proposed_start_date', $r->end_date->copy()->addDay()->toDateString());
                        $set('duration_months', 12);
                        $set('end_date', RenewalService::endFor($r->end_date->copy()->addDay(), 12)->toDateString());
                        $set('proposed_annual_rent', (string) $r->annual_rent);
                        $set('proposed_security_deposit', (string) $r->security_deposit);
                        $set('proposed_instalment_count', min(12, (int) $r->instalment_count ?: 1));
                    })->columnSpanFull()->validationMessages(['required' => 'Choose the rental you want to renew.']),
                Html::make(function (Get $get) {
                    $r = static::rentalOf($get);
                    if (! $r) return Ui::note('Select a rental to see its current terms. If the list is empty, none of your rentals is inside the renewal window yet.');
                    $prev = $r->currentAgreement();
                    return Ui::kv([
                        'Unit' => $r->unit->full_label, 'Current term' => $r->start_date->format('d M Y').' → '.$r->end_date->format('d M Y').' ('.$r->duration_months.' months)',
                        'Annual rent' => Money::format($r->annual_rent), 'Security deposit' => Money::format($r->security_deposit),
                        'Payment plan' => InstalmentCalculator::planLabel((int) $r->instalment_count, (int) $r->duration_months), 'Previous agreement' => $prev ? new HtmlString(e($prev->reference.' v'.$prev->version).' '.Links::anchor(Links::agreementUrl($prev), 'open')) : 'None on file',
                    ]);
                })->columnSpanFull(),
            ]),
            Section::make('Proposed renewal')->columnSpanFull()->columns(['default' => 1, 'md' => 2])->schema([
                DatePicker::make('proposed_start_date')->label('Proposed start date')->required()->native(false)->displayFormat('d M Y')->live()
                    ->minDate(fn (Get $get) => ($r = static::rentalOf($get)) ? $r->end_date->copy()->addDay() : today())
                    ->helperText('Defaults to the day after the current agreement ends and must be after it.')
                    ->validationMessages(['after_or_equal' => 'The renewal must start after the current agreement ends.'])
                    ->afterStateUpdated(fn (Get $get, Set $set) => \App\Filament\Support\EndDateField::suggest($get, $set, 'proposed_start_date')),
                \App\Filament\Support\EndDateField::make('proposed_start_date')
                    ->afterStateUpdated(function (Get $get, Set $set) {
                        $m = \App\Filament\Resources\Rentals\Support\MidtermMath::months($get('proposed_start_date'), $get('end_date')) ?? 0;
                        $set('duration_months', $m);
                        if ($m && (int) $get('proposed_instalment_count') > $m) $set('proposed_instalment_count', $m);
                    }),
                \App\Filament\Support\EndDateField::hiddenMonths(),
                TextInput::make('proposed_annual_rent')->label('Proposed annual rent')->numeric()->required()->minValue(1)->step(0.01)->maxValue(9999999999.99)->rule('decimal:0,2')->live(onBlur: true)
                    ->prefix(app(SettingsService::class)->currency()),
                TextInput::make('proposed_security_deposit')->label('Proposed security deposit')->numeric()->required()->minValue(0)->step(0.01)->maxValue(9999999999.99)->rule('decimal:0,2')
                    ->prefix(app(SettingsService::class)->currency())->helperText('A higher deposit than today must be topped up before the renewal starts.'),
                \Filament\Forms\Components\Radio::make('payment_plan')->label('Payment plan')->required()->inline()->live()->default('fixed')
                    ->options(['fixed' => 'Fixed instalments (choose 1–12)', 'monthly' => 'Monthly (one payment every month)'])->columnSpanFull(),
                Select::make('proposed_instalment_count')->label('Number of instalments')->required(fn (Get $get) => $get('payment_plan') !== 'monthly')->visible(fn (Get $get) => $get('payment_plan') !== 'monthly')->live()->default(1)
                    ->options(fn (Get $get) => collect(range(1, 12))->filter(fn ($n) => $n <= max(1, (int) $get('duration_months')))->mapWithKeys(fn ($n) => [$n => $n === 1 ? '1 (pay in full)' : "$n instalments"])->all()),
                Html::make(function (Get $get) {
                    if (! $get('proposed_start_date') || ! (float) $get('proposed_annual_rent') || ($get('payment_plan') !== 'monthly' && ! $get('proposed_instalment_count')) || ! $get('duration_months')) return Ui::note('Fill in the terms to preview the payment schedule.');
                    try {
                        return new HtmlString('<div class="font-medium mb-1">Payment schedule preview (calculated)</div>'.Ui::schedule(app(InstalmentCalculator::class)->generate($get('proposed_start_date'), (int) $get('duration_months'), $get('proposed_annual_rent'), InstalmentCalculator::countFor($get('payment_plan'), (int) $get('duration_months'), (int) $get('proposed_instalment_count')))));
                    } catch (\Throwable) {
                        return Ui::note('These terms are not valid (instalments cannot exceed the number of months).', 'warning');
                    }
                })->columnSpanFull(),
                Textarea::make('message')->label('Message to the landlord')->rows(4)->maxLength(2000)->columnSpanFull(),
            ]),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Request')->columns(['default' => 1, 'md' => 3])->schema([
                TextEntry::make('status')->badge(),
                TextEntry::make('rental.unit.full_label')->label('Unit'),
                TextEntry::make('tenant.name')->label('Tenant')->visible(fn () => ! Viewer::is('tenant')),
                TextEntry::make('rental.annual_rent')->label('Current annual rent')->formatStateUsing(fn ($state) => Money::format($state)),
                TextEntry::make('rental.end_date')->label('Current term ends')->date('d M Y'),
                TextEntry::make('rental.security_deposit')->label('Current deposit')->formatStateUsing(fn ($state) => Money::format($state)),
            ]),
            Section::make('Tenant proposal')->columns(['default' => 1, 'md' => 3])->schema([
                TextEntry::make('proposed_start_date')->label('Start')->date('d M Y'),
                TextEntry::make('proposed_end_date')->label('End')->date('d M Y'),
                TextEntry::make('proposed_instalment_count')->label('Payment plan')->formatStateUsing(fn ($state, $record) => InstalmentCalculator::planLabel((int) $state, (int) $record->duration_months)),
                TextEntry::make('proposed_annual_rent')->label('Annual rent')->formatStateUsing(fn ($state) => Money::format($state)),
                TextEntry::make('proposed_security_deposit')->label('Security deposit')->formatStateUsing(fn ($state) => Money::format($state)),
                TextEntry::make('message')->placeholder('—')->columnSpanFull(),
            ]),
            Section::make('Landlord counter-offer')->visible(fn (RenewalRequest $r) => $r->counter_annual_rent !== null)->columns(['default' => 1, 'md' => 3])->schema([
                TextEntry::make('counter_start_date')->label('Start')->date('d M Y'),
                TextEntry::make('counter_end_date')->label('End')->date('d M Y'),
                TextEntry::make('counter_instalment_count')->label('Instalments'),
                TextEntry::make('counter_annual_rent')->label('Annual rent')->formatStateUsing(fn ($state) => Money::format($state)),
                TextEntry::make('counter_security_deposit')->label('Security deposit')->formatStateUsing(fn ($state) => Money::format($state)),
                TextEntry::make('decision_notes')->label('Note')->placeholder('—')->columnSpanFull(),
            ]),
            Section::make('History')->schema([
                Html::make(function (RenewalRequest $r) {
                    $rows = ['Information request' => $r->info_request, 'Decision notes' => $r->status !== RequestStatus::Counteroffered ? $r->decision_notes : null];
                    $new = $r->newRental;
                    $prev = $r->rental;
                    return Ui::kv(array_filter([
                        'Previous rental' => Links::anchor(Links::rentalUrl($prev), 'Rental #'.$prev->id.' ('.$prev->start_date->format('d M Y').' – '.$prev->end_date->format('d M Y').')'),
                        'Previous agreement' => ($a = $prev->currentAgreement()) ? Links::anchor(Links::agreementUrl($a), $a->reference) : null,
                        'New rental' => $new ? Links::anchor(Links::rentalUrl($new), 'Rental #'.$new->id.' ('.$new->status->getLabel().')') : null,
                        'New agreement' => $new && ($na = $new->currentAgreement()) ? Links::anchor(Links::agreementUrl($na), $na->reference.' — '.$na->status->getLabel()) : null,
                    ] + $rows, fn ($v) => $v !== null && $v !== ''));
                }),
            ]),
        ]);
    }

    public static function counterOfferAction(): Action
    {
        return Action::make('counter')->label('Counter-offer')->icon('heroicon-o-arrows-right-left')->color('warning')
            ->visible(fn (RenewalRequest $r) => Viewer::is('landlord') && $r->landlord_id === auth()->id() && in_array($r->status, [RequestStatus::Submitted, RequestStatus::InfoRequested], true))
            ->modalHeading('Counter-offer different terms')->modalDescription('The tenant can accept (a new rental and agreement are created) or decline.')
            ->fillForm(fn (RenewalRequest $r) => ['start_date' => $r->proposed_start_date->toDateString(), 'end_date' => $r->proposed_end_date->toDateString(),
                'annual_rent' => (string) $r->proposed_annual_rent, 'security_deposit' => (string) $r->proposed_security_deposit, 'instalment_count' => $r->proposed_instalment_count])
            ->schema(fn (RenewalRequest $r) => [
                DatePicker::make('start_date')->label('Start date')->required()->native(false)->live()->minDate($r->rental->end_date->copy()->addDay()),
                \App\Filament\Support\EndDateField::make('start_date'),
                TextInput::make('annual_rent')->label('Annual rent')->numeric()->required()->minValue(1)->step(0.01)->maxValue(9999999999.99)->rule('decimal:0,2')->prefix(app(SettingsService::class)->currency()),
                TextInput::make('security_deposit')->label('Security deposit')->numeric()->required()->minValue(0)->step(0.01)->maxValue(9999999999.99)->rule('decimal:0,2')->prefix(app(SettingsService::class)->currency()),
                TextInput::make('instalment_count')->label('Instalments')->numeric()->integer()->required()->minValue(1)->maxValue(36)->helperText('1–12 payments, or equal to the number of months for monthly payments. Cannot exceed the duration in months.'),
                Textarea::make('note')->label('Note to the tenant')->rows(3)->maxLength(2000),
            ])
            ->action(fn (RenewalRequest $r, array $data) => Service::run(fn () => app(RenewalService::class)->counterOffer($r, auth()->user(),
                ['start_date' => $data['start_date'], 'duration_months' => \App\Filament\Resources\Rentals\Support\MidtermMath::months($data['start_date'], $data['end_date']) ?? 0, 'annual_rent' => $data['annual_rent'], 'security_deposit' => $data['security_deposit'], 'instalment_count' => $data['instalment_count']],
                $data['note'] ?? null), 'Counter-offer sent'));
    }

    private static function tenantOwns(RenewalRequest $r): bool { return Viewer::is('tenant') && $r->tenant_id === auth()->id(); }

    public static function acceptCounterAction(): Action
    {
        return Action::make('accept_counter')->label('Accept counter-offer')->icon('heroicon-o-check-circle')->color('success')
            ->visible(fn (RenewalRequest $r) => static::tenantOwns($r) && $r->status === RequestStatus::Counteroffered)
            ->requiresConfirmation()->modalHeading('Accept the counter-offer?')
            ->modalDescription(fn (RenewalRequest $r) => 'A new rental at '.Money::format($r->counter_annual_rent).' per year from '.$r->counter_start_date?->format('d M Y').' will be created and the new agreement sent for signature.')
            ->action(fn (RenewalRequest $r) => Service::run(fn () => app(RenewalService::class)->respondToCounter($r, auth()->user(), true), 'Counter-offer accepted — please sign the new agreement'));
    }

    public static function declineCounterAction(): Action
    {
        return Action::make('decline_counter')->label('Decline counter-offer')->icon('heroicon-o-x-circle')->color('danger')
            ->visible(fn (RenewalRequest $r) => static::tenantOwns($r) && $r->status === RequestStatus::Counteroffered)
            ->requiresConfirmation()->modalHeading('Decline the counter-offer?')->modalDescription('The renewal request will be closed.')
            ->action(fn (RenewalRequest $r) => Service::run(fn () => app(RenewalService::class)->respondToCounter($r, auth()->user(), false), 'Counter-offer declined'));
    }

    public static function respondAction(): Action
    {
        return Action::make('respond')->label('Respond to information request')->icon('heroicon-o-chat-bubble-left-right')->color('warning')
            ->visible(fn (RenewalRequest $r) => static::tenantOwns($r) && $r->status === RequestStatus::InfoRequested)
            ->schema(fn (RenewalRequest $r) => [
                Html::make(Ui::note('The landlord asked: '.$r->info_request)),
                Textarea::make('response')->label('Your response')->required()->minLength(5)->maxLength(2000)->rows(4),
            ])
            ->action(fn (RenewalRequest $r, array $data) => Service::run(fn () => app(RenewalService::class)->respond($r, auth()->user(), $data['response']), 'Response sent'));
    }

    public static function actions(): array
    {
        return [ApprovalActions::review(), static::counterOfferAction(), static::acceptCounterAction(), static::declineCounterAction(), static::respondAction(), ApprovalActions::intervene()];
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['rental.unit.property', 'tenant']))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('id')->label('#')->sortable(),
                TextColumn::make('rental.unit.full_label')->label('Unit')->wrap(),
                TextColumn::make('tenant.name')->label('Tenant')->visible(fn () => ! Viewer::is('tenant')),
                TextColumn::make('proposed_start_date')->label('Proposed start')->date('d M Y')->sortable(),
                TextColumn::make('proposed_annual_rent')->label('Proposed rent')->formatStateUsing(fn ($state) => Money::format($state)),
                TextColumn::make('status')->badge()->sortable()
                    ->state(fn (RenewalRequest $record) => \App\Filament\Support\StatusFilters::requestLabel($record->status))
                    ->color(fn (RenewalRequest $record) => $record->status->getColor()),
                TextColumn::make('created_at')->label('Submitted')->dateTime('d M Y')->sortable(),
            ])
            ->filters([SelectFilter::make('status')->label('Status')
                ->options(fn () => \App\Filament\Support\StatusFilters::requestOptions(static::getEloquentQuery()))
                ->query(fn (Builder $query, array $data) => filled($data['value'] ?? null)
                    ? \App\Filament\Support\StatusFilters::filterRequest($query, $data['value'])
                    : $query)])
            ->recordActions([ViewAction::make(), ...static::actions()])
            ->emptyStateHeading('No renewal requests');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListRenewalRequests::route('/'),
            'create' => CreateRenewalRequest::route('/create'),
            'view' => ViewRenewalRequest::route('/{record}'),
        ];
    }
}
