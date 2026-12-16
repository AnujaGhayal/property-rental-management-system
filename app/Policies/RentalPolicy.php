<?php

namespace App\Policies;

use App\Models\Rental;
use App\Models\User;
use App\Policies\Concerns\StaffChecks;

class RentalPolicy
{
    use StaffChecks;

    public function viewAny(User $u): bool { return $u->isLandlord() || $u->isTenant() || $this->staff($u, 'rentals.view'); }
    public function view(User $u, Rental $r): bool
    {
        return $this->staff($u, 'rentals.view') || ($u->isLandlord() && $r->landlord_id === $u->id) || ($u->isTenant() && $r->tenant_id === $u->id);
    }
    /** Midterm registration is an Admin/Superadmin action. */
    public function create(User $u): bool { return $this->staff($u, 'rentals.midterm'); }
    public function update(User $u, Rental $r): bool { return $this->staff($u, 'rentals.manage'); }
    public function delete(User $u, Rental $r): bool { return false; }
}
