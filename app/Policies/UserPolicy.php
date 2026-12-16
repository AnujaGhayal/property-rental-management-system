<?php

namespace App\Policies;

use App\Models\User;
use App\Policies\Concerns\StaffChecks;

class UserPolicy
{
    use StaffChecks;

    public function viewAny(User $u): bool { return $u->isSuperadmin() || $this->staff($u, 'landlords.manage') || $this->staff($u, 'tenants.manage'); }
    public function view(User $u, User $t): bool { return $u->id === $t->id || $this->manages($u, $t); }
    public function create(User $u): bool { return $this->viewAny($u); }
    public function update(User $u, User $t): bool { return $this->manages($u, $t); }
    public function delete(User $u, User $t): bool { return $u->id !== $t->id && $this->manages($u, $t); }

    /** Superadmin manages everyone but only Superadmin may touch Admin / Superadmin accounts; Admin manages Landlords and Tenants. */
    public function manages(User $actor, User $target): bool
    {
        if ($actor->isSuperadmin()) return true;
        if (! $actor->isAdmin()) return false;
        if ($target->isStaff()) return false;
        return ($target->isLandlord() && $actor->can('landlords.manage')) || ($target->isTenant() && $actor->can('tenants.manage'));
    }
}
