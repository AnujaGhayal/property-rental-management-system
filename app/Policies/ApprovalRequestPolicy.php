<?php

namespace App\Policies;

use App\Models\ApprovalRequest;
use App\Models\PropertySubmission;
use App\Enums\ApprovalType;
use App\Enums\ApprovalStatus;
use App\Models\User;
use App\Policies\Concerns\StaffChecks;

class ApprovalRequestPolicy
{
    use StaffChecks;

    public function viewAny(User $u): bool { return true; }
    public function view(User $u, ApprovalRequest $a): bool
    {
        return ($a->approver_id === $u->id && $this->mayDecideAssigned($u, $a)) || $a->requested_by === $u->id || $this->staff($u, 'approvals.intervene')
            || ($u->isStaff() && $a->type === ApprovalType::PropertySubmission && $a->subject instanceof PropertySubmission
                && $a->subject->attachments()->where('collection', 'title_deed')->exists() && $a->approver?->isStaff()
                && ($u->isSuperadmin() || ($u->isAdmin() && $u->can('properties.verify')))
                && $a->status === ApprovalStatus::Pending && $a->expires_at->isFuture());
    }
    /** Only the named approver may decide (admins intervene through the service with a reason). */
    public function decide(User $u, ApprovalRequest $a): bool { return $a->approver_id === $u->id && $this->mayDecideAssigned($u, $a); }
    /** Tenants (acting as tenant) can no longer resend notifications; the requester in other roles and permitted staff still can. */
    public function resend(User $u, ApprovalRequest $a): bool { return ($a->requested_by === $u->id && ! $u->isTenant()) || $this->staff($u, 'approvals.intervene'); }
    public function create(User $u): bool { return false; }
    public function update(User $u, ApprovalRequest $a): bool { return false; }
    public function delete(User $u, ApprovalRequest $a): bool { return false; }

    private function mayDecideAssigned(User $user, ApprovalRequest $approval): bool
    {
        $adminReview = in_array($approval->type, [ApprovalType::LandlordVerification, ApprovalType::PropertyVerification], true)
            || ($approval->type === ApprovalType::PropertySubmission
                && $approval->subject instanceof PropertySubmission
                && $approval->subject->attachments()->where('collection', 'title_deed')->exists()
                && $approval->approver?->isStaff());
        if (! $adminReview) return true;
        if ($user->isSuperadmin()) return true;
        if (! $user->isAdmin()) return false;

        $permission = $approval->type->reviewPermission();

        return $permission === null || $user->can($permission);
    }
}
