<?php

namespace App\Filament\Resources\Users;

use App\Enums\NotificationChannel;
use App\Enums\Role;
use App\Enums\VerificationStatus;
use App\Filament\RelationManagers\AuditHistoryRelationManager;
use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Resources\Users\Pages\ViewUser;
use App\Filament\Support\DecisionActions;
use App\Filament\Support\ToolsKit;
use App\Models\User;
use App\Services\OtpService;
use App\Support\Audit;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\Rule;

class UserResource extends Resource
{
    protected static ?string $model = User::class;

    protected static string|\UnitEnum|null $navigationGroup = 'People';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-users';

    protected static ?int $navigationSort = 10;

    protected static ?string $recordTitleAttribute = 'name';

    protected static ?string $modelLabel = 'user';

    public static function shouldRegisterNavigation(): bool
    {
        $u = auth()->user();

        return (bool) $u && $u->isStaff() && static::canViewAny();
    }

    /** Roles the signed-in actor may assign. Admin can only manage Landlords and Tenants. */
    public static function allowedRoles(?User $actor = null): array
    {
        $actor ??= auth()->user();
        if (! $actor) return [];
        if ($actor->isSuperadmin()) return Role::values();
        $roles = [];
        if ($actor->isAdmin() && $actor->can('landlords.manage')) $roles[] = Role::Landlord->value;
        if ($actor->isAdmin() && $actor->can('tenants.manage')) $roles[] = Role::Tenant->value;

        return $roles;
    }

    public static function roleOptions(): array
    {
        return collect(static::allowedRoles())->mapWithKeys(fn ($r) => [$r => Role::from($r)->getLabel()])->all();
    }

    public static function getEloquentQuery(): Builder
    {
        $q = parent::getEloquentQuery()->with(['roles', 'landlordDetail']);
        $u = auth()->user();
        if ($u?->isSuperadmin()) return $q;
        $roles = static::allowedRoles($u);

        // Admins never see accounts that hold a staff role (even if the same person is also a tenant or landlord)
        return $roles ? $q->whereHas('roles', fn ($r) => $r->whereIn('name', $roles))->whereDoesntHave('roles', fn ($r) => $r->whereIn('name', [Role::Admin->value, Role::Superadmin->value])) : $q->whereRaw('1 = 0');
    }

