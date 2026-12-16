<?php

namespace App\Filament\Pages;

use App\Enums\Role;
use App\Support\Audit;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role as RoleModel;
use Spatie\Permission\PermissionRegistrar;

/** Superadmin edits which permissions the Admin role holds (Landlord / Tenant access is ownership based, not permission based). */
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
        'landlords.verify' => 'Verify landlord profiles', 'properties.manage' => 'Manage all properties', 'properties.verify' => 'Verify properties', 'buildings.manage' => 'Manage all buildings',
        'units.manage' => 'Manage all units', 'rentals.view' => 'View all rentals', 'rentals.midterm' => 'Register Midterm rentals', 'rentals.manage' => 'Manage rentals (deposit, move-in, terminate…)',
        'applications.manage' => 'Handle rental applications', 'renewals.manage' => 'Handle renewal requests', 'midterm-requests.manage' => 'Handle mid-term change requests',
        'agreements.manage' => 'Manage agreements & templates', 'payments.manage' => 'Manage payments', 'reports.view' => 'View reports', 'audit.view' => 'View the audit log',
        'settings.manage' => 'Change system settings', 'permissions.manage' => 'Change permissions', 'approvals.intervene' => 'Decide approvals on behalf of others',
    ];

    public static function canAccess(): bool
    {
        $u = auth()->user();

        return (bool) $u && $u->isSuperadmin();
    }

    private function admin(): RoleModel
    {
        return RoleModel::findOrCreate(Role::Admin->value, 'web');
    }

    public function mount(): void
    {
        $this->form->fill(['permissions' => $this->admin()->permissions()->pluck('name')->all()]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            Section::make('Permissions of the Admin role')->description('Superadmin always has every permission. Landlords and Tenants only ever access their own records.')->schema([
                CheckboxList::make('permissions')->hiddenLabel()->columns(['default' => 1, 'md' => 2])->bulkToggleable()
                    ->options(collect(config('prms.permissions'))->mapWithKeys(fn ($p) => [$p => $p.' — '.(self::DESCRIPTIONS[$p] ?? '')])->all()),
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
            ->requiresConfirmation()->modalHeading('Change the Admin permissions?')->modalDescription('Admins gain or lose access immediately. This is recorded in the audit log.')
            ->schema([Textarea::make('reason')->label('Reason for the change')->required()->minLength(5)->maxLength(1000)->rows(3)])
            ->action(fn (array $data) => $this->save($data['reason']));
    }

    public function save(string $reason): void
    {
        abort_unless(static::canAccess(), 403);
        $selected = array_values(array_intersect((array) ($this->form->getState()['permissions'] ?? []), config('prms.permissions')));
        $role = $this->admin();
        $old = $role->permissions()->pluck('name')->sort()->values()->all();
        $new = collect($selected)->sort()->values()->all();
        if ($old === $new) {
            Notification::make()->info()->title('Nothing changed')->send();

            return;
        }
        foreach (config('prms.permissions') as $p) Permission::findOrCreate($p, 'web');
        $role->syncPermissions($selected);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Audit::log('permissions.updated', null, ['admin' => $old], ['admin' => $new, 'added' => array_values(array_diff($new, $old)), 'removed' => array_values(array_diff($old, $new))], trim($reason));
        Notification::make()->success()->title('Permissions updated')->send();
    }
}
