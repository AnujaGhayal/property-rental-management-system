<?php

namespace Database\Seeders;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Database\Seeder;
use Spatie\Permission\PermissionRegistrar;

/** Creates the designated OTP-only staff accounts without replacing any existing account roles. */
class StaffAccountsSeeder extends Seeder
{
    /**
     * Permissions a designated Admin account starts with (Admin permissions are assigned per account).
     * Settings, permissions, admin management and the audit log stay Superadmin-only unless granted.
     *
     * @var list<string>
     */
    private const DEFAULT_ADMIN_PERMISSIONS = [
        'landlords.manage', 'tenants.manage', 'landlords.verify', 'properties.manage', 'properties.verify', 'units.manage',
        'rentals.view', 'rentals.midterm', 'rentals.manage', 'applications.manage', 'renewals.manage', 'midterm-requests.manage',
        'agreements.manage', 'payments.manage', 'reports.view', 'approvals.intervene',
    ];

    public function run(): void
    {
        $accounts = [
            ['email' => 'speradmin@gmail.com', 'name' => 'PRMS Superadmin', 'role' => Role::Superadmin],
            ['email' => 'admin@gmail.com', 'name' => 'PRMS Admin', 'role' => Role::Admin],
        ];

        foreach ($accounts as $account) {
            $user = User::firstOrCreate(
                ['email' => $account['email']],
                ['name' => $account['name'], 'email_verified_at' => now(), 'status' => 'active', 'notification_preference' => 'email'],
            );

            $user->assignRole($account['role']->value);

            if ($account['role'] === Role::Admin && $user->wasRecentlyCreated) {
                $user->givePermissionTo(array_values(array_intersect(self::DEFAULT_ADMIN_PERMISSIONS, config('prms.permissions'))));
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
