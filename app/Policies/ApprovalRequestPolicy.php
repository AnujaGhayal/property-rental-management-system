<?php

namespace App\Policies;

use App\Models\ApprovalRequest;
use App\Models\User;
use App\Policies\Concerns\StaffChecks;

class ApprovalRequestPolicy
{
    use StaffChecks;

    public function viewAny(User $u): bool { return true; }
    public function view(User $u, ApprovalRequest $a): bool
    {
        return $a->approver_id === $u->id || $a->requested_by === $u->id || $this->staff($u, 'approvals.intervene');
    }
    /** Only the named approver may decide (admins intervene through the service with a reason). */
    public function decide(User $u, ApprovalRequest $a): bool { return $a->approver_id === $u->id; }
    /** Tenants (acting as tenant) can no longer resend notifications; the requester in other roles and permitted staff still can. */
    public function resend(User $u, ApprovalRequest $a): bool { return ($a->requested_by === $u->id && ! $u->isTenant()) || $this->staff($u, 'approvals.intervene'); }
    public function create(User $u): bool { return false; }
    public function update(User $u, ApprovalRequest $a): bool { return false; }
    public function delete(User $u, ApprovalRequest $a): bool { return false; }
}
