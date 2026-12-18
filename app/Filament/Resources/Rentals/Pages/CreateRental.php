<?php

namespace App\Filament\Resources\Rentals\Pages;

use App\Enums\Role;
use App\Filament\Resources\Rentals\RentalResource;
use App\Filament\Resources\Rentals\Support\MidtermMath;
use App\Filament\Support\ToolsKit;
use App\Models\Building;
use App\Models\Property;
use App\Models\Unit;
use App\Models\User;
use App\Services\InstalmentCalculator;
use App\Services\RentalService;
use App\Services\SettingsService;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Resources\Pages\CreateRecord\Concerns\HasWizard;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\Wizard\Step;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Midterm registration wizard: an existing, already-running tenancy is entered once; everything derivable is calculated. */
class CreateRental extends CreateRecord
{
    use HasWizard;

    protected static string $resource = RentalResource::class;

    protected static bool $canCreateAnother = false;

    public function getTitle(): string
    {
        return 'Register Midterm rental';
    }

    protected function getSteps(): array
    {
        return [$this->partiesStep(), $this->termsStep(), $this->scheduleStep(), $this->documentsStep()];
    }

    private function partiesStep(): Step
    {
        return Step::make('Parties & property')->icon('heroicon-o-building-office')->columns(['default' => 1, 'md' => 2])->schema([
            Select::make('property_id')->label('Property')->required()->searchable()->native(false)->live()
                ->options(fn () => Property::with('owner')->orderBy('name')->get()->mapWithKeys(fn ($p) => [$p->id => $p->name.' — '.($p->owner?->name ?? 'no owner')])->all())
                ->afterStateUpdated(function (Set $set) {
                    $set('building_id', null);
                    $set('unit_id', null);
                })
                ->createOptionForm([
                    TextInput::make('name')->required()->maxLength(160),
                    Select::make('type')->options(\App\Enums\PropertyType::residentialOptions())->required()->native(false),
                    Select::make('owner_id')->label('Owner (landlord)')->required()->searchable()->native(false)->options(fn () => \App\Filament\Resources\Properties\PropertyResource::landlordOptions()),
                    TextInput::make('address_line')->label('Address line')->required()->maxLength(255),
                    TextInput::make('city')->required()->maxLength(80),
                ])->createOptionModalHeading('Add a property that is not listed')
                ->createOptionUsing(function (array $data) {
                    abort_unless(ToolsKit::can('properties.manage'), 403);
                    $owner = User::find($data['owner_id']);
                    if (! $owner || ! $owner->holdsRole(Role::Landlord)) throw ValidationException::withMessages(['owner_id' => 'Select a landlord as the owner.']);
                    $p = Property::create($data + ['status' => \App\Enums\PropertyStatus::Draft->value, 'country' => 'United Arab Emirates']);
                    \App\Support\Audit::log('property.created', $p, null, ['name' => $p->name, 'via' => 'rental registration']);

                    return $p->getKey();
                })
                ->helperText('Not in the list? Use the + next to the field to add it here.'),
            Select::make('building_id')->label('Building')->searchable()->native(false)->live()->placeholder('Any building / none')
                ->options(fn (Get $get) => $get('property_id') ? Building::where('property_id', $get('property_id'))->orderBy('name')->pluck('name', 'id')->all() : [])
                ->afterStateUpdated(fn (Set $set) => $set('unit_id', null))
                ->createOptionForm([
                    TextInput::make('name')->required()->maxLength(160),
                    TextInput::make('floors')->numeric()->integer()->required()->minValue(1)->maxValue(300)->default(1),
                ])->createOptionModalHeading('Add a building that is not listed')
                ->createOptionUsing(function (array $data, Get $get) {
                    $property = \App\Filament\Support\PropertyScope::assertProperty($get('property_id') ? (int) $get('property_id') : null, 'buildings.manage', 'property_id');
                    if (Building::withTrashed()->where('property_id', $property->id)->where('name', $data['name'])->exists()) throw ValidationException::withMessages(['name' => 'This property already has a building with that name.']);
                    $b = Building::create($data + ['property_id' => $property->id]);

                    return $b->getKey();
                }),
            Select::make('unit_id')->label('Unit')->required()->searchable()->native(false)->live()
                ->options(function (Get $get) {
                    if (! $get('property_id')) return [];

                    return Unit::with('building')->where('property_id', $get('property_id'))->when($get('building_id'), fn ($q, $b) => $q->where('building_id', $b))
                        ->orderBy('unit_number')->get()->mapWithKeys(fn (Unit $u) => [$u->id => 'Unit '.$u->unit_number.($u->building ? ' — '.$u->building->name : '').' ('.$u->status->getLabel().')'])->all();
                })
                ->createOptionForm([
                    TextInput::make('unit_number')->label('Unit number')->required()->maxLength(30),
                    TextInput::make('floor')->numeric()->integer()->minValue(-5)->maxValue(300),
                    TextInput::make('bedrooms')->numeric()->integer()->required()->minValue(0)->maxValue(20)->default(1),
                    TextInput::make('bathrooms')->numeric()->integer()->required()->minValue(1)->maxValue(20)->default(1),
                    TextInput::make('annual_rent')->label('Annual rent')->numeric()->required()->minValue(1)->step(0.01),
                ])->createOptionModalHeading('Add a unit that is not listed')
                ->createOptionUsing(function (array $data, Get $get) {
                    $property = \App\Filament\Support\PropertyScope::assertProperty($get('property_id') ? (int) $get('property_id') : null, 'units.manage', 'property_id');
                    $building = \App\Filament\Support\PropertyScope::assertBuilding($get('building_id') ? (int) $get('building_id') : null, $property, 'building_id');
                    $dup = Unit::withTrashed()->where('property_id', $property->id)->where('unit_number', $data['unit_number'])
                        ->when($building, fn ($q) => $q->where('building_id', $building->id), fn ($q) => $q->whereNull('building_id'))->exists();
                    if ($dup) throw ValidationException::withMessages(['unit_number' => 'A unit with that number already exists here.']);
                    $u = Unit::create($data + ['property_id' => $property->id, 'building_id' => $building?->id, 'security_deposit' => 0, 'furnishing' => 'unfurnished', 'status' => \App\Enums\UnitStatus::Available]);

                    return $u->getKey();
                })
                ->helperText('Overlaps with an existing rental of the unit are rejected when you register. Unit missing? Use the + to add it.'),
            Placeholder::make('landlord')->label('Landlord (from the property owner)')
                ->content(function (Get $get) {
                    $o = $get('property_id') ? Property::with('owner.landlordDetail')->find($get('property_id'))?->owner : null;

                    return $o ? $o->name.' — '.($o->email ?? $o->phone).' · '.($o->landlordDetail?->verification_status?->getLabel() ?? 'no landlord profile') : 'Select a property first';
                }),
            Select::make('tenant_id')->label('Tenant')->required()->searchable()->native(false)->columnSpanFull()
                ->getSearchResultsUsing(fn (string $search) => User::role(Role::Tenant->value)->where(fn ($q) => $q->where('name', 'like', "%$search%")->orWhere('email', 'like', "%$search%")->orWhere('phone', 'like', "%$search%"))
                    ->orderBy('name')->limit(50)->get()->mapWithKeys(fn (User $u) => [$u->id => $u->name.' ('.($u->email ?? $u->phone).')'])->all())
                ->options(fn () => User::role(Role::Tenant->value)->orderBy('name')->limit(50)->get()->mapWithKeys(fn (User $u) => [$u->id => $u->name.' ('.($u->email ?? $u->phone).')'])->all())
                ->getOptionLabelUsing(fn ($value) => ($u = User::find($value)) ? $u->name.' ('.($u->email ?? $u->phone).')' : null)
                ->helperText('Only existing tenant accounts can be selected — create the tenant under People first if needed.'),
        ]);
    }

