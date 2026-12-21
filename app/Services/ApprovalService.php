<?php

namespace App\Services;

use App\Enums\ApprovalStatus;
use App\Enums\ApprovalType;
use App\Enums\Role;
use App\Exceptions\OtpException;
use App\Models\ApprovalRequest;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Central approval engine. Every accept / reject / request-info decision flows through decide(), which enforces:
 * the approver identity, OTP step-up, expiry, one decision per request, comments and audit logging.
 */
class ApprovalService
{
    public const DECISIONS = ['approved', 'rejected', 'info_requested'];
    private const GROUP_TYPES = [ApprovalType::LandlordVerification, ApprovalType::PropertyVerification];

    public function __construct(private NotificationService $notifier, private OtpService $otp, private SettingsService $settings) {}

    /** Create an approval request for one approver and notify them. Returns [approval, plainToken]. */
    public function request(ApprovalType $type, Model $subject, User $approver, ?User $requestedBy = null, ?string $message = null, bool $notify = true): ApprovalRequest
    {
        $token = Str::random(48);
        $approval = ApprovalRequest::create([
            'type' => $type, 'subject_type' => $subject->getMorphClass(), 'subject_id' => $subject->getKey(),
            'requested_by' => $requestedBy?->id, 'approver_id' => $approver->id, 'status' => ApprovalStatus::Pending,
            'token_hash' => hash('sha256', $token), 'expires_at' => now()->addDays($this->settings->int('approval_expiry_days')),
            'request_message' => $message,
        ]);
        Audit::log('approval.requested', $approval, null, ['type' => $type->value, 'approver_id' => $approver->id], null, $requestedBy);
        if ($notify) $this->notifyApprover($approval, $token);
        return $approval;
    }

    /** Request the same decision from Admins with the matching permission (fallback: Superadmins). First decision wins; the rest are cancelled. */
    public function requestFromAdmins(ApprovalType $type, Model $subject, ?User $requestedBy = null, ?string $message = null, ?int $excludeApproverId = null): array
    {
        $permission = $type->reviewPermission();
        $admins = User::role(Role::Admin->value)->where('status', 'active')->when($excludeApproverId, fn ($q) => $q->where('id', '!=', $excludeApproverId))->get()
            ->filter(fn (User $admin) => $permission === null || $admin->can($permission));
        if ($admins->isEmpty()) $admins = User::role(Role::Superadmin->value)->where('status', 'active')->when($excludeApproverId, fn ($q) => $q->where('id', '!=', $excludeApproverId))->get();
        return $admins->map(fn ($a) => $this->request($type, $subject, $a, $requestedBy, $message))->all();
    }

    public function notifyApprover(ApprovalRequest $approval, ?string $plainToken = null): void
    {
        $url = $plainToken ? route('approvals.token', $plainToken) : route('approvals.show', $approval);
        $label = $approval->type->getLabel();
        $this->notifier->notify($approval->approver, 'approval_request', "Action required: {$label}",
            ($approval->request_message ?: "A {$label} request needs your decision.")."\n\nFor your security you will be asked to sign in and confirm with a one-time code before deciding. This request expires on ".$approval->expires_at->format('d M Y').'.',
            $url, $approval, 'Review & respond');
    }

    /** Re-send the approval notification (new secure link, new delivery log). */
    public function resend(ApprovalRequest $approval, User $actor): ApprovalRequest
    {
        if ($approval->status !== ApprovalStatus::Pending) throw ValidationException::withMessages(['approval' => 'Only pending approvals can be re-sent.']);
        $token = Str::random(48);
        $approval->update(['token_hash' => hash('sha256', $token), 'expires_at' => max($approval->expires_at, now()->addDays($this->settings->int('approval_expiry_days')))]);
        $this->notifyApprover($approval, $token);
        Audit::log('approval.resent', $approval, null, null, null, $actor);
        return $approval;
    }

    public function findByToken(string $token): ?ApprovalRequest
    {
        return ApprovalRequest::where('token_hash', hash('sha256', $token))->first();
    }

    /** Where the one-time approval code is sent (the approver's verified email first, else phone). */
    public function otpIdentifier(User $approver): ?string
    {
        return $approver->routeFor('email') ?? $approver->routeFor('sms');
    }

    /** Step-up challenge: send a fresh OTP to the approver before a sensitive decision. */
    /** Extra one-time code on top of the sign-in code. Off by default; enable with PRMS_APPROVAL_OTP=true or the approval_otp_required setting. */
    public function otpRequired(): bool { return (bool) $this->settings->get('approval_otp_required'); }

    public function sendChallenge(ApprovalRequest $approval, User $actor): void
    {
        $this->assertActor($approval, $actor);
        $id = $this->otpIdentifier($approval->approver) ?? throw ValidationException::withMessages(['otp' => 'No verified contact method is available to receive a code.']);
        try {
            $this->otp->issue($id, 'approval', $approval->approver, $approval->id);
        } catch (OtpException $e) {
            throw ValidationException::withMessages(['otp' => $e->getMessage()]);
        }
    }

    /** The only person who may decide is the named approver. */
    private function assertActor(ApprovalRequest $approval, User $actor): void
    {
        if ($actor->id !== $approval->approver_id) throw new AuthorizationException('Only the assigned approver can decide this request.');
    }

