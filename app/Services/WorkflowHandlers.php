<?php

namespace App\Services;

use App\Enums\ApprovalType;
use App\Models\ApprovalRequest;
use App\Models\User;

/** Routes a finished approval decision to the domain service that owns the subject. */
class WorkflowHandlers
{
    public function handle(ApprovalRequest $approval, string $decision, ?string $comment, User $actor, array $extra = []): void
    {
        $subject = $approval->subject;
        match ($approval->type) {
            ApprovalType::LandlordVerification => app(VerificationService::class)->applyLandlordDecision($subject, $decision, $comment, $actor),
            ApprovalType::PropertyVerification => app(VerificationService::class)->applyPropertyDecision($subject, $decision, $comment, $actor),
            ApprovalType::NewRental => app(RentalApplicationService::class)->applyDecision($subject, $decision, $comment, $actor),
            ApprovalType::Renewal => app(RenewalService::class)->applyDecision($subject, $decision, $comment, $actor),
            ApprovalType::MidTermRequest => app(MidTermRequestService::class)->applyDecision($subject, $decision, $comment, $actor),
            ApprovalType::PropertySubmission => app(PropertySubmissionService::class)->applyDecision($subject, $decision, $comment, $actor, $extra, $approval),
            ApprovalType::AgreementSigning => app(AgreementService::class)->applySigningDecision($subject, $approval, $decision, $comment, $actor, $extra),
        };
    }
}
