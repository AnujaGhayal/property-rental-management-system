<?php

use App\Enums\Role;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role as RoleModel;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    private const BACKUP_TABLE = 'prms_admin_role_permissions_backup';

    public function up(): void
    {
        $adminRole = RoleModel::query()->where('name', Role::Admin->value)->where('guard_name', 'web')->first();
        if (! $adminRole) {
            return;
        }

        $rolePermissionIds = $adminRole->permissions()->pluck('permissions.id')->all();

        Schema::create(self::BACKUP_TABLE, function (Blueprint $table): void {
            $table->unsignedBigInteger('permission_id')->primary();
        });

        if ($rolePermissionIds !== []) {
            DB::table(self::BACKUP_TABLE)->insert(array_map(
                fn (int $permissionId): array => ['permission_id' => $permissionId],
                $rolePermissionIds,
            ));
        }

        $rolePermissionNames = $adminRole->permissions()->pluck('name')->all();

        User::role(Role::Admin->value)->get()->each(function (User $admin) use ($rolePermissionNames): void {
            $admin->syncPermissions(array_values(array_unique(array_merge(
                $admin->getDirectPermissions()->pluck('name')->all(),
                $rolePermissionNames,
            ))));
        });

        $adminRole->syncPermissions([]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        if (! Schema::hasTable(self::BACKUP_TABLE)) {
            return;
        }

        $adminRole = RoleModel::query()->where('name', Role::Admin->value)->where('guard_name', 'web')->first();
        if (! $adminRole) {
            Schema::drop(self::BACKUP_TABLE);

            return;
        }

        $permissionIds = DB::table(self::BACKUP_TABLE)->pluck('permission_id')->all();
        $adminRole->syncPermissions($permissionIds);
        Schema::drop(self::BACKUP_TABLE);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
