<?php

namespace App\Filament\Pages;

use App\Enums\Role;
use App\Models\User;
use App\Support\Audit;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/** Superadmin assigns permissions to each Admin account individually. */
class ManagePermissions extends Page
{
    protected static string|\UnitEnum|null $navigationGroup = 'Administration';
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-shield-check';
    protected static ?int $navigationSort = 15;
    protected static ?string $navigationLabel = 'Admin permissions';
    protected static ?string $title = 'Admin permissions';
    protected static ?string $slug = 'permissions';

    public ?array $data = [];

    public const DESCRIPTIONS = [
        'users.manage' => 'Manage user accounts', 'admins.manage' => 'Manage Admin accounts', 'landlords.manage' => 'Create / edit / suspend landlords', 'tenants.manage' => 'Create / edit / suspend tenants',
        'landlords.verify' => 'Verify landlord profiles', 'properties.manage' => 'Manage all properties', 'properties.verify' => 'Verify properties',
        'units.manage' => 'Manage all units', 'rentals.view' => 'View all rentals', 'rentals.midterm' => 'Register Midterm rentals', 'rentals.manage' => 'Manage rentals (deposit, move-in, terminate)',
        'applications.manage' => 'Handle rental applications', 'renewals.manage' => 'Handle renewal requests', 'midterm-requests.manage' => 'Handle mid-term change requests',
        'agreements.manage' => 'Manage agreements & templates', 'payments.manage' => 'Manage payments', 'reports.view' => 'View reports', 'audit.view' => 'View the audit log',
        'settings.manage' => 'Change system settings', 'permissions.manage' => 'Change permissions', 'approvals.intervene' => 'Decide approvals on behalf of others',
    ];

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->isSuperadmin();
    }

    public function mount(): void
    {
        $this->form->fill(['admin_user_id' => null, 'permissions' => []]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            Section::make('Select Admin')->description('Permissions are assigned separately to each Admin account. Superadmin always has every permission; landlord and tenant access remains limited to their own records.')
                ->columnSpanFull()->schema([
                    Select::make('admin_user_id')->label('Admin account')->required()->searchable()->native(false)->live()
                        ->options(fn () => User::role(Role::Admin->value)->orderBy('name')->get()->mapWithKeys(fn (User $user) => [$user->id => $user->name.' ('.$user->email.')'])->all())
                        ->afterStateUpdated(function ($state, Set $set) {
                            $admin = $state ? User::role(Role::Admin->value)->find($state) : null;
                            $set('permissions', array_values(array_intersect(
                                $admin?->getDirectPermissions()->pluck('name')->all() ?? [],
                                config('prms.permissions', []),
                            )));
                        })
                        ->helperText('Choose an Admin to view and change that account’s permissions.'),
                ]),
            Section::make('Permissions for selected Admin')->description('These permissions apply only to the selected account.')
                ->columnSpanFull()->schema([
                    CheckboxList::make('permissions')->hiddenLabel()->columns(['default' => 1, 'md' => 2])->bulkToggleable()
                        ->afterStateHydrated(fn (CheckboxList $component, $state) => $component->state(array_values(array_intersect(
                            (array) $state,
                            config('prms.permissions', []),
                        ))))
                        ->disabled(fn ($get) => blank($get('admin_user_id')))
                        ->options(collect(config('prms.permissions'))->mapWithKeys(fn ($permission) => [$permission => $permission.' - '.(self::DESCRIPTIONS[$permission] ?? '')])->all()),
                ]),
        ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])->id('form')->footer([Actions::make([$this->saveAction()])]),
        ]);
    }

    public function saveAction(): Action
    {
        return Action::make('save')->label('Save permissions')->icon('heroicon-o-check')->color('danger')
            ->disabled(fn () => blank($this->data['admin_user_id'] ?? null))
            ->requiresConfirmation()->modalHeading('Change this Admin’s permissions?')->modalDescription('Only the selected Admin account is affected. Changes apply immediately and are recorded in the audit log.')
            ->schema([Textarea::make('reason')->label('Reason for the change')->required()->minLength(5)->maxLength(1000)->rows(3)])
            ->action(fn (array $data) => $this->save($data['reason']));
    }

    public function save(string $reason): void
    {
        abort_unless(static::canAccess(), 403);
        $state = $this->form->getState();
        $admin = User::role(Role::Admin->value)->findOrFail((int) ($state['admin_user_id'] ?? 0));
        $selected = array_values(array_intersect((array) ($state['permissions'] ?? []), config('prms.permissions')));
        $old = $admin->getDirectPermissions()->pluck('name')->sort()->values()->all();
        $new = collect($selected)->sort()->values()->all();

        if ($old === $new) {
            Notification::make()->info()->title('Nothing changed')->send();

            return;
        }

        foreach (config('prms.permissions') as $permission) Permission::findOrCreate($permission, 'web');
        $admin->syncPermissions($selected);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Audit::log('permissions.updated', $admin, ['permissions' => $old], [
            'permissions' => $new,
            'added' => array_values(array_diff($new, $old)),
            'removed' => array_values(array_diff($old, $new)),
        ], trim($reason));
        Notification::make()->success()->title('Admin permissions updated')->body('Changes were saved for '.$admin->name.'.')->send();
    }
}
