<?php

namespace App\Filament\Resources\MidTermRequests;

use App\Enums\MidTermRequestType as T;
use App\Enums\RentalStatus;
use App\Enums\RequestStatus;
use App\Filament\Resources\MidTermRequests\Pages\CreateMidTermRequest;
use App\Filament\Resources\MidTermRequests\Pages\ListMidTermRequests;
use App\Filament\Resources\MidTermRequests\Pages\ViewMidTermRequest;
use App\Filament\Support\ApprovalActions;
use App\Filament\Support\Links;
use App\Filament\Support\Service;
use App\Filament\Support\Ui;
use App\Filament\Support\Viewer;
use App\Models\MidTermRequest;
use App\Models\Rental;
use App\Services\MidTermRequestService;
use App\Services\SettingsService;
use App\Support\Money;
use BackedEnum;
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

class MidTermRequestResource extends Resource
{
    protected static ?string $model = MidTermRequest::class;
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedAdjustmentsHorizontal;
    protected static string|\UnitEnum|null $navigationGroup = 'Rentals';
    protected static ?string $navigationLabel = 'Mid-term Requests';
    protected static ?string $modelLabel = 'mid-term request';
    protected static ?string $pluralModelLabel = 'Mid-term Requests';
    protected static ?int $navigationSort = 4;

    public const RELATIONSHIPS = ['spouse' => 'Spouse', 'child' => 'Child', 'parent' => 'Parent', 'sibling' => 'Sibling', 'relative' => 'Other relative', 'friend' => 'Friend', 'colleague' => 'Colleague', 'other' => 'Other'];

    public static function canCreate(): bool { return \App\Filament\Support\OnBehalf::canCreate('midterm-requests.manage'); }
    public static function canEdit($record): bool { return false; }
    public static function canDelete($record): bool { return false; }

