<?php

namespace App\Policies;

use App\Enums\PropertyStatus;
use App\Models\Property;
use App\Models\User;
use App\Policies\Concerns\StaffChecks;

class PropertyPolicy
{
    use StaffChecks;

    public function viewAny(User $u): bool { return $u->isLandlord() || $this->staff($u, 'properties.manage'); }
    public function view(User $u, Property $p): bool { return $this->staff($u, 'properties.manage') || ($u->isLandlord() && $p->owner_id === $u->id); }
    public function create(User $u): bool { return $u->isLandlord() || $this->staff($u, 'properties.manage'); }
    /** Staff may edit any property, verified included (it stays verified); landlords only before verification. */
    public function update(User $u, Property $p): bool
    {
        if ($this->staff($u, 'properties.manage')) {
            return true;
        }

        return $p->status !== PropertyStatus::Verified && $u->isLandlord() && $p->owner_id === $u->id;
    }
    public function delete(User $u, Property $p): bool
    {
        if ($p->rentals()->exists()) return false;
        return $this->staff($u, 'properties.manage') || ($u->isLandlord() && $p->owner_id === $u->id && in_array($p->status, [PropertyStatus::Draft, PropertyStatus::Rejected], true));
    }
    public function verify(User $u, Property $p): bool { return $this->staff($u, 'properties.verify'); }
}
