<?php

namespace App\Filament\Resources\PropertySubmissions;

use App\Enums\Emirate;
use App\Enums\ApprovalStatus;
use App\Enums\Furnishing;
use App\Enums\PropertyType;
use App\Enums\RequestStatus;
use App\Filament\Resources\PropertySubmissions\Pages\CreatePropertySubmission;
use App\Filament\Resources\PropertySubmissions\Pages\ListPropertySubmissions;
use App\Filament\Resources\PropertySubmissions\Pages\ViewPropertySubmission;
use App\Filament\Support\ApprovalActions;
use App\Filament\Support\Viewer;
use App\Models\PropertySubmission;
use App\Models\User;
use App\Rules\PositiveUnitNumber;
use App\Services\SettingsService;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rule;

/** Tenants propose a property; the named landlord approves (property is added) or declines (with a message). */
class PropertySubmissionResource extends Resource
{
    protected static ?string $model = PropertySubmission::class;
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingOffice2;
    protected static string|\UnitEnum|null $navigationGroup = 'Properties';
    protected static ?string $modelLabel = 'property submission';
    protected static ?string $navigationLabel = 'Tenant-suggested properties';
    protected static ?int $navigationSort = 5;

    public static function getNavigationLabel(): string { return Viewer::is('tenant') ? 'Add a property' : 'Property submissions'; }

    public static function canCreate(): bool { return Viewer::is('tenant'); }
    public static function canEdit($record): bool { return false; }
    public static function canDelete($record): bool { return false; }