    public static function getNavigationBadge(): ?string
    {
        $u = auth()->user();
        if (! $u || ! $u->isLandlord()) return null;
        $n = MidTermRequest::where('landlord_id', $u->id)->where('status', 'submitted')->count();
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
            Viewer::can('midterm-requests.manage') => $q,
            default => $q->whereRaw('1 = 0'),
        };
    }

    /** Own ACTIVE, non-expired rentals. */
    public static function eligibleRentals(?int $tenantId = null)
    {
        return Rental::with(['unit.property'])->where('tenant_id', $tenantId ?? auth()->id())->where('status', RentalStatus::Active->value)
            ->whereDate('end_date', '>=', today())->get();
    }

    /** Match whatever the tenant typed to one of their own rentals; with no match, fall back to their current rental. */
    public static function matchRental(?int $tenantId, ?string $text): ?Rental
    {
        if (! $tenantId) return null;
        $all = Rental::with(['unit.property'])->where('tenant_id', $tenantId)->orderByDesc('end_date')->get();
        $current = $all->first(fn (Rental $r) => $r->status === RentalStatus::Active && ! today()->lt($r->start_date) && ! today()->gt($r->end_date))
            ?? $all->first(fn (Rental $r) => $r->status === RentalStatus::Active) ?? $all->first();
        $text = mb_strtolower(trim((string) $text));
        if ($text === '') return $current;
        return $all->first(fn (Rental $r) => str_contains(mb_strtolower($r->unit->full_label), $text) || str_contains($text, mb_strtolower($r->unit->full_label))) ?? $current;
    }

    private static function rentalOf(Get $get): ?Rental
    {
        return static::matchRental(\App\Filament\Support\OnBehalf::tenantId($get), $get('rental_name'));
    }

    public static function form(Schema $schema): Schema
    {
        $isType = fn (string ...$types) => fn (Get $get) => in_array($get('type'), $types, true);
        $cur = app(SettingsService::class)->currency();

        return $schema->components([
            Section::make('Rental')->description('Choose the active rental whose remaining payment schedule you want to change.')
                ->columnSpanFull()->columns(['default' => 1, 'md' => 2])->schema([
                \App\Filament\Support\OnBehalf::tenantSelect()->columnSpanFull(),
                \Filament\Forms\Components\TextInput::make('rental_name')->label('Property or unit')->required()->maxLength(160)->live(onBlur: true)
                    ->placeholder('Enter your property or unit name')->helperText('We’ll match this to your active rental. If there is no exact match, your current rental will be selected.')
                    ->validationMessages(['required' => 'Type the rental this request is about.']),
                \Filament\Forms\Components\Hidden::make('type')->default('change_payment_plan')->dehydrated(),   // the only request tenants raise now: about the payments
                DatePicker::make('effective_date')->label('Change effective from')->native(false)->required()->live()->minDate(today())
                    ->helperText('Choose when the new payment schedule should begin.'),
                DatePicker::make('payload.end_date')->label('Pay the balance by')->native(false)->visible($isType('change_payment_plan'))->required($isType('change_payment_plan'))->afterOrEqual('effective_date')
                    ->helperText('Must be on or before your current agreement end date.'),
            ]),
            Section::make('Add an occupant')->visible($isType('add_occupant'))->columns(['default' => 1, 'md' => 2])->schema([
                TextInput::make('payload.full_name')->label('Full name')->maxLength(160)->rule(new \App\Rules\PersonName)->required($isType('add_occupant')),
                Select::make('payload.relationship')->label('Relationship to you')->options(self::RELATIONSHIPS)->required($isType('add_occupant')),
                DatePicker::make('payload.date_of_birth')->label('Date of birth')->native(false)->maxDate(today()),
                TextInput::make('payload.nationality')->label('Nationality')->maxLength(80),
                TextInput::make('payload.id_number')->label('ID / passport number')->maxLength(60),
                TextInput::make('payload.phone')->label('Phone')->tel()->maxLength(32)->rule(new \App\Rules\InternationalPhone),
                TextInput::make('payload.email')->label('E-mail')->email()->maxLength(190),
            ]),
            Section::make('Remove an occupant')->visible($isType('remove_occupant'))->schema([
                Select::make('payload.occupant_id')->label('Occupant to remove')->required($isType('remove_occupant'))
                    ->options(fn (Get $get) => ($r = static::rentalOf($get)) ? $r->occupants()->whereNull('moved_out_on')->get()->mapWithKeys(fn ($o) => [$o->id => $o->full_name.' ('.$o->relationship.')'])->all() : [])
                    ->helperText('Current occupants registered on this rental.'),
            ]),
            Section::make('Change the rent')->visible($isType('change_rent'))->columns(['default' => 1, 'md' => 2])->schema([
                Html::make(fn (Get $get) => ($r = static::rentalOf($get)) ? Ui::kv(['Current annual rent' => Money::format($r->annual_rent)]) : Ui::note('Select a rental first.')),
                TextInput::make('payload.new_annual_rent')->label('Proposed annual rent')->numeric()->minValue(1)->step(0.01)->maxValue(9999999999.99)->rule('decimal:0,2')->prefix($cur)->required($isType('change_rent'))
                    ->helperText('Must differ from the current rent. The landlord decides; an accepted change is recorded in an amendment agreement.'),
            ]),
            Section::make('Payment plan')->description('Review your remaining balance and choose how you would like to pay it.')
                ->visible($isType('change_payment_plan'))->columnSpanFull()->columns(['default' => 1, 'md' => 2])->schema([
                \Filament\Forms\Components\Placeholder::make('paid_so_far')->label('Amount paid so far')
                    ->content(fn (Get $get) => ($r = static::rentalOf($get)) ? \App\Support\Money::format($r->instalments()->sum('paid_amount'), $r->currency ?? null) : 'Select a rental first'),
                \Filament\Forms\Components\Placeholder::make('remaining_balance')->label('Remaining amount')
                    ->content(fn (Get $get) => ($r = static::rentalOf($get)) ? \App\Support\Money::format($r->instalments()->get()->sum(fn ($i) => (float) $i->outstanding), $r->currency ?? null) : 'Select a rental first'),
                \Filament\Forms\Components\Placeholder::make('monthwise')->label('Month-wise payments')->columnSpanFull()
                    ->content(function (Get $get) {
                        if (! ($r = static::rentalOf($get))) return 'Select a rental first';
                        $rows = $r->instalments()->get()->map(function ($i) {
                            $paid = (float) $i->paid_amount; $out = (float) $i->outstanding;
                            $state = $out <= 0 ? 'Paid' : ($paid > 0 ? 'Part paid' : ucfirst(str_replace('_', ' ', $i->display_status->value)));
                            $text = $out <= 0 ? \App\Support\Money::format($i->amount) : ($paid > 0 ? \App\Support\Money::format($paid).' paid, '.\App\Support\Money::format($out).' remaining' : \App\Support\Money::format($out).' remaining');
                            return '<div style="display:flex;justify-content:space-between;gap:12px;padding:4px 0;border-bottom:1px solid #e5e7eb"><span>'.e(($i->period_start ?? $i->due_date)->format('F Y')).' — <strong>'.e($state).'</strong></span><span>'.e($text).'</span></div>';
                        })->implode('');
                        return new \Illuminate\Support\HtmlString($rows ?: 'No instalments yet.');
                    }),
                \Filament\Forms\Components\Radio::make('payment_plan')->label('Requested payment schedule')->required($isType('change_payment_plan'))->inline()->live()->default('monthly')
                    ->options(['fixed' => 'Fixed instalments', 'monthly' => 'Monthly payments'])->columnSpanFull(),
                Select::make('payload.new_instalment_count')->label('Number of instalments')->visible(fn (Get $get) => $get('payment_plan') === 'fixed')->required(fn (Get $get) => $get('payment_plan') === 'fixed')
                    ->options(collect(range(1, 12))->mapWithKeys(fn ($n) => [$n => $n === 1 ? '1 (pay in full)' : "$n instalments"])->all())
                    ->helperText('Choose how many payments you want to split the remaining balance into.'),
            ]),
            Section::make('Early termination')->visible($isType('early_termination'))->schema([
                Html::make(Ui::note('Early termination is handled separately from normal expiry. The landlord must accept it, an amendment agreement is signed, and unpaid amounts or deposit deductions may apply. Your preferred last day is the effective date above.', 'warning')),
                Textarea::make('payload.reason')->label('Reason for ending the tenancy early')->rows(4)->maxLength(2000)->required($isType('early_termination')),
            ]),
            Section::make('Requested change')->visible($isType('change_terms', 'other'))->schema([
                Textarea::make('payload.terms_text')->label('Describe the change you are requesting')->rows(4)->maxLength(4000)->required($isType('change_terms', 'other')),
            ]),
            Section::make('Message to the landlord')->columnSpanFull()->schema([
                Textarea::make('details')->label('Message')->placeholder('Add an optional note about your request')->maxLength(4000)->rows(4),
            ]),
        ]);
    }

    public static function describePayload(MidTermRequest $r): array
    {
        $p = $r->payload ?? [];
        $labels = ['full_name' => 'Full name', 'relationship' => 'Relationship', 'date_of_birth' => 'Date of birth', 'nationality' => 'Nationality', 'id_number' => 'ID number', 'phone' => 'Phone', 'email' => 'E-mail',
            'occupant_id' => 'Occupant', 'new_annual_rent' => 'Proposed annual rent', 'new_instalment_count' => 'How the balance is paid', 'end_date' => 'End date', 'reason' => 'Reason', 'terms_text' => 'Requested change'];
        $out = [];
        foreach ($p as $k => $v) {
            if ($v === null || $v === '') continue;
            if ($k === 'new_annual_rent') $v = Money::format($v);
            if ($k === 'occupant_id') $v = ($o = $r->rental->occupants()->withTrashed()->find($v)) ? $o->full_name : '#'.$v;
            $out[$labels[$k] ?? $k] = $v;
        }
        return $out;
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Request')->columns(['default' => 1, 'md' => 3])->schema([
                TextEntry::make('status')->badge(),
                TextEntry::make('type')->badge(),
                TextEntry::make('title'),
                TextEntry::make('rental.unit.full_label')->label('Unit'),
                TextEntry::make('tenant.name')->label('Tenant')->visible(fn () => ! Viewer::is('tenant')),
                TextEntry::make('effective_date')->label('Start date')->date('d M Y'),
                TextEntry::make('details')->columnSpanFull(),
            ]),
            Section::make('Request data')->schema([
                Html::make(fn (MidTermRequest $r) => Ui::kv(static::describePayload($r) ?: ['—' => 'No additional data'])),
            ]),
            Section::make('Outcome')->schema([
                Html::make(function (MidTermRequest $r) {
                    $a = $r->amendmentAgreement;
                    return Ui::kv(array_filter([
                        'Landlord question' => $r->info_request, 'Decision notes' => $r->decision_notes,
                        'Amendment agreement' => $a ? Links::anchor(Links::agreementUrl($a), $a->reference.' — '.$a->status->getLabel()) : null,
                    ], fn ($v) => $v !== null && $v !== '') ?: ['Outcome' => 'Awaiting a decision']);
                }),
                Html::make(fn (MidTermRequest $r) => Ui::attachments($r)),
            ]),
        ]);
    }

    public static function respondAction(): Action
    {
        return Action::make('respond')->label('Respond to information request')->icon('heroicon-o-chat-bubble-left-right')->color('warning')
            ->visible(fn (MidTermRequest $r) => Viewer::is('tenant') && $r->tenant_id === auth()->id() && $r->status === RequestStatus::InfoRequested)
            ->schema(fn (MidTermRequest $r) => [
                Html::make(Ui::note('The landlord asked: '.$r->info_request)),
                Textarea::make('response')->label('Your response')->required()->minLength(5)->maxLength(2000)->rows(4),
            ])
            ->action(fn (MidTermRequest $r, array $data) => Service::run(fn () => app(MidTermRequestService::class)->respond($r, auth()->user(), $data['response']), 'Response sent'));
    }

    public static function actions(): array
    {
        return [ApprovalActions::review(), static::respondAction(), ApprovalActions::intervene()];
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['rental.unit.property', 'tenant']))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('id')->label('#')->sortable(),
                TextColumn::make('type')->badge()->sortable(),
                TextColumn::make('title')->limit(40)->searchable(),
                TextColumn::make('rental.unit.full_label')->label('Unit')->wrap(),
                TextColumn::make('tenant.name')->label('Tenant')->visible(fn () => ! Viewer::is('tenant')),
                TextColumn::make('effective_date')->label('Start date')->date('d M Y')->sortable(),
                TextColumn::make('status')->badge()->sortable()
                    ->state(fn (MidTermRequest $record) => \App\Filament\Support\StatusFilters::requestLabel($record->status))
                    ->color(fn (MidTermRequest $record) => $record->status->getColor()),
                TextColumn::make('created_at')->label('Submitted')->dateTime('d M Y')->sortable()->toggleable(),
            ])
            ->filters([SelectFilter::make('status')->label('Status')
                ->options(fn () => \App\Filament\Support\StatusFilters::requestOptions(static::getEloquentQuery()))
                ->query(fn (Builder $query, array $data) => filled($data['value'] ?? null)
                    ? \App\Filament\Support\StatusFilters::filterRequest($query, $data['value'])
                    : $query)])
            ->recordActions([ViewAction::make(), ...static::actions()])
            ->emptyStateHeading('No mid-term requests');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListMidTermRequests::route('/'),
            'create' => CreateMidTermRequest::route('/create'),
            'view' => ViewMidTermRequest::route('/{record}'),
        ];
    }
}
