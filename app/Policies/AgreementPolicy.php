<?php

namespace App\Policies;

use App\Models\Agreement;
use App\Models\User;
use App\Policies\Concerns\StaffChecks;

class AgreementPolicy
{
    use StaffChecks;

    public function viewAny(User $u): bool { return $u->isLandlord() || $u->isTenant() || $this->staff($u, 'agreements.manage'); }
    public function view(User $u, Agreement $a): bool
    {
        return $this->staff($u, 'agreements.manage') || $a->rental->landlord_id === $u->id || $a->rental->tenant_id === $u->id;
    }
    public function create(User $u): bool { return false; }
    public function update(User $u, Agreement $a): bool { return false; }   // signed versions are immutable; new versions come from services
    public function delete(User $u, Agreement $a): bool { return false; }
}
