<?php

namespace App\Filament\Resources\RentalApplications;

use App\Enums\ApplicationStatus;
use App\Filament\Resources\RentalApplications\Pages\CreateRentalApplication;
use App\Filament\Resources\RentalApplications\Pages\ListRentalApplications;
use App\Filament\Resources\RentalApplications\Pages\ViewRentalApplication;
use App\Filament\Support\ApprovalActions;
use App\Filament\Support\Service;
use App\Filament\Support\Ui;
use App\Filament\Support\Viewer;
use App\Models\RentalApplication;
use App\Models\Unit;
use App\Services\InstalmentCalculator;
use App\Services\RentalApplicationService;
use App\Services\SettingsService;
use App\Support\Money;
use BackedEnum;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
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

class RentalApplicationResource extends Resource
{
    protected static ?string $model = RentalApplication::class;
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;
    protected static string|\UnitEnum|null $navigationGroup = 'Rentals';
    protected static ?int $navigationSort = 2;

    public const EMPLOYMENT = ['employed' => 'Employed', 'self_employed' => 'Self-employed', 'student' => 'Student', 'retired' => 'Retired', 'unemployed' => 'Not currently employed', 'other' => 'Other'];

    public static function getNavigationLabel(): string { return Viewer::is('tenant') ? 'My applications' : 'New Rental applications'; }
    public static function getModelLabel(): string { return 'application'; }
    public static function getPluralModelLabel(): string { return Viewer::is('tenant') ? 'My applications' : 'New Rental applications'; }
    public static function canCreate(): bool { return \App\Filament\Support\OnBehalf::canCreate('applications.manage'); }
    public static function canEdit($record): bool { return false; }
    public static function canDelete($record): bool { return false; }

