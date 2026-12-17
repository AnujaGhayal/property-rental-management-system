<?php

namespace App\Policies;

use App\Models\RenewalRequest;
use App\Models\User;
use App\Policies\Concerns\StaffChecks;

class RenewalRequestPolicy
{
    use StaffChecks;

    public function viewAny(User $u): bool { return $u->isLandlord() || $u->isTenant() || $this->staff($u, 'renewals.manage'); }
    public function view(User $u, RenewalRequest $m): bool
    {
        return $this->staff($u, 'renewals.manage') || ($u->isLandlord() && $m->landlord_id === $u->id) || ($u->isTenant() && $m->tenant_id === $u->id);
    }
    /** Tenants submit for themselves; Admin / Superadmin may submit on behalf of a tenant. The service re-checks eligibility. */
    public function create(User $u): bool { return $u->isTenant() || $this->staff($u, 'renewals.manage'); }
    public function update(User $u, RenewalRequest $m): bool { return false; }
    public function delete(User $u, RenewalRequest $m): bool { return false; }
}