    private function termsStep(): Step
    {
        $cur = app(SettingsService::class)->currency();

        return Step::make('Agreement terms')->icon('heroicon-o-document-text')->columns(['default' => 1, 'md' => 2])
            // first time through, build the schedule automatically so the next step is never empty
            ->afterValidation(function (Get $get, Set $set) {
                if (blank($get('schedule')) && ($rows = $this->buildSchedule($get, false))) $set('schedule', $rows);
            })->schema([
            DatePicker::make('original_start_date')->label('Original start date')->required()->native(false)->live()->displayFormat('d M Y')
                ->helperText('The day the tenancy actually began (may be in the past).'),
            DatePicker::make('end_date')->label('End date')->required()->native(false)->live()->displayFormat('d M Y')->afterOrEqual('original_start_date')
                ->helperText('Last day of the agreement — whole months, e.g. 15 Jan 2026 to 14 Jan 2027.')
                ->rules([fn (Get $get) => function (string $a, $v, \Closure $fail) use ($get) {
                    if (filled($v) && filled($get('original_start_date')) && MidtermMath::months($get('original_start_date'), $v) === null) {
                        $fail('The agreement must cover whole months (e.g. 15 Jan 2026 – 14 Jan 2027), between 1 and 36 months.');
                    }
                }]),
            Placeholder::make('period_summary')->label('Duration, elapsed & remaining')->columnSpanFull()
                ->content(function (Get $get) {
                    $s = MidtermMath::periodSummary($get('original_start_date'), $get('end_date'));
                    if (! $s) return 'Enter the start and end dates (whole months) to see the calculated duration.';

                    return ToolsKit::kv(['Total duration' => $s['total_duration']['text'].' ('.$s['total_days'].' days)', 'Elapsed' => $s['elapsed']['text'], 'Remaining' => $s['remaining']['text']]);
                }),
            TextInput::make('annual_rent')->label('Annual rent (12-month rate)')->numeric()->required()->minValue(1)->step(0.01)->prefix($cur)->live(onBlur: true)
                ->helperText('The contract total for the period is calculated for you.'),
            TextInput::make('security_deposit')->label('Security deposit')->numeric()->required()->minValue(0)->step(0.01)->default(0)->prefix($cur),
            Placeholder::make('contract_total')->label('Contract total for the period')
                ->content(fn (Get $get) => ($t = MidtermMath::contractTotal($get('original_start_date'), $get('end_date'), $get('annual_rent'))) ? ToolsKit::money($t) : '—'),
            \Filament\Forms\Components\Radio::make('payment_plan')->label('How is the tenant paying the rent?')->required()->inline()->live()->default('fixed')
                ->options(['fixed' => 'Fixed instalments (choose 1–12 payments)', 'monthly' => 'Monthly (one payment every month of the term)'])
                ->afterStateUpdated(fn (Set $set) => $set('schedule', []))->columnSpanFull(),
            Placeholder::make('monthly_info')->label('Monthly payments')->visible(fn (Get $get) => $get('payment_plan') === 'monthly')
                ->content(fn (Get $get) => ($m = MidtermMath::months($get('original_start_date'), $get('end_date'))) ? $m.' monthly payments, one on the same day of each month.' : 'Enter the start and end dates first.'),
            Select::make('instalment_count')->label('Number of instalments')->required(fn (Get $get) => $get('payment_plan') !== 'monthly')->visible(fn (Get $get) => $get('payment_plan') !== 'monthly')->native(false)->default(1)->live()
                ->options(collect(range(1, 12))->mapWithKeys(fn ($n) => [$n => $n === 1 ? '1 (single payment)' : "$n instalments"])->all())
                ->rules([fn (Get $get) => function (string $a, $v, \Closure $fail) use ($get) {
                    $m = MidtermMath::months($get('original_start_date'), $get('end_date'));
                    if ($m && (int) $v > $m) $fail('Instalments cannot exceed the number of months in the agreement ('.$m.').');
                }]),
            Actions::make([
                Action::make('generateSchedule')->label('Generate equal schedule')->icon('heroicon-o-calculator')->color('gray')
                    ->action(function (Get $get, Set $set) {
                        if ($rows = $this->buildSchedule($get, true)) {
                            $set('schedule', $rows);
                            Notification::make()->success()->title('Equal schedule generated — instalments already past are marked paid; review them in the next step')->send();
                        }
                    }),
            ])->key('scheduleActions')->columnSpanFull(),
        ]);
    }

