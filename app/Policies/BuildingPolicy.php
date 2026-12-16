<?php

namespace App\Policies;

use App\Models\Building;
use App\Models\User;
use App\Policies\Concerns\StaffChecks;

class BuildingPolicy
{
    use StaffChecks;

    public function viewAny(User $u): bool { return $u->isLandlord() || $this->staff($u, 'buildings.manage'); }
    public function view(User $u, Building $b): bool { return $this->staff($u, 'buildings.manage') || ($u->isLandlord() && $b->property->owner_id === $u->id); }
    public function create(User $u): bool { return $this->viewAny($u); }
    public function update(User $u, Building $b): bool { return $this->view($u, $b); }
    public function delete(User $u, Building $b): bool { return $this->view($u, $b) && ! $b->units()->exists(); }
}
