<?php

namespace Database\Seeders;

use App\Enums\Role;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role as RoleModel;
use Spatie\Permission\PermissionRegistrar;

/** Creates exactly the four roles and the permission catalogue. Safe to re-run. */
class RolesAndPermissionsSeeder extends Seeder
{
    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        foreach (config('prms.permissions') as $p) Permission::findOrCreate($p, 'web');
        foreach (Role::cases() as $r) RoleModel::findOrCreate($r->value, 'web');

        RoleModel::findByName('superadmin', 'web')->syncPermissions(Permission::all());
        $admin = RoleModel::findByName('admin', 'web');
        if ($admin->permissions()->count() === 0) $admin->syncPermissions(config('prms.admin_permissions')); // keep Superadmin edits on re-seed
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