    /** Equal instalments; any whose due date has already passed are pre-filled as paid in full on the due date. */
    private function buildSchedule(Get $get, bool $notify): ?array
    {
        $months = MidtermMath::months($get('original_start_date'), $get('end_date'));
        if (! $months || ! is_numeric($get('annual_rent')) || (float) $get('annual_rent') <= 0) {
            if ($notify) Notification::make()->warning()->title('Enter valid dates (whole months) and the annual rent first.')->send();

            return null;
        }
        try {
            $rows = app(InstalmentCalculator::class)->generate($get('original_start_date'), $months, (string) $get('annual_rent'),
                \App\Services\InstalmentCalculator::countFor($get('payment_plan'), $months, (int) $get('instalment_count')));
        } catch (\InvalidArgumentException $e) {
            if ($notify) Notification::make()->danger()->title($e->getMessage())->send();

            return null;
        }

        return collect($rows)->mapWithKeys(function ($r) {
            $past = \Illuminate\Support\Carbon::parse($r['due_date'])->lt(today());

            return [(string) Str::uuid() => ['due_date' => $r['due_date'], 'amount' => $r['amount'], 'paid_amount' => $past ? $r['amount'] : 0, 'paid_at' => $past ? $r['due_date'] : null]];
        })->all();
    }

