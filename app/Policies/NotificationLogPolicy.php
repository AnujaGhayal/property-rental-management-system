<?php

namespace App\Policies;

use App\Models\NotificationLog;
use App\Models\User;
use App\Policies\Concerns\StaffChecks;

class NotificationLogPolicy
{
    use StaffChecks;

    public function viewAny(User $u): bool { return true; }
    public function view(User $u, NotificationLog $n): bool { return $n->user_id === $u->id || $u->isSuperadmin(); }
    public function create(User $u): bool { return false; }
    public function update(User $u, NotificationLog $n): bool { return $n->user_id === $u->id; }
    public function delete(User $u, NotificationLog $n): bool { return false; }
}
