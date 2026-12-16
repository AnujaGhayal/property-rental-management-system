<?php

namespace App\Policies;

use App\Models\Instalment;
use App\Models\User;
use App\Policies\Concerns\StaffChecks;

class InstalmentPolicy
{
    use StaffChecks;

    public function viewAny(User $u): bool { return $u->isLandlord() || $u->isTenant() || $this->staff($u, 'payments.manage'); }
    public function view(User $u, Instalment $i): bool
    {
        return $this->staff($u, 'payments.manage') || $i->rental->landlord_id === $u->id || $i->rental->tenant_id === $u->id;
    }
    public function create(User $u): bool { return false; }
    public function update(User $u, Instalment $i): bool { return false; }
    public function delete(User $u, Instalment $i): bool { return false; }
    public function pay(User $u, Instalment $i): bool { return $u->isTenant() && $i->rental->tenant_id === $u->id && $i->isPayable(); }
}