    private function scheduleStep(): Step
    {
        return Step::make('Payment schedule & history')->icon('heroicon-o-banknotes')->schema([
            Repeater::make('schedule')->label('Instalments')->required()->minItems(1)->maxItems(12)->live()->defaultItems(0)
                ->addable(false)->deletable(false)->reorderable(false)->columns(['default' => 1, 'md' => 4])
                ->itemLabel(fn (array $state) => filled($state['due_date'] ?? null) ? 'Due '.MidtermMath::fmtDate($state['due_date']) : 'Instalment')
                ->helperText('The schedule follows the number of instalments you chose (go back to change it). Instalments already past are shown as paid in full on their due date — adjust any that were not. Amounts may be unequal.')
                ->schema([
                    DatePicker::make('due_date')->label('Due date')->required()->native(false)->displayFormat('d M Y')->live(onBlur: true),
                    TextInput::make('amount')->label('Amount')->numeric()->required()->minValue(0.01)->step(0.01)->live(onBlur: true),
                    TextInput::make('paid_amount')->label('Paid so far')->numeric()->default(0)->minValue(0)->step(0.01)->live(onBlur: true)
                        ->rules([fn (Get $get) => function (string $a, $v, \Closure $fail) use ($get) {
                            if (is_numeric($v) && is_numeric($get('amount')) && (float) $v > (float) $get('amount') + 0.001) $fail('Paid amount cannot exceed the instalment amount.');
                        }]),
                    DatePicker::make('paid_at')->label('Paid on')->native(false)->displayFormat('d M Y')->maxDate(today())->live(onBlur: true)
                        ->required(fn (Get $get) => is_numeric($get('paid_amount')) && (float) $get('paid_amount') > 0),
                ]),
            Placeholder::make('schedule_totals')->label('Live totals')
                ->content(function (Get $get) {
                    $rows = MidtermMath::scheduleRows((array) $get('schedule'));
                    $s = MidtermMath::scheduleSummary($get('original_start_date'), $get('end_date'), $rows);
                    if (! $s) return 'Add instalments (and valid agreement dates) to see the totals.';
                    $expected = MidtermMath::contractTotal($get('original_start_date'), $get('end_date'), $get('annual_rent'));
                    $kv = ToolsKit::kv([
                        'Schedule total' => MidtermMath::money($s['contract_total']),
                        'Agreed contract total' => $expected ? MidtermMath::money($expected) : '—',
                        'Paid' => MidtermMath::money($s['amount_paid']),
                        'Outstanding' => MidtermMath::money($s['outstanding_balance']),
                        'Overdue' => MidtermMath::money($s['overdue_amount']),
                        'Next due date' => MidtermMath::fmtDate($s['next_due_date']).($s['next_instalment_amount'] ? ' — '.MidtermMath::money($s['next_instalment_amount']) : ''),
                        'Rent paid through' => MidtermMath::fmtDate($s['rent_paid_through']),
                        'Last payment' => MidtermMath::fmtDate($s['last_payment_date']),
                    ]);
                    $warn = $expected && \App\Support\Money::toCents($s['contract_total']) !== \App\Support\Money::toCents($expected)
                        ? '<div class="mt-2 text-sm text-amber-700">The instalments do not add up to the agreed contract total — fix the amounts before registering.</div>' : '';

                    return new HtmlString((string) $kv.$warn);
                }),
        ]);
    }

