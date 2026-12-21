<?php

namespace App\Filament\Pages;

use App\Enums\VerificationStatus;
use App\Filament\Support\Service;
use App\Filament\Support\Ui;
use App\Filament\Support\Viewer;
use App\Models\User;
use App\Services\AttachmentService;
use App\Services\SettingsService;
use App\Services\VerificationService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;

/** Every user edits ONLY their own record. Contact changes (e-mail / phone) are out of scope here. */
class MyProfile extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserCircle;
    protected static string|\UnitEnum|null $navigationGroup = 'Account';
    protected static ?string $navigationLabel = 'My profile';
    protected static ?string $title = 'My profile';
    protected static ?string $slug = 'my-profile';
    protected static ?int $navigationSort = 100;

    public ?array $data = [];

    public static function canAccess(): bool { return auth()->check(); }

    public function mount(): void
    {
        $u = $this->me();
        $p = $u->profile;
        $l = $u->landlordDetail;
        $t = $u->tenantDetail;
        $this->form->fill([
            'name' => $u->name, 'notification_preference' => config('prms.sms_enabled') ? ($u->notification_preference ?: 'email') : 'email',
            'date_of_birth' => $p?->date_of_birth?->toDateString(), 'gender' => $p?->gender, 'nationality' => $p?->nationality, 'id_type' => $p?->id_type, 'id_number' => $p?->id_number,
            'id_expiry_date' => $p?->id_expiry_date?->toDateString(), 'address_line' => $p?->address_line, 'city' => $p?->city, 'country' => $p?->country ?: 'United Arab Emirates',
            'emergency_contact_name' => $p?->emergency_contact_name, 'emergency_contact_phone' => $p?->emergency_contact_phone,
            'landlord' => $l ? $l->only(['ownership_type', 'company_name', 'trade_license_number', 'tax_registration_number', 'iban', 'bank_name', 'properties_owned_estimate', 'about']) + ['trade_license_expiry' => $l->trade_license_expiry?->toDateString()] : ['ownership_type' => 'individual'],
            'tenant' => $t ? $t->only(['occupation', 'employer', 'monthly_income', 'household_size', 'current_address', 'has_pets', 'rental_history_notes']) : ['household_size' => 1, 'has_pets' => false],
        ]);
    }

    private function me(): User { return auth()->user()->fresh(['profile', 'landlordDetail', 'tenantDetail']); }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])->id('form')->livewireSubmitHandler('save')
                ->footer([Actions::make([Action::make('save')->label('Save changes')->submit('save')->keyBindings(['mod+s'])])->key('form-actions')]),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            ...array_map(fn (\App\Enums\Role $role) => Action::make('add_role_'.$role->value)
                ->label($role === \App\Enums\Role::Landlord ? 'Also use this account as a landlord' : 'Also use this account as a tenant')
                ->icon('heroicon-o-user-plus')->color('gray')
                ->visible(function () use ($role) {
                    $u = auth()->user();
                    // tenants and landlords can add the other role themselves; staff roles are only ever granted by a Superadmin
                    return $u && ! $u->holdsRole($role) && ! $u->holdsRole(\App\Enums\Role::Admin) && ! $u->holdsRole(\App\Enums\Role::Superadmin);
                })
                ->requiresConfirmation()->modalHeading('Add the '.$role->getLabel().' role to your account?')
                ->modalDescription($role === \App\Enums\Role::Landlord
                    ? 'You keep the same sign-in. You will choose Tenant or Landlord when you sign in, or switch from your account menu. A landlord profile must be verified by the administrators before you can list properties.'
                    : 'You keep the same sign-in. You will choose Tenant or Landlord when you sign in, or switch from your account menu.')
                ->action(function () use ($role) {
                    $u = auth()->user();
                    abort_unless($u && ! $u->holdsRole($role) && ! $u->isStaff(), 403);
                    DB::transaction(function () use ($u, $role) {
                        $u->assignRole($role->value);
                        $role === \App\Enums\Role::Landlord ? $u->landlordDetail()->firstOrCreate([]) : $u->tenantDetail()->firstOrCreate([], ['household_size' => 1]);
                        \App\Support\Audit::log('user.role_added', $u, null, ['role' => $role->value], 'Self-service', $u);
                    });
                    Notification::make()->success()->title($role->getLabel().' role added')->body('Use “Switch to '.$role->getLabel().'” in your account menu (top right) to start using it.')->send();
                }), [\App\Enums\Role::Landlord, \App\Enums\Role::Tenant]),
            Action::make('submit_verification')->label('Submit for verification')->icon('heroicon-o-shield-check')->color('success')
                ->visible(function () {
                    $u = auth()->user();
                    $d = $u?->landlordDetail;
                    return $u?->isLandlord() && $d && $d->verification_status !== VerificationStatus::Verified
                        && ! \App\Models\ApprovalRequest::where('subject_type', $d->getMorphClass())->where('subject_id', $d->id)->where('status', 'pending')->where('expires_at', '>', now())->exists();
                })
                ->requiresConfirmation()->modalHeading('Submit your profile for verification?')
                ->modalDescription('Your current profile and documents are saved and sent to the administrators. You will be notified of the outcome.')
                ->action(function () {
                    $this->save(false);
                    Service::run(fn () => app(VerificationService::class)->submitLandlord($this->me()), 'Submitted for verification');
                }),
        ];
    }

    public function form(Schema $schema): Schema
    {
        $isLandlord = Viewer::is('landlord');
        $isTenant = Viewer::is('tenant');
        $cur = app(SettingsService::class)->currency();

        return $schema->statePath('data')->components([
            Tabs::make('profile')->persistTabInQueryString()->columnSpanFull()->tabs([
                Tab::make('Personal')->icon('heroicon-o-user')->columns(['default' => 1, 'md' => 2])->schema([
                    TextInput::make('name')->label('Full name')->required()->maxLength(160)->minLength(3)->rule(new \App\Rules\PersonName, fn ($state) => trim((string) $state) !== (string) auth()->user()?->name)->helperText('Use your legal name — it must match when you sign agreements.'),
                    DatePicker::make('date_of_birth')->label('Date of birth')->native(false)->maxDate(today()->subYears(16))->minDate(today()->subYears(120))->displayFormat('d M Y'),
                    Select::make('gender')->options(['male' => 'Male', 'female' => 'Female', 'other' => 'Other', 'prefer_not_to_say' => 'Prefer not to say']),
                    TextInput::make('nationality')->maxLength(80),
                    Select::make('id_type')->label('ID type')->options(['emirates_id' => 'Emirates ID', 'passport' => 'Passport', 'visa' => 'Residence visa'])->required($isLandlord),
                    TextInput::make('id_number')->label('ID number')->maxLength(60)->required($isLandlord)->rule(new \App\Rules\EmiratesId, fn (Get $get) => $get('id_type') === 'emirates_id'),
                    DatePicker::make('id_expiry_date')->label('ID expiry date')->native(false)->displayFormat('d M Y'),
                    TextInput::make('address_line')->label('Address')->maxLength(255)->columnSpanFull(),
                    TextInput::make('city')->maxLength(80),
                    TextInput::make('country')->maxLength(80),
                    TextInput::make('emergency_contact_name')->label('Emergency contact name')->maxLength(120)->rule(new \App\Rules\PersonName),
                    TextInput::make('emergency_contact_phone')->label('Emergency contact phone')->tel()->maxLength(32)->rule(new \App\Rules\InternationalPhone)->dehydrateStateUsing(fn ($state) => filled($state) ? \App\Services\OtpService::normalise($state) : null),
                ]),
                Tab::make('Landlord details')->icon('heroicon-o-building-office')->visible($isLandlord)->columns(['default' => 1, 'md' => 2])->schema([
                    Html::make(function () {
                        $d = auth()->user()?->landlordDetail;
                        if (! $d) return Ui::note('No landlord profile yet.');
                        return Ui::kv(['Verification status' => $d->verification_status->getLabel(), 'Reviewer notes' => $d->verification_notes, 'Verified on' => $d->verified_at?->format('d M Y')]);
                    })->columnSpanFull(),
                    Select::make('landlord.ownership_type')->label('Ownership type')->required()->live()->options(['individual' => 'Individual', 'company' => 'Company']),
                    TextInput::make('landlord.company_name')->label('Company name')->maxLength(160)->visible(fn (Get $get) => $get('landlord.ownership_type') === 'company')->required(fn (Get $get) => $get('landlord.ownership_type') === 'company'),
                    TextInput::make('landlord.trade_license_number')->label('Trade licence number')->maxLength(80)->visible(fn (Get $get) => $get('landlord.ownership_type') === 'company')->required(fn (Get $get) => $get('landlord.ownership_type') === 'company'),
                    DatePicker::make('landlord.trade_license_expiry')->label('Trade licence expiry')->native(false)->visible(fn (Get $get) => $get('landlord.ownership_type') === 'company'),
                    TextInput::make('landlord.tax_registration_number')->label('Tax registration number')->maxLength(80),
                    TextInput::make('landlord.bank_name')->label('Bank')->maxLength(120),
                    TextInput::make('landlord.iban')->label('IBAN')->maxLength(40)->dehydrateStateUsing(fn ($state) => $state ? strtoupper(preg_replace('/\s+/', '', $state)) : null)
                        ->rule('regex:/^[A-Za-z]{2}\d{2}[A-Za-z0-9 ]{11,34}$/')->validationMessages(['regex' => 'Enter a valid IBAN (e.g. AE07 0331 2345 6789 0123 456).'])->helperText('Used for rent payouts. Never shared with tenants.'),
                    TextInput::make('landlord.properties_owned_estimate')->label('Approximate number of properties owned')->numeric()->integer()->minValue(0)->maxValue(100000),
                    Textarea::make('landlord.about')->label('About you / your portfolio')->rows(4)->maxLength(3000)->columnSpanFull(),
                    FileUpload::make('landlord_documents')->label('Ownership / ID documents')->multiple()->maxFiles(10)->disk('private')->visibility('private')->directory('landlord_documents/'.date('Y/m'))
                        ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png', 'image/webp'])->maxSize(10240)->columnSpanFull()
                        ->helperText('Title deeds, trade licence, ID copy. PDF or image, up to 10 MB each.')->dehydrated(true),
                    Html::make(fn () => ($d = auth()->user()?->landlordDetail) ? new HtmlString('<div class="font-medium mb-1">Already uploaded</div>'.Ui::attachments($d, 'landlord_documents')) : '')->columnSpanFull(),
                ]),
                Tab::make('Tenant details')->icon('heroicon-o-briefcase')->visible($isTenant)->columns(['default' => 1, 'md' => 2])->schema([
                    TextInput::make('tenant.occupation')->label('Occupation')->maxLength(120),
                    TextInput::make('tenant.employer')->label('Employer')->maxLength(160),
                    TextInput::make('tenant.monthly_income')->label('Monthly income')->numeric()->minValue(0)->step(0.01)->maxValue(9999999999.99)->rule('decimal:0,2')->prefix($cur),
                    TextInput::make('tenant.household_size')->label('Household size')->numeric()->integer()->minValue(1)->maxValue(30)->required(),
                    TextInput::make('tenant.current_address')->label('Current address')->maxLength(255)->columnSpanFull(),
                    Toggle::make('tenant.has_pets')->label('I have pets'),
                    Textarea::make('tenant.rental_history_notes')->label('Rental history')->rows(3)->maxLength(3000)->columnSpanFull()->helperText('Previous landlords, reasons for moving, references.'),
                ]),
                Tab::make('Notifications & contact')->icon('heroicon-o-bell')->schema([
                    Html::make(function () {
                        $u = auth()->user();
                        $badge = fn ($ok) => '<span class="ms-2 rounded-full px-2 py-0.5 text-xs '.($ok ? 'bg-green-100 text-green-800' : 'bg-amber-100 text-amber-800').'">'.($ok ? 'Verified' : 'Not verified').'</span>';
                        return new HtmlString('<div class="space-y-1 text-sm"><div><span class="text-gray-500">E-mail:</span> '.e($u->email ?: '—').($u->email ? $badge($u->email_verified_at) : '').'</div>'
                            .'<div><span class="text-gray-500">Phone:</span> '.e($u->phone ?: '—').($u->phone ? $badge($u->phone_verified_at) : '').'</div>'
                            .'<div class="text-gray-500">Contact details cannot be changed here. They are verified by a one-time code and changing them is handled separately.</div></div>');
                    }),
                    Radio::make('notification_preference')->label('How should we notify you?')->required()
                        ->options(config('prms.sms_enabled') ? ['email' => 'E-mail', 'sms' => 'SMS', 'both' => 'E-mail and SMS'] : ['email' => 'E-mail'])
                        ->descriptions(['email' => 'Messages and approval links are sent to your verified e-mail.', 'sms' => 'Short text messages to your verified phone. Requires a verified phone number.', 'both' => 'Both channels. Requires a verified phone number.'])
                        ->helperText('You always get notifications in the portal inbox. If the chosen channel is unavailable we fall back to a verified contact.')
                        ->rule(fn () => function (string $attribute, $value, \Closure $fail) {
                            if (in_array($value, ['sms', 'both'], true) && ! auth()->user()?->phone_verified_at) $fail('SMS notifications need a verified phone number.');
                        }),
                ]),
            ]),
        ]);
    }

    public function save(bool $notify = true): void
    {
        $data = $this->form->getState();
        $u = auth()->user(); // only ever the signed-in user

        DB::transaction(function () use ($u, $data) {
            $u->update(['name' => $data['name'], 'notification_preference' => $data['notification_preference']]);
            $u->profile()->updateOrCreate([], collect($data)->only(['date_of_birth', 'gender', 'nationality', 'id_type', 'id_number', 'id_expiry_date', 'address_line', 'city', 'country', 'emergency_contact_name', 'emergency_contact_phone'])->map(fn ($v) => $v === '' ? null : $v)->all());
            if ($u->isLandlord() && isset($data['landlord'])) {
                $d = $u->landlordDetail()->firstOrCreate([], ['ownership_type' => 'individual']);
                $fields = collect($data['landlord'])->map(fn ($v) => $v === '' ? null : $v)->all();
                if (($fields['ownership_type'] ?? null) !== 'company') $fields = array_merge($fields, ['company_name' => null, 'trade_license_number' => null, 'trade_license_expiry' => null]);
                $d->update($fields);
                if (! empty($data['landlord_documents'])) app(AttachmentService::class)->attachStored($d, $data['landlord_documents'], 'landlord_documents', $u);
            }
            if ($u->isTenant() && isset($data['tenant'])) {
                $u->tenantDetail()->updateOrCreate([], collect($data['tenant'])->map(fn ($v) => $v === '' ? null : $v)->put('household_size', (int) ($data['tenant']['household_size'] ?? 1))->put('has_pets', (bool) ($data['tenant']['has_pets'] ?? false))->all());
            }
        });
        $this->form->fill(array_merge($this->data, ['landlord_documents' => []]));
        if ($notify) Notification::make()->success()->title('Profile saved')->send();
    }
}
