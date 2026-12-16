<?php

namespace App\Policies;

use App\Models\AgreementTemplate;
use App\Models\User;

class AgreementTemplatePolicy
{
    public function viewAny(User $u): bool { return $u->isSuperadmin() || ($u->isAdmin() && $u->can('agreements.manage')); }
    public function view(User $u, AgreementTemplate $t): bool { return $this->viewAny($u); }
    public function create(User $u): bool { return $this->viewAny($u); }
    public function update(User $u, AgreementTemplate $t): bool { return $this->viewAny($u); }
    public function delete(User $u, AgreementTemplate $t): bool { return $u->isSuperadmin(); }
}