    private function documentsStep(): Step
    {
        return Step::make('Documents & notes')->icon('heroicon-o-paper-clip')->schema([
            FileUpload::make('agreement_documents')->label('Signed agreement document (optional)')->multiple()->maxFiles(5)->live()
                ->disk('private')->visibility('private')->directory('agreements')
                ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png', 'image/webp'])->maxSize(10240)
                ->helperText('PDF or scan of the existing signed agreement, up to 10 MB each. Stored privately.'),
            Placeholder::make('missing_warning')->hiddenLabel()->visible(fn (Get $get) => blank($get('agreement_documents')))
                ->content(ToolsKit::html('No agreement document attached: the rental will be flagged “agreement document missing” until a copy is uploaded.', 'warning')),
            Textarea::make('notes')->rows(4)->maxLength(3000),
        ]);
    }

    protected function handleRecordCreation(array $data): Model
    {
        abort_unless(Gate::allows('create', \App\Models\Rental::class), 403);

        $unit = Unit::find($data['unit_id'] ?? 0);
        if ($unit && (int) $unit->property_id !== (int) ($data['property_id'] ?? 0)) {
            throw ValidationException::withMessages(['data.unit_id' => 'The unit does not belong to the selected property.']);
        }

        try {
            return app(RentalService::class)->registerMidterm(auth()->user(), [
                'unit_id' => $data['unit_id'] ?? null,
                'tenant_id' => $data['tenant_id'] ?? null,
                'original_start_date' => $data['original_start_date'] ?? null,
                'end_date' => $data['end_date'] ?? null,
                'annual_rent' => $data['annual_rent'] ?? null,
                'security_deposit' => $data['security_deposit'] ?? 0,
                'instalment_count' => $data['instalment_count'] ?? 1,
                'payment_plan' => $data['payment_plan'] ?? 'fixed',
                'schedule' => MidtermMath::scheduleRows((array) ($data['schedule'] ?? [])) ?: null,
                'agreement_documents' => array_values(array_filter((array) ($data['agreement_documents'] ?? []))),
                'notes' => $data['notes'] ?? null,
            ]);
        } catch (ValidationException $e) {
            ToolsKit::notifyInvalid($e, 'The rental could not be registered');
            throw ToolsKit::onForm($e);
        }
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        return 'Midterm rental registered';
    }
}