    public static function getNavigationBadge(): ?string
    {
        $u = auth()->user();
        if (! $u || ! $u->isLandlord()) return null;
        $n = PropertySubmission::where('landlord_id', $u->id)->whereHas('approvals', fn ($q) => $q->where('approver_id', $u->id)->where('status', ApprovalStatus::Pending->value))->count();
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
            default => $q,
        };
    }

    public static function form(Schema $schema): Schema
    {
        $cur = app(SettingsService::class)->currency();
        return $schema->components([
            Section::make('Landlord / owner')->description('Choose a registered landlord or enter the owner’s name and email to invite them to register. The property is added only after the landlord submits its title deed and an administrator approves it.')->columnSpanFull()->columns(['default' => 1, 'md' => 2])->schema([
                Select::make('landlord_id')->label('Registered landlord account')->searchable()->preload()->live()
                    ->afterStateUpdated(function (Set $set, $state): void {
                        if (filled($state)) {
                            $set('landlord_name', null);
                            $set('landlord_contact', User::find($state)?->email);
                        } else {
                            $set('landlord_contact', null);
                        }
                    })
                    ->disabled(fn (Get $get): bool => filled($get('landlord_name')))
                    ->options(fn () => User::role('landlord')->where('status', 'active')->whereNotNull('email')->orderBy('name')->pluck('name', 'id'))
                    ->helperText('Choose a registered owner, or enter the owner details below.'),
                TextInput::make('landlord_name')->label('Landlord (owner) name')->maxLength(160)->live(debounce: 300)
                    ->mutateStateForValidationUsing(fn ($state) => is_string($state) ? trim($state) : $state)
                    ->dehydrateStateUsing(fn ($state) => is_string($state) ? trim($state) : $state)
                    ->afterStateUpdated(function (Set $set, $state): void {
                        if (filled($state)) $set('landlord_id', null);
                    })
                    ->disabled(fn (Get $get): bool => filled($get('landlord_id')))
                    ->required(fn (Get $get): bool => blank($get('landlord_id')))
                    ->helperText('Type the owner\'s name if they are not in the list.'),
                TextInput::make('landlord_contact')->label('Landlord email')->email()->maxLength(190)
                    ->rules([Rule::regex('/^[^@\\s]+@[A-Za-z0-9](?:[A-Za-z0-9-]*[A-Za-z0-9])?(?:\\.[A-Za-z0-9](?:[A-Za-z0-9-]*[A-Za-z0-9])?)+$/')])
                    ->mutateStateForValidationUsing(fn ($state) => is_string($state) ? mb_strtolower(trim($state)) : $state)
                    ->dehydrateStateUsing(fn ($state) => is_string($state) ? mb_strtolower(trim($state)) : $state)
                    ->live(debounce: 300)
                    ->disabled(fn (Get $get): bool => filled($get('landlord_id')))->dehydrated()
                    ->required()
                    ->columnSpanFull()
                    ->validationMessages(['required' => 'Enter the landlord’s email address.', 'email' => 'Enter a valid email address with a complete domain.', 'regex' => 'Enter a valid email address with a complete domain.'])
                    ->helperText('If the landlord is not registered, we will email them an invitation. They can register and then review your request.'),
            ]),
            Section::make('Property')->columnSpanFull()->columns(['default' => 1, 'md' => 4])->schema([
                TextInput::make('name')->label('Property name')->required()->minLength(3)->maxLength(160)->columnSpan(['md' => 2])
                    ->validationMessages(['required' => 'Enter the property name.', 'min' => 'The property name must be at least 3 characters.', 'max' => 'The property name may not exceed 160 characters.']),
                Select::make('type')->label('Property type')->required()->options(PropertyType::residentialOptions())->columnSpan(['md' => 2])
                    ->validationMessages(['required' => 'Choose a property type.', 'in' => 'Choose a valid property type.']),
                Textarea::make('description')->rows(3)->maxLength(2000)->columnSpanFull()
                    ->validationMessages(['max' => 'The description may not exceed 2,000 characters.']),
                TextInput::make('address_line')->label('Address')->required()->minLength(5)->maxLength(255)->columnSpanFull()
                    ->validationMessages(['required' => 'Enter the property address.', 'min' => 'Enter a more complete property address.', 'max' => 'The address may not exceed 255 characters.']),
                TextInput::make('area')->label('Area / community')->maxLength(120),
                TextInput::make('city')->required()->minLength(2)->maxLength(80)
                    ->rules([Rule::regex('/^[\\pL\\pM ]+$/u')])
                    ->validationMessages(['required' => 'Enter the city.', 'min' => 'The city must be at least 2 characters.', 'max' => 'The city may not exceed 80 characters.', 'regex' => 'City can contain letters and spaces only.']),
                Select::make('emirate')->label('Emirate')->required()->options(Emirate::options())
                    ->validationMessages(['required' => 'Choose an emirate.', 'in' => 'Choose a valid UAE emirate.']),
                TextInput::make('postal_code')->maxLength(20),
            ]),
            Section::make('Unit to list')->columnSpanFull()->columns(['default' => 1, 'md' => 4])->schema([
                TextInput::make('unit_number')->label('Unit number')->required()->maxLength(30)->rules([new PositiveUnitNumber])
                    ->validationMessages(['required' => 'Enter the unit number.', 'max' => 'The unit number may not exceed 30 characters.']),
                TextInput::make('bedrooms')->numeric()->integer()->minValue(0)->maxValue(20)->default(1)->required()
                    ->validationMessages(['required' => 'Enter the number of bedrooms.', 'integer' => 'Bedrooms must be a whole number.', 'min' => 'Bedrooms cannot be negative.', 'max' => 'Bedrooms may not exceed 20.']),
                TextInput::make('bathrooms')->numeric()->integer()->minValue(1)->maxValue(20)->default(1)->required()
                    ->validationMessages(['required' => 'Enter the number of bathrooms.', 'integer' => 'Bathrooms must be a whole number.', 'min' => 'Bathrooms must be at least 1.', 'max' => 'Bathrooms may not exceed 20.']),
                TextInput::make('area_sqm')->label('Area (m²)')->numeric()->minValue(1)->maxValue(9999999.99)->step('0.01')
                    ->validationMessages(['numeric' => 'Enter a valid unit area.', 'min' => 'Unit area must be greater than zero.', 'max' => 'Unit area is too large.']),
                Select::make('furnishing')->options(Furnishing::options())->default('unfurnished')->required()
                    ->validationMessages(['required' => 'Choose a furnishing status.', 'in' => 'Choose a valid furnishing status.']),
                TextInput::make('annual_rent')->label('Annual rent')->prefix($cur)->numeric()->minValue(1)->maxValue(9999999999.99)->step('0.01')->required()
                    ->validationMessages(['required' => 'Enter the annual rent.', 'numeric' => 'Enter a valid annual rent.', 'min' => 'Annual rent must be greater than zero.', 'max' => 'Annual rent is too large.']),
                TextInput::make('security_deposit')->label('Security deposit')->prefix($cur)->numeric()->minValue(0)->maxValue(9999999999.99)->step('0.01')->default(0)->required()
                    ->validationMessages(['required' => 'Enter the security deposit (use 0 if none).', 'numeric' => 'Enter a valid security deposit.', 'min' => 'The security deposit cannot be negative.', 'max' => 'The security deposit is too large.']),
            ]),
            Section::make('Message to the landlord')->columnSpanFull()->schema([
                Textarea::make('message')->rows(3)->maxLength(2000)->columnSpanFull()->placeholder('Optional note for the landlord')
                    ->validationMessages(['max' => 'The message may not exceed 2,000 characters.']),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->modifyQueryUsing(fn (Builder $query) => $query->withExists(['attachments as has_title_deed' => fn ($q) => $q->where('collection', 'title_deed')]))
          ->defaultSort('id', 'desc')->columns([
            TextColumn::make('id')->label('#')->sortable(),
            TextColumn::make('name')->label('Property')->searchable()->wrap(),
            TextColumn::make('tenant.name')->label('Submitted by')->visible(fn () => ! Viewer::is('tenant')),
            TextColumn::make('landlord.name')->label('Landlord')->placeholder('—')->formatStateUsing(fn ($state, $record) => $state ?: $record->landlord_name.' (unregistered)')->visible(fn () => ! Viewer::is('landlord')),
            TextColumn::make('city'),
            TextColumn::make('status')->badge()
                ->formatStateUsing(fn (RequestStatus $state, PropertySubmission $record) => static::statusLabel($record))
                ->color(fn (RequestStatus $state) => $state->getColor())->sortable(),
            TextColumn::make('decision_notes')->label("Landlord's message")->limit(40)->placeholder('—'),
            TextColumn::make('created_at')->label('Submitted')->dateTime('d M Y')->sortable(),
        ])->filters([
            SelectFilter::make('status')->options(fn () => static::statusFilterOptions())->query(function (Builder $query, array $data) {
                return match ($data['value'] ?? null) {
                    'pending_you' => $query->whereHas('approvals', function ($q) {
                        $q->where('status', ApprovalStatus::Pending->value)->where('expires_at', '>', now())->where(function ($approver) {
                            $approver->where('approver_id', auth()->id());
                            if (auth()->user()?->isStaff()) $approver->orWhereHas('approver', fn ($staff) => $staff->whereHas('roles', fn ($roles) => $roles->whereIn('name', ['admin', 'superadmin'])));
                        });
                    }),
                    'pending_landlord' => $query->where(function (Builder $owner) {
                        $owner->whereNull('landlord_id')->orWhere('landlord_id', '!=', auth()->id());
                    })->whereIn('status', [RequestStatus::Submitted->value, RequestStatus::InfoRequested->value, RequestStatus::Counteroffered->value])
                        ->whereDoesntHave('attachments', fn ($a) => $a->where('collection', 'title_deed'))
                        ->whereDoesntHave('approvals', fn ($a) => $a->where(function ($stale) {
                            $stale->where('status', ApprovalStatus::Expired->value)->orWhere(fn ($p) => $p->where('status', ApprovalStatus::Pending->value)->where('expires_at', '<=', now()));
                        })),
                    'pending_admin' => $query->whereHas('attachments', fn ($q) => $q->where('collection', 'title_deed'))
                        ->whereDoesntHave('approvals', fn ($q) => $q->where('status', ApprovalStatus::Pending->value)->where('expires_at', '>', now())->where('approver_id', auth()->id()))
                        ->whereHas('approvals', fn ($q) => $q->where('status', ApprovalStatus::Pending->value)->where('expires_at', '>', now())->where('approver_id', '!=', auth()->id())->whereColumn('approval_requests.approver_id', '!=', 'property_submissions.landlord_id')),
                    'accepted' => $query->whereIn('status', [RequestStatus::Accepted->value, RequestStatus::Completed->value]),
                    'rejected' => $query->whereIn('status', [RequestStatus::Rejected->value, RequestStatus::Withdrawn->value]),
                    'expired' => $query->where(function (Builder $q) {
                        $q->where('status', RequestStatus::Expired->value)->orWhere(function (Builder $q) {
                            $q->whereDoesntHave('approvals', fn ($a) => $a->where('status', ApprovalStatus::Pending->value)->where('expires_at', '>', now()))
                                ->whereHas('approvals', fn ($a) => $a->where(function ($stale) {
                                    $stale->where('status', ApprovalStatus::Expired->value)->orWhere(fn ($pending) => $pending->whereIn('status', [ApprovalStatus::Pending->value, ApprovalStatus::InfoRequested->value, ApprovalStatus::Counteroffered->value])->where('expires_at', '<=', now()));
                                }));
                        });
                    }),
                    default => $query,
                };
            }),
        ])
          ->recordActions([ViewAction::make(), ApprovalActions::review(), ApprovalActions::adminPropertyReview(), ApprovalActions::intervene()])
          ->emptyStateHeading('No property submissions');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPropertySubmissions::route('/'),
            'create' => CreatePropertySubmission::route('/create'),
            'view' => ViewPropertySubmission::route('/{record}'),
        ];
    }

    public static function statusLabel(PropertySubmission $submission): string
    {
        if (in_array($submission->status, [RequestStatus::Submitted, RequestStatus::InfoRequested, RequestStatus::Counteroffered], true)) {
            $activeApprovals = $submission->approvals()->where('status', ApprovalStatus::Pending->value)->where('expires_at', '>', now());
            if ((clone $activeApprovals)->where('approver_id', auth()->id())->exists()) return 'Pending from you';

            $pending = $activeApprovals->with('approver')->latest('id')->first();
            if ($pending && auth()->user()?->isStaff() && $pending->approver?->isStaff()) return 'Pending from you';
            if ($pending) return $pending->approver_id === $submission->landlord_id ? 'Pending from landlord' : 'Pending from admin';
            if ($submission->approvals()->where(function ($q) {
                $q->where('status', ApprovalStatus::Expired->value)->orWhere(fn ($p) => $p->whereIn('status', [ApprovalStatus::Pending->value, ApprovalStatus::InfoRequested->value, ApprovalStatus::Counteroffered->value])->where('expires_at', '<=', now()));
            })->exists()) return 'Expired';
            if ($submission->has_title_deed ?? $submission->attachments()->where('collection', 'title_deed')->exists()) return 'Pending from admin';

            return 'Pending from landlord';
        }

        return match ($submission->status) {
            RequestStatus::Accepted, RequestStatus::Completed => 'Accepted',
            RequestStatus::Rejected, RequestStatus::Withdrawn => 'Rejected',
            RequestStatus::Expired => 'Expired',
        };
    }

    public static function statusFilterOptions(): array
    {
        $pending = match (true) {
            Viewer::is('landlord') => ['pending_you' => 'Pending from you', 'pending_admin' => 'Pending from admin'],
            Viewer::is('tenant') => ['pending_landlord' => 'Pending from landlord', 'pending_admin' => 'Pending from admin'],
            Viewer::is('staff') => ['pending_you' => 'Pending from you', 'pending_landlord' => 'Pending from landlord'],
            default => ['pending_you' => 'Pending from you', 'pending_landlord' => 'Pending from landlord', 'pending_admin' => 'Pending from admin'],
        };

        return $pending + ['accepted' => 'Accepted', 'rejected' => 'Rejected', 'expired' => 'Expired'];
    }
}
