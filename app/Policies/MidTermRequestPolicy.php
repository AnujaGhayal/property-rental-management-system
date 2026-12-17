<?php

namespace App\Policies;

use App\Models\MidTermRequest;
use App\Models\User;
use App\Policies\Concerns\StaffChecks;

class MidTermRequestPolicy
{
    use StaffChecks;

    public function viewAny(User $u): bool { return $u->isLandlord() || $u->isTenant() || $this->staff($u, 'midterm-requests.manage'); }
    public function view(User $u, MidTermRequest $m): bool
    {
        return $this->staff($u, 'midterm-requests.manage') || ($u->isLandlord() && $m->landlord_id === $u->id) || ($u->isTenant() && $m->tenant_id === $u->id);
    }
    /** Tenants submit for themselves; Admin / Superadmin may submit on behalf of a tenant. The service re-checks eligibility. */
    public function create(User $u): bool { return $u->isTenant() || $this->staff($u, 'midterm-requests.manage'); }
    public function update(User $u, MidTermRequest $m): bool { return false; }
    public function delete(User $u, MidTermRequest $m): bool { return false; }
}