    public static function form(Schema $schema): Schema
    {
        $isLandlord = fn (Get $get) => in_array(Role::Landlord->value, (array) $get('roles'), true);
        $isTenant = fn (Get $get) => in_array(Role::Tenant->value, (array) $get('roles'), true);
        $phoneRule = fn () => function (string $attribute, $value, \Closure $fail) {
            if (filled($value) && ! OtpService::isValidPhone(preg_replace('/[\s\-()]/', '', (string) $value))) {
                $fail('Enter the number in international format with the country code, e.g. +971501234567.');
            }
        };

        return $schema->components([
            Section::make('Account')->columns(['default' => 1, 'md' => 2])->schema([
                TextInput::make('name')->required()->maxLength(255),
                Select::make('roles')->label('Roles')->required()->multiple()->native(false)->live()
                    ->options(fn () => static::roleOptions())
                    ->disabled(fn (?User $record) => $record && ($record->is(auth()->user()) || array_diff(array_map(fn ($r) => $r->value, $record->heldRoles()), static::allowedRoles()) !== []))
                    ->helperText('One person can hold several roles (e.g. Tenant and Landlord) and picks which one to use when signing in. Admins can only manage Landlord and Tenant roles; only the Superadmin can create Admin accounts.'),
                TextInput::make('email')->email()->maxLength(255)->requiredWithout('phone')
                    ->unique('users', 'email', ignoreRecord: true)->dehydrateStateUsing(fn ($state) => filled($state) ? mb_strtolower(trim($state)) : null),
                TextInput::make('phone')->label('Phone (with country code)')->tel()->placeholder('+971501234567')->maxLength(32)->requiredWithout('email')
                    ->unique('users', 'phone', ignoreRecord: true)->rules([$phoneRule])
                    ->dehydrateStateUsing(fn ($state) => filled($state) ? preg_replace('/[\s\-()]/', '', $state) : null)
                    ->helperText('E.164 format: + then country code and number, 8–15 digits. Used for one-time sign-in codes.'),
                Select::make('status')->options(['active' => 'Active', 'suspended' => 'Suspended'])->default('active')->required()->native(false)
                    ->disabled(fn (?User $record) => $record !== null)
                    ->helperText('To suspend or reactivate an existing account use the action on the account page (a reason is recorded).'),
                Select::make('notification_preference')->label('Notification preference')->options(NotificationChannel::options())->default('email')->required()->native(false),
                Toggle::make('email_verified')->label('E-mail verified')->helperText('Verified contact points can receive sign-in codes and notifications.'),
                Toggle::make('phone_verified')->label('Phone verified'),
            ]),

            Section::make('Profile')->columns(['default' => 1, 'md' => 3])->collapsible()->schema([
                DatePicker::make('profile.date_of_birth')->label('Date of birth')->maxDate(today()->subYears(16))->native(false)->displayFormat('d M Y'),
                Select::make('profile.gender')->options(['male' => 'Male', 'female' => 'Female', 'other' => 'Other', 'prefer_not_to_say' => 'Prefer not to say'])->native(false),
                TextInput::make('profile.nationality')->maxLength(80),
                Select::make('profile.id_type')->label('ID type')->options(['emirates_id' => 'Emirates ID', 'passport' => 'Passport', 'visa' => 'Residence visa'])->native(false),
                TextInput::make('profile.id_number')->label('ID number')->maxLength(60),
                DatePicker::make('profile.id_expiry_date')->label('ID expiry date')->native(false)->displayFormat('d M Y'),
                TextInput::make('profile.address_line')->label('Address')->maxLength(255)->columnSpan(['md' => 3]),
                TextInput::make('profile.city')->label('City')->maxLength(80),
                TextInput::make('profile.country')->label('Country')->default('United Arab Emirates')->maxLength(80),
                TextInput::make('profile.emergency_contact_name')->label('Emergency contact name')->maxLength(120),
                TextInput::make('profile.emergency_contact_phone')->label('Emergency contact phone')->tel()->maxLength(32)->rules([$phoneRule])
                    ->dehydrateStateUsing(fn ($state) => filled($state) ? preg_replace('/[\s\-()]/', '', $state) : null),
            ]),

            Section::make('Landlord details')->columns(['default' => 1, 'md' => 2])->visible($isLandlord)->schema([
                Select::make('landlord.ownership_type')->label('Ownership type')->options(['individual' => 'Individual', 'company' => 'Company'])->default('individual')->required()->live()->native(false),
                Placeholder::make('verification_status')->label('Verification status')
                    ->content(fn (?User $record) => $record?->landlordDetail?->verification_status?->getLabel() ?? 'Pending (decided after creation by a verifier)'),
                TextInput::make('landlord.company_name')->label('Company name')->maxLength(160)
                    ->visible(fn (Get $get) => $get('landlord.ownership_type') === 'company')->required(fn (Get $get) => $get('landlord.ownership_type') === 'company'),
                TextInput::make('landlord.trade_license_number')->label('Trade licence number')->maxLength(80)
                    ->visible(fn (Get $get) => $get('landlord.ownership_type') === 'company')->required(fn (Get $get) => $get('landlord.ownership_type') === 'company'),
                DatePicker::make('landlord.trade_license_expiry')->label('Trade licence expiry')->native(false)->displayFormat('d M Y')
                    ->visible(fn (Get $get) => $get('landlord.ownership_type') === 'company'),
                TextInput::make('landlord.tax_registration_number')->label('Tax registration number')->maxLength(80)
                    ->visible(fn (Get $get) => $get('landlord.ownership_type') === 'company'),
                TextInput::make('landlord.iban')->label('IBAN')->maxLength(40)
                    ->dehydrateStateUsing(fn ($state) => filled($state) ? strtoupper(preg_replace('/\s+/', '', $state)) : null)
                    ->rules([fn () => function (string $a, $v, \Closure $fail) {
                        if (filled($v) && ! preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$/', strtoupper(preg_replace('/\s+/', '', $v)))) $fail('Enter a valid IBAN (e.g. AE070331234567890123456).');
                    }]),
                TextInput::make('landlord.bank_name')->label('Bank name')->maxLength(120),
                TextInput::make('landlord.properties_owned_estimate')->label('Approx. number of properties owned')->numeric()->minValue(0)->maxValue(100000),
                Textarea::make('landlord.about')->label('About')->rows(3)->maxLength(3000)->columnSpanFull(),
                Toggle::make('landlord.mark_verified')->label('Mark this landlord as verified now')->visible(fn (?User $record) => $record === null && ToolsKit::can('landlords.verify', auth()->user()))
                    ->helperText('Use this when you have already checked their documents. Otherwise leave off and use “Verify landlord” later.')->columnSpanFull(),
                Placeholder::make('verification_notes')->label('Latest verification note')->columnSpanFull()
                    ->content(fn (?User $record) => $record?->landlordDetail?->verification_notes ?: '—')->visible(fn (?User $record) => $record !== null),
                Placeholder::make('landlord_documents')->label('Documents on file')->columnSpanFull()->visible(fn (?User $record) => $record?->landlordDetail !== null)
                    ->content(fn (?User $record) => $record?->landlordDetail ? ToolsKit::attachmentLinks($record->landlordDetail->attachments) : '—'),
                FileUpload::make('landlord.documents')->label('Add verification documents')->multiple()->maxFiles(10)
                    ->disk('private')->visibility('private')->directory('landlord-documents')
                    ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png', 'image/webp'])->maxSize(10240)->columnSpanFull()
                    ->helperText('Title deed, trade licence, ID copy… PDF or image, up to 10 MB each. Stored privately.'),
            ]),

            Section::make('Tenant details')->columns(['default' => 1, 'md' => 2])->visible($isTenant)->schema([
                TextInput::make('tenant.occupation')->maxLength(120),
                TextInput::make('tenant.employer')->maxLength(160),
                TextInput::make('tenant.monthly_income')->label('Monthly income')->numeric()->minValue(0)->step(0.01)->prefix(app(\App\Services\SettingsService::class)->currency()),
                TextInput::make('tenant.household_size')->label('Household size')->numeric()->integer()->minValue(1)->maxValue(30)->default(1),
                TextInput::make('tenant.current_address')->label('Current address')->maxLength(255)->columnSpanFull(),
                Toggle::make('tenant.has_pets')->label('Has pets'),
                Textarea::make('tenant.rental_history_notes')->label('Rental history notes')->rows(3)->maxLength(3000)->columnSpanFull(),
            ]),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Account')->columns(['default' => 1, 'md' => 3])->schema([
                TextEntry::make('name'),
                TextEntry::make('roles_held')->label('Roles')->state(fn (User $r) => array_map(fn ($x) => $x->getLabel(), $r->heldRoles()))->badge(),
                TextEntry::make('status')->badge()->color(fn ($state) => $state === 'active' ? 'success' : 'danger')->formatStateUsing(fn ($state) => ucfirst($state)),
                TextEntry::make('email')->placeholder('—'),
                TextEntry::make('phone')->placeholder('—'),
                TextEntry::make('notification_preference')->label('Notifications')->formatStateUsing(fn ($state) => NotificationChannel::tryFrom($state)?->getLabel() ?? $state),
                TextEntry::make('email_verified_at')->label('E-mail verified')->dateTime('d M Y H:i')->placeholder('Not verified'),
                TextEntry::make('phone_verified_at')->label('Phone verified')->dateTime('d M Y H:i')->placeholder('Not verified'),
                TextEntry::make('last_login_at')->label('Last sign-in')->dateTime('d M Y H:i')->placeholder('Never'),
            ]),
            Section::make('Profile')->columns(['default' => 1, 'md' => 3])->collapsible()->schema([
                TextEntry::make('profile.date_of_birth')->label('Date of birth')->date('d M Y')->placeholder('—'),
                TextEntry::make('profile.gender')->label('Gender')->formatStateUsing(fn ($state) => $state ? str($state)->headline() : null)->placeholder('—'),
                TextEntry::make('profile.nationality')->label('Nationality')->placeholder('—'),
                TextEntry::make('profile.id_type')->label('ID type')->formatStateUsing(fn ($state) => $state ? str($state)->headline() : null)->placeholder('—'),
                TextEntry::make('profile.id_number')->label('ID number')->placeholder('—'),
                TextEntry::make('profile.id_expiry_date')->label('ID expiry')->date('d M Y')->placeholder('—'),
                TextEntry::make('profile.address_line')->label('Address')->placeholder('—'),
                TextEntry::make('profile.city')->label('City')->placeholder('—'),
                TextEntry::make('profile.country')->label('Country')->placeholder('—'),
                TextEntry::make('profile.emergency_contact_name')->label('Emergency contact')->placeholder('—'),
                TextEntry::make('profile.emergency_contact_phone')->label('Emergency phone')->placeholder('—'),
            ]),
            Section::make('Landlord details')->columns(['default' => 1, 'md' => 3])->visible(fn (User $r) => $r->landlordDetail !== null && $r->holdsRole(Role::Landlord))->schema([
                TextEntry::make('landlordDetail.verification_status')->label('Verification')->badge(),
                TextEntry::make('landlordDetail.ownership_type')->label('Ownership')->formatStateUsing(fn ($state) => ucfirst((string) $state)),
                TextEntry::make('landlordDetail.company_name')->label('Company')->placeholder('—'),
                TextEntry::make('landlordDetail.trade_license_number')->label('Trade licence')->placeholder('—'),
                TextEntry::make('landlordDetail.trade_license_expiry')->label('Licence expiry')->date('d M Y')->placeholder('—'),
                TextEntry::make('landlordDetail.tax_registration_number')->label('Tax no.')->placeholder('—'),
                TextEntry::make('landlordDetail.iban')->label('IBAN')->placeholder('—'),
                TextEntry::make('landlordDetail.bank_name')->label('Bank')->placeholder('—'),
                TextEntry::make('landlordDetail.verified_at')->label('Verified at')->dateTime('d M Y H:i')->placeholder('—'),
                TextEntry::make('landlordDetail.about')->label('About')->placeholder('—')->columnSpanFull(),
                TextEntry::make('landlordDetail.verification_notes')->label('Verification note')->placeholder('—')->columnSpanFull(),
                TextEntry::make('docs')->label('Documents')->state(fn (User $r) => ToolsKit::attachmentLinks($r->landlordDetail->attachments))->html()->columnSpanFull(),
            ]),
            Section::make('Tenant details')->columns(['default' => 1, 'md' => 3])->visible(fn (User $r) => $r->tenantDetail !== null && $r->holdsRole(Role::Tenant))->schema([
                TextEntry::make('tenantDetail.occupation')->label('Occupation')->placeholder('—'),
                TextEntry::make('tenantDetail.employer')->label('Employer')->placeholder('—'),
                TextEntry::make('tenantDetail.monthly_income')->label('Monthly income')->formatStateUsing(fn ($state) => $state === null ? null : ToolsKit::money($state))->placeholder('—'),
                TextEntry::make('tenantDetail.household_size')->label('Household size')->placeholder('—'),
                TextEntry::make('tenantDetail.has_pets')->label('Pets')->formatStateUsing(fn ($state) => $state ? 'Yes' : 'No'),
                TextEntry::make('tenantDetail.current_address')->label('Current address')->placeholder('—'),
                TextEntry::make('tenantDetail.rental_history_notes')->label('Rental history')->placeholder('—')->columnSpanFull(),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('email')->searchable()->placeholder('—'),
                TextColumn::make('phone')->searchable()->placeholder('—')->toggleable(),
                TextColumn::make('roles_held')->label('Roles')->state(fn (User $r) => array_map(fn ($x) => $x->getLabel(), $r->heldRoles()))->badge(),
                TextColumn::make('status')->badge()->color(fn ($state) => $state === 'active' ? 'success' : 'danger')->formatStateUsing(fn ($state) => ucfirst($state))->sortable(),
                TextColumn::make('landlordDetail.verification_status')->label('Landlord verification')->badge()->placeholder('—'),
                TextColumn::make('created_at')->label('Joined')->date('d M Y')->sortable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('role')->options(fn () => static::roleOptions())
                    ->query(fn (Builder $query, array $data) => filled($data['value']) ? $query->whereHas('roles', fn ($r) => $r->where('name', $data['value'])) : $query),
                SelectFilter::make('status')->options(['active' => 'Active', 'suspended' => 'Suspended']),
                SelectFilter::make('verification')->label('Landlord verification')->options(VerificationStatus::options())
                    ->query(fn (Builder $query, array $data) => filled($data['value']) ? $query->whereHas('landlordDetail', fn ($d) => $d->where('verification_status', $data['value'])) : $query),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
                static::suspendAction(),
            ]);
    }

    /** Suspend / reactivate with a reason, confirmation and audit entry. */
    public static function suspendAction(): Action
    {
        return Action::make('toggleStatus')
            ->label(fn (User $record) => $record->status === 'active' ? 'Suspend' : 'Reactivate')
            ->icon(fn (User $record) => $record->status === 'active' ? 'heroicon-o-no-symbol' : 'heroicon-o-play-circle')
            ->color(fn (User $record) => $record->status === 'active' ? 'danger' : 'success')
            ->visible(fn (User $record) => auth()->user()?->can('update', $record) && ! $record->is(auth()->user()))
            ->requiresConfirmation()
            ->modalHeading(fn (User $record) => ($record->status === 'active' ? 'Suspend ' : 'Reactivate ').$record->name)
            ->modalDescription(fn (User $record) => $record->status === 'active' ? 'The user will be unable to sign in until reactivated.' : 'The user will be able to sign in again.')
            ->schema([Textarea::make('reason')->required()->minLength(5)->maxLength(1000)->rows(3)->helperText('Recorded in the audit log.')])
            ->action(function (User $record, array $data) {
                abort_unless(auth()->user()?->can('update', $record) && ! $record->is(auth()->user()), 403);
                $new = $record->status === 'active' ? 'suspended' : 'active';
                $old = $record->status;
                $record->update(['status' => $new]);
                Audit::log($new === 'suspended' ? 'user.suspended' : 'user.reactivated', $record, ['status' => $old], ['status' => $new], $data['reason']);
                \Filament\Notifications\Notification::make()->success()->title($new === 'suspended' ? 'User suspended' : 'User reactivated')->send();
            });
    }

    public static function getRelations(): array
    {
        return [AuditHistoryRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListUsers::route('/'),
            'create' => CreateUser::route('/create'),
            'view' => ViewUser::route('/{record}'),
            'edit' => EditUser::route('/{record}/edit'),
        ];
    }
}