    public static function getNavigationBadge(): ?string
    {
        $u = auth()->user();
        if (! $u || ! $u->isLandlord()) return null;
        $n = RentalApplication::where('landlord_id', $u->id)->where('status', 'submitted')->count();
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
            Viewer::can('applications.manage') => $q,
            default => $q->whereRaw('1 = 0'),
        };
    }

    private static function unitOf(Get $get): ?Unit
    {
        $id = $get('unit_id');
        return $id ? Unit::with(['property', 'building'])->find($id) : null;
    }

    /** Tenant application form. */
    public static function form(Schema $schema): Schema
    {
        $max = app(SettingsService::class)->int('max_duration_months');
        $durations = collect([6, 12, 18, 24, 36])->filter(fn ($m) => $m <= $max)->mapWithKeys(fn ($m) => [$m => $m.' months'])->all();

        return $schema->components([
            Section::make('Property & unit')->schema([
                \App\Filament\Support\OnBehalf::tenantSelect(),
                Select::make('unit_id')->label('Unit')->required()->searchable()->live()
                    ->default(fn () => request()->integer('unit') ?: null)
                    ->options(fn () => Unit::searchable()->with(['property', 'building'])->limit(300)->get()->mapWithKeys(fn (Unit $u) => [$u->id => $u->full_label.' — '.Money::format($u->annual_rent).'/yr'])->all())
                    ->helperText(fn () => \App\Filament\Support\OnBehalf::staff()
                        ? 'Only AVAILABLE units in VERIFIED properties are listed. A unit missing here is occupied, reserved, or its property is not verified yet — add or fix it under Properties / Units first. (Already-let flats are registered with “Register Midterm rental” instead.)'
                        : 'Only available units in verified properties are listed. Use "Search properties" to browse.')
                    ->validationMessages(['required' => 'Please choose the unit you are applying for.']),
                Html::make(function (Get $get) {
                    $u = static::unitOf($get);
                    if (! $u) return Ui::note('Select a unit to see its rent and deposit.');
                    return Ui::kv([
                        'Property' => $u->property->name.' ('.$u->property->city.')', 'Unit' => $u->full_label,
                        'Bedrooms / bathrooms' => $u->bedrooms.' / '.$u->bathrooms, 'Furnishing' => $u->furnishing->getLabel(),
                        'Annual rent' => Money::format($u->annual_rent), 'Security deposit' => Money::format($u->security_deposit),
                        'Available from' => $u->available_from?->format('d M Y') ?? 'Immediately', 'Status' => $u->status->getLabel(),
                    ]);
                }),
            ]),
            Section::make('Tenancy terms')->columns(['default' => 1, 'md' => 3])->schema([
                DatePicker::make('desired_start_date')->label('Desired start date')->required()->native(false)->displayFormat('d M Y')->live()
                    ->minDate(function (Get $get) {
                        $from = static::unitOf($get)?->available_from;
                        return $from && $from->gt(today()) ? $from : today();
                    })->helperText('Cannot be in the past or before the unit becomes available.')
                    ->validationMessages(['required' => 'Choose when you would like to move in.', 'after_or_equal' => 'The start date cannot be in the past or before the unit is available.']),
                Select::make('duration_months')->label('Duration')->required()->options($durations)->default(12)->live()
                    ->afterStateUpdated(function ($state, Get $get, Set $set) {
                        if ((int) $get('instalment_count') > (int) $state) $set('instalment_count', (int) $state);
                    }),
                \Filament\Forms\Components\Radio::make('payment_plan')->label('Payment plan')->required()->inline()->live()->default('fixed')
                    ->options(['fixed' => 'Fixed instalments (choose 1–12)', 'monthly' => 'Monthly (one payment every month)'])->columnSpanFull(),
                Select::make('instalment_count')->label('Number of instalments')->required(fn (Get $get) => $get('payment_plan') !== 'monthly')->visible(fn (Get $get) => $get('payment_plan') !== 'monthly')->live()->default(1)
                    ->options(fn (Get $get) => collect(range(1, 12))->filter(fn ($n) => $n <= max(1, (int) $get('duration_months')))->mapWithKeys(fn ($n) => [$n => $n === 1 ? '1 (pay in full)' : "$n instalments"])->all())
                    ->helperText('Cannot exceed the number of months. The first instalment is due on the start date.'),
                Html::make(function (Get $get) {
                    $u = static::unitOf($get);
                    if (! $u || ! $get('desired_start_date') || ! $get('duration_months') || ($get('payment_plan') !== 'monthly' && ! $get('instalment_count'))) return Ui::note('Choose a unit, start date, duration and instalments to preview the payment schedule.');
                    try {
                        $rows = app(InstalmentCalculator::class)->generate(Carbon::parse($get('desired_start_date')), (int) $get('duration_months'), $u->annual_rent, InstalmentCalculator::countFor($get('payment_plan'), (int) $get('duration_months'), (int) $get('instalment_count')));
                    } catch (\Throwable) {
                        return Ui::note('The selected terms are not valid (instalments cannot exceed the number of months).', 'warning');
                    }
                    $end = Carbon::parse($get('desired_start_date'))->addMonthsNoOverflow((int) $get('duration_months'))->subDay();
                    return new HtmlString('<div class="space-y-2"><div class="font-medium">Payment schedule preview (calculated, read-only)</div><div class="text-sm text-gray-500">Contract ends '.e($end->format('d M Y')).'. Final amounts are fixed in the agreement.</div>'.Ui::schedule($rows).'</div>');
                })->columnSpanFull(),
            ]),
            Section::make('About you')->columns(['default' => 1, 'md' => 2])->schema([
                TextInput::make('occupants_count')->label('Number of occupants')->numeric()->integer()->minValue(1)->maxValue(20)->default(1)->required()
                    ->helperText('Including yourself.'),
                Toggle::make('has_pets')->label('I have pets')->inline(false),
                Select::make('employment_status')->label('Employment status')->options(self::EMPLOYMENT)->required()->live()
                    ->validationMessages(['required' => 'Please tell the landlord about your employment.']),
                TextInput::make('employer')->label('Employer')->maxLength(160)->visible(fn (Get $get) => in_array($get('employment_status'), ['employed', 'self_employed'], true))
                    ->helperText('Optional.'),
                TextInput::make('monthly_income')->label(fn (Get $get) => in_array($get('employment_status'), ['employed', 'self_employed'], true) ? 'Monthly income (optional)' : 'Monthly income / allowance / pension (optional)')->numeric()->minValue(0)->step(0.01)
                    ->prefix(app(SettingsService::class)->currency())->helperText('Shared only with the landlord and administrators.'),
                Textarea::make('message')->label('Message to the landlord')->rows(4)->maxLength(2000)->columnSpanFull(),
            ]),
            Section::make()->schema([
                Checkbox::make('confirm')->label('I confirm the information is accurate and understand the unit is reserved for me only for a limited time while the landlord decides.')
                    ->accepted()->dehydrated(false)->validationMessages(['accepted' => 'Please confirm before submitting.']),
            ]),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Application')->columns(['default' => 1, 'md' => 3])->schema([
                TextEntry::make('status')->badge(),
                TextEntry::make('unit.full_label')->label('Unit'),
                TextEntry::make('desired_start_date')->label('Desired start')->date('d M Y'),
                TextEntry::make('duration_months')->label('Duration')->suffix(' months'),
                TextEntry::make('instalment_count')->label('Payment plan')->formatStateUsing(fn ($state, $record) => InstalmentCalculator::planLabel((int) $state, (int) $record->duration_months)),
                TextEntry::make('occupants_count')->label('Occupants'),
                TextEntry::make('has_pets')->label('Pets')->formatStateUsing(fn ($state) => $state ? 'Yes' : 'No'),
                TextEntry::make('unit.annual_rent')->label('Annual rent')->formatStateUsing(fn ($state) => Money::format($state)),
                TextEntry::make('unit.security_deposit')->label('Security deposit')->formatStateUsing(fn ($state) => Money::format($state)),
                TextEntry::make('reservation_expires_at')->label('Unit reserved until')->dateTime('d M Y H:i')->placeholder('—')
                    ->helperText(fn (RentalApplication $r) => $r->reservation_expires_at && $r->isOpen() ? ($r->reservation_expires_at->isPast() ? 'Reservation expired' : $r->reservation_expires_at->diffForHumans(['parts' => 2]).' remaining') : null),
            ]),
            Section::make('Payment schedule (preview)')->collapsed()->schema([
                Html::make(function (RentalApplication $record) {
                    try {
                        return Ui::schedule(app(InstalmentCalculator::class)->generate($record->desired_start_date, $record->duration_months, $record->unit->annual_rent, $record->instalment_count));
                    } catch (\Throwable) {
                        return Ui::note('No schedule available.');
                    }
                }),
            ]),
            Section::make('Applicant')->visible(fn () => ! Viewer::is('tenant'))->columns(['default' => 1, 'md' => 3])->schema([
                TextEntry::make('tenant.name')->label('Name'),
                TextEntry::make('tenant.email')->label('E-mail')->placeholder('—'),
                TextEntry::make('tenant.phone')->label('Phone')->placeholder('—'),
                TextEntry::make('employment_status')->formatStateUsing(fn ($state) => self::EMPLOYMENT[$state] ?? $state)->placeholder('—'),
                TextEntry::make('employer')->placeholder('—'),
                TextEntry::make('monthly_income')->label('Monthly income')->formatStateUsing(fn ($state) => $state === null ? '—' : Money::format($state)),
                TextEntry::make('tenant.tenantDetail.occupation')->label('Occupation')->placeholder('—'),
                TextEntry::make('tenant.tenantDetail.household_size')->label('Household size')->placeholder('—'),
                TextEntry::make('tenant.tenantDetail.rental_history_notes')->label('Rental history')->placeholder('—')->columnSpanFull(),
                TextEntry::make('tenant.profile.nationality')->label('Nationality')->placeholder('—'),
            ]),
            Section::make('Message')->schema([
                TextEntry::make('message')->label('Message')->placeholder('No message.')->columnSpanFull(),
                Html::make(fn (RentalApplication $record) => Ui::attachments($record)),
            ]),
            Section::make('Status timeline')->schema([
                Html::make(function (RentalApplication $r) {
                    $f = fn ($d) => $d ? $d->format('d M Y H:i') : '';
                    $events = [[$f($r->created_at), 'Application submitted', null]];
                    if ($r->info_request) $events[] = [$f($r->updated_at), 'Landlord asked for more information', $r->info_request];
                    if ($r->info_response) $events[] = [$f($r->updated_at), 'Tenant responded', $r->info_response];
                    if ($r->decided_at) $events[] = [$f($r->decided_at), 'Decision: '.$r->status->getLabel(), $r->decision_notes];
                    elseif (! $r->isOpen()) $events[] = [$f($r->updated_at), $r->status->getLabel(), null];
                    if ($r->rental_id) $events[] = ['', 'Rental created', 'Rental #'.$r->rental_id.' — review and sign the agreement from the Agreements page.'];
                    return Ui::timeline($events);
                }),
            ]),
        ]);
    }

    public static function withdrawAction(): Action
    {
        return Action::make('withdraw')->label('Withdraw')->icon('heroicon-o-x-circle')->color('danger')
            ->visible(fn (RentalApplication $r) => Viewer::is('tenant') && $r->tenant_id === auth()->id() && $r->isOpen())
            ->requiresConfirmation()->modalHeading('Withdraw this application?')->modalDescription('The unit will be released for other applicants. This cannot be undone.')
            ->action(fn (RentalApplication $r) => Service::run(fn () => app(RentalApplicationService::class)->withdraw($r, auth()->user()), 'Application withdrawn'));
    }

    public static function respondAction(): Action
    {
        return Action::make('respond')->label('Respond to information request')->icon('heroicon-o-chat-bubble-left-right')->color('warning')
            ->visible(fn (RentalApplication $r) => Viewer::is('tenant') && $r->tenant_id === auth()->id() && $r->status === ApplicationStatus::InfoRequested)
            ->modalHeading('Respond to the landlord')
            ->schema(fn (RentalApplication $r) => [
                Html::make(Ui::note('The landlord asked: '.$r->info_request)),
                Textarea::make('response')->label('Your response')->required()->minLength(5)->maxLength(2000)->rows(4),
            ])
            ->action(fn (RentalApplication $r, array $data) => Service::run(fn () => app(RentalApplicationService::class)->respond($r, auth()->user(), $data['response']), 'Response sent to the landlord'));
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['unit.property', 'unit.building', 'tenant', 'landlord']))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('id')->label('#')->sortable(),
                TextColumn::make('unit.full_label')->label('Unit')->wrap()->searchable(query: fn (Builder $query, string $s) => $query->whereHas('unit.property', fn ($p) => $p->where('name', 'like', "%$s%"))),
                TextColumn::make('tenant.name')->label('Applicant')->visible(fn () => ! Viewer::is('tenant'))->searchable(),
                TextColumn::make('landlord.name')->label('Landlord')->visible(fn () => Viewer::is('staff')),
                TextColumn::make('desired_start_date')->label('Start')->date('d M Y')->sortable(),
                TextColumn::make('duration_months')->label('Months'),
                TextColumn::make('status')->badge()->sortable(),
                TextColumn::make('reservation_expires_at')->label('Reserved until')->dateTime('d M Y H:i')->placeholder('—')
                    ->description(fn (RentalApplication $r) => $r->isOpen() && $r->reservation_expires_at ? ($r->reservation_expires_at->isPast() ? 'expired' : $r->reservation_expires_at->diffForHumans(['parts' => 2])) : null),
                TextColumn::make('created_at')->label('Submitted')->dateTime('d M Y')->sortable()->toggleable(),
            ])
            ->filters([SelectFilter::make('status')->options(ApplicationStatus::options())])
            ->recordActions([
                ViewAction::make(),
                ApprovalActions::review(),
                static::respondAction(),
                static::withdrawAction(),
                ApprovalActions::intervene(),
            ])
            ->emptyStateHeading(Viewer::is('tenant') ? 'You have not applied for any unit yet' : 'No applications');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListRentalApplications::route('/'),
            'create' => CreateRentalApplication::route('/create'),
            'view' => ViewRentalApplication::route('/{record}'),
        ];
    }
}
