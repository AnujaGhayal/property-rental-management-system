<?php

namespace App\Policies;

use App\Models\AuditLog;
use App\Models\User;

class AuditLogPolicy
{
    public function viewAny(User $u): bool { return $u->isSuperadmin() || ($u->isAdmin() && $u->can('audit.view')); }
    public function view(User $u, AuditLog $l): bool { return $this->viewAny($u); }
    public function create(User $u): bool { return false; }
    public function update(User $u, AuditLog $l): bool { return false; }
    public function delete(User $u, AuditLog $l): bool { return false; }
}
