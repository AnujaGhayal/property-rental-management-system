<?php

namespace Tests\Concerns;

use App\Models\User;
use Spatie\Permission\PermissionRegistrar;

/** Admin permissions are assigned per account, so test Admins get a realistic default set directly. */
trait GrantsAdminPermissions
{
    /** @var list<string> */
    protected array $defaultAdminPermissions = [
        'landlords.manage', 'tenants.manage', 'landlords.verify', 'properties.manage', 'properties.verify', 'units.manage',
        'rentals.view', 'rentals.midterm', 'rentals.manage', 'applications.manage', 'renewals.manage', 'midterm-requests.manage',
        'agreements.manage', 'payments.manage', 'reports.view', 'approvals.intervene',
    ];

    protected function grantDefaultAdminPermissions(User $admin): void
    {
        $admin->givePermissionTo(array_values(array_intersect($this->defaultAdminPermissions, config('prms.permissions'))));
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
