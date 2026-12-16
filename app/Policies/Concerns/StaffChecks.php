<?php

namespace App\Policies\Concerns;

use App\Models\User;

trait StaffChecks
{
    /** Superadmin always; Admin only with the named permission. */
    protected function staff(User $u, string $permission): bool
    {
        return $u->isSuperadmin() || ($u->isAdmin() && $u->can($permission));
    }
}
