<?php

namespace App\Policies;

use App\Models\Payment;
use App\Models\User;
use App\Policies\Concerns\StaffChecks;

class PaymentPolicy
{
    use StaffChecks;

    public function viewAny(User $u): bool { return $u->isLandlord() || $u->isTenant() || $this->staff($u, 'payments.manage'); }
    public function view(User $u, Payment $p): bool
    {
        return $this->staff($u, 'payments.manage') || $p->rental->landlord_id === $u->id || $p->rental->tenant_id === $u->id;
    }
    public function create(User $u): bool { return false; }
    public function update(User $u, Payment $p): bool { return false; }
    public function delete(User $u, Payment $p): bool { return false; }
}
