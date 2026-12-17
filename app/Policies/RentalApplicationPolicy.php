<?php

namespace App\Policies;

use App\Models\RentalApplication;
use App\Models\User;
use App\Policies\Concerns\StaffChecks;

class RentalApplicationPolicy
{
    use StaffChecks;

    public function viewAny(User $u): bool { return $u->isLandlord() || $u->isTenant() || $this->staff($u, 'applications.manage'); }
    public function view(User $u, RentalApplication $m): bool
    {
        return $this->staff($u, 'applications.manage') || ($u->isLandlord() && $m->landlord_id === $u->id) || ($u->isTenant() && $m->tenant_id === $u->id);
    }
    /** Tenants submit for themselves; Admin / Superadmin may submit on behalf of a tenant. The service re-checks eligibility. */
    public function create(User $u): bool { return $u->isTenant() || $this->staff($u, 'applications.manage'); }
    public function update(User $u, RentalApplication $m): bool { return false; }
    public function delete(User $u, RentalApplication $m): bool { return false; }
}