    /**
     * @param array $extra e.g. ['signature_name' => 'Full Name'] for agreement signing
     * @param string|null $interventionReason when a Superadmin/Admin acts for the workflow (requires permission + reason)
     */
    public function decide(ApprovalRequest $approval, User $actor, string $decision, ?string $comment = null, ?string $otpCode = null, array $extra = [], ?string $interventionReason = null): ApprovalRequest
    {
        if (! in_array($decision, self::DECISIONS, true)) throw ValidationException::withMessages(['decision' => 'Unknown decision.']);
        $comment = $comment !== null ? trim($comment) : null;
        if (in_array($decision, ['rejected', 'info_requested'], true) && ($comment === null || mb_strlen($comment) < 5)) {
            throw ValidationException::withMessages(['comment' => 'Please explain your decision (at least 5 characters).']);
        }

        // Someone holding several roles can never decide a request they raised themselves.
        if ($approval->requested_by !== null && (int) $approval->requested_by === (int) $actor->id && $approval->type !== ApprovalType::AgreementSigning) {
            throw new AuthorizationException('You cannot decide a request that you raised yourself.');
        }
        $intervening = $actor->id !== $approval->approver_id;
        if ($intervening) {
            if ($approval->type === ApprovalType::AgreementSigning) throw new AuthorizationException('Agreements can only be signed by the parties themselves.');
            $adminPropertyReview = $approval->type === ApprovalType::PropertySubmission
                && $approval->subject instanceof \App\Models\PropertySubmission
                && $approval->subject->attachments()->where('collection', 'title_deed')->exists()
                && $approval->approver?->isStaff()
                && ($actor->isSuperadmin() || ($actor->isAdmin() && $actor->can('properties.verify')));
            if (! $adminPropertyReview && ! ($actor->isSuperadmin() || ($actor->isAdmin() && $actor->can('approvals.intervene')))) {
                throw new AuthorizationException('You cannot approve on behalf of another user.');
            }
            if (! $interventionReason || mb_strlen(trim($interventionReason)) < 5) {
                throw ValidationException::withMessages(['intervention_reason' => 'A reason is required when intervening in a workflow.']);
            }
        } elseif ($this->otpRequired()) {
            $id = $this->otpIdentifier($approval->approver);
            if (! $id) throw ValidationException::withMessages(['otp' => 'No verified contact method is available to receive a code.']);
            try {
                $this->otp->verify($id, 'approval', (string) $otpCode, $approval->id);
            } catch (OtpException $e) {
                throw ValidationException::withMessages(['otp' => $e->getMessage()]);
            }
        }

        return DB::transaction(function () use ($approval, $actor, $decision, $comment, $extra, $interventionReason, $intervening) {
            $approval = ApprovalRequest::whereKey($approval->id)->lockForUpdate()->firstOrFail();
            $adminPropertyStage = $approval->type === ApprovalType::PropertySubmission
                && $approval->subject instanceof \App\Models\PropertySubmission
                && $approval->subject->attachments()->where('collection', 'title_deed')->exists()
                && $approval->approver?->isStaff();
            if ($approval->status === ApprovalStatus::Pending && $approval->expires_at->isPast()) {
                $approval->update(['status' => ApprovalStatus::Expired]);
                throw ValidationException::withMessages(['approval' => 'This approval request has expired. Ask the requester to resend it.']);
            }
            if ($approval->status !== ApprovalStatus::Pending) {
                throw ValidationException::withMessages(['approval' => 'This request has already been '.str_replace('_', ' ', $approval->status->value).'.']);
            }

            $status = ['approved' => ApprovalStatus::Approved, 'rejected' => ApprovalStatus::Rejected, 'info_requested' => ApprovalStatus::InfoRequested][$decision];
            $approval->update([
                'status' => $status, 'decision' => $decision, 'comment' => $comment, 'decided_at' => now(),
                'decided_by' => $actor->id, 'intervention_reason' => $intervening ? $interventionReason : null,
            ]);

            // Admin-group requests (one per admin): the first decision wins and the siblings are closed.
            // Never applied to agreement signing, where each party has their own separate request.
            if (in_array($approval->type, self::GROUP_TYPES, true) || $adminPropertyStage) {
                $siblings = ApprovalRequest::where('subject_type', $approval->subject_type)->where('subject_id', $approval->subject_id)
                    ->where('type', $approval->type->value)->where('status', ApprovalStatus::Pending->value)->where('id', '!=', $approval->id);
                if ($adminPropertyStage) $siblings->whereHas('approver', fn ($q) => $q->whereHas('roles', fn ($roles) => $roles->whereIn('name', [Role::Admin->value, Role::Superadmin->value])));
                $siblings->update(['status' => ApprovalStatus::Cancelled->value, 'comment' => 'Handled by '.$actor->name]);
            }

            Audit::log('approval.'.$decision, $approval, null, ['comment' => $comment, 'intervened' => $intervening], $interventionReason, $actor);
            app(WorkflowHandlers::class)->handle($approval, $decision, $comment, $actor, $extra);
            return $approval;
        });
    }

    /** Mark pending requests past their deadline as expired. */
    public function expireStale(): int
    {
        $stale = ApprovalRequest::where('status', ApprovalStatus::Pending->value)->where('expires_at', '<', now())->get();
        foreach ($stale as $a) {
            $a->update(['status' => ApprovalStatus::Expired]);
            Audit::log('approval.expired', $a);
            $this->notifier->notify($a->approver, 'approval_expired', 'Approval request expired', "The {$a->type->getLabel()} request #{$a->id} expired without a decision.");
            if ($a->requester) $this->notifier->notify($a->requester, 'approval_expired', 'Approval request expired', "Your {$a->type->getLabel()} request was not answered in time. You can resend it.");
        }
        return $stale->count();
    }
}
