<?php

namespace App\Policies;

use App\Models\PropertySubmission;
use App\Models\User;
use App\Policies\Concerns\StaffChecks;

class PropertySubmissionPolicy
{
    use StaffChecks;

    public function viewAny(User $u): bool { return $u->isTenant() || $u->isLandlord() || $this->staff($u, 'properties.manage'); }
    public function view(User $u, PropertySubmission $s): bool
    {
        return $this->staff($u, 'properties.manage') || $s->tenant_id === $u->id || $s->landlord_id === $u->id;
    }
    public function create(User $u): bool { return $u->isTenant(); }
    public function update(User $u, PropertySubmission $s): bool { return false; }
    public function delete(User $u, PropertySubmission $s): bool { return false; }
}
