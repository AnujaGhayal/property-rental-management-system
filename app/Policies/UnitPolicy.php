<?php

namespace App\Policies;

use App\Models\Unit;
use App\Models\User;
use App\Policies\Concerns\StaffChecks;

class UnitPolicy
{
    use StaffChecks;

    public function viewAny(User $u): bool { return $u->isLandlord() || $this->staff($u, 'units.manage'); }
    public function view(User $u, Unit $unit): bool { return $this->staff($u, 'units.manage') || ($u->isLandlord() && $unit->property->owner_id === $u->id); }
    public function create(User $u): bool { return $this->viewAny($u); }
    public function update(User $u, Unit $unit): bool { return $this->view($u, $unit); }
    public function delete(User $u, Unit $unit): bool { return $this->view($u, $unit) && ! $unit->rentals()->exists(); }
}
