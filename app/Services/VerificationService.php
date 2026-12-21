<?php

namespace App\Services;

use App\Enums\ApprovalType;
use App\Enums\PropertyStatus;
use App\Enums\VerificationStatus;
use App\Models\LandlordDetail;
use App\Models\Property;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Validation\ValidationException;

class VerificationService
{
    public function __construct(private ApprovalService $approvals, private NotificationService $notifier) {}

    /** Landlord submits their profile / ownership information for verification. */
    public function submitLandlord(User $landlord): void
    {
        $d = $landlord->landlordDetail;
        if (! $landlord->isLandlord() || ! $d) throw ValidationException::withMessages(['landlord' => 'Complete your landlord profile first.']);
        $missing = [];
        if (! $landlord->profile?->id_number) $missing[] = 'ID number';
        if ($d->ownership_type === 'company' && (! $d->company_name || ! $d->trade_license_number)) $missing[] = 'company name and trade licence number';
        if ($missing) throw ValidationException::withMessages(['landlord' => 'Please complete: '.implode(', ', $missing).'.']);
        if ($d->verification_status === VerificationStatus::Verified) throw ValidationException::withMessages(['landlord' => 'Already verified.']);

        $d->update(['verification_status' => VerificationStatus::Pending]);
        $this->approvals->requestFromAdmins(ApprovalType::LandlordVerification, $d, $landlord, "Landlord {$landlord->name} has submitted their profile for verification.");
    }

    public function applyLandlordDecision(LandlordDetail $d, string $decision, ?string $comment, User $actor): void
    {
        $status = ['approved' => VerificationStatus::Verified, 'rejected' => VerificationStatus::Rejected, 'info_requested' => VerificationStatus::InfoRequested][$decision];
        $d->update(['verification_status' => $status, 'verification_notes' => $comment, 'verified_by' => $status === VerificationStatus::Verified ? $actor->id : null,
            'verified_at' => $status === VerificationStatus::Verified ? now() : null]);
        $this->notifier->notify($d->user, 'landlord_verification', 'Landlord verification: '.$status->getLabel(),
            $status === VerificationStatus::Verified ? 'Your landlord account is verified. You can now submit properties for verification.' : ($comment ?: 'Please review your profile.'));
    }

    public function submitProperty(Property $property, User $actor): void
    {
        $landlord = $property->owner;
        if (! $actor->isLandlord() || (int) $property->owner_id !== (int) $actor->id) {
            throw ValidationException::withMessages(['property' => 'Only the landlord who owns this property can submit it for verification.']);
        }
        if ($landlord?->landlordDetail?->verification_status !== VerificationStatus::Verified) {
            throw ValidationException::withMessages(['property' => 'Your landlord account must be verified before you can submit a property.']);
        }
        if (! in_array($property->status, [PropertyStatus::Draft, PropertyStatus::Rejected, PropertyStatus::InfoRequested], true)) {
            throw ValidationException::withMessages(['property' => 'This property is not in a state that can be submitted.']);
        }
        $hasTitleDeed = $property->attachments()->where('collection', 'title_deed')->exists()
            || $property->ownerships()->whereHas('attachments', fn ($q) => $q->where('collection', 'deed'))->exists();
        if (! $hasTitleDeed) throw ValidationException::withMessages(['property' => 'Upload the title deed before submitting this property for verification.']);

        $property->update(['status' => PropertyStatus::PendingVerification]);
        Audit::log('property.submitted', $property, null, null, null, $actor);
        $this->approvals->requestFromAdmins(ApprovalType::PropertyVerification, $property, $actor, "Property “{$property->name}” submitted by {$landlord->name} for verification.");
    }

    public function applyPropertyDecision(Property $p, string $decision, ?string $comment, User $actor): void
    {
        if ($decision === 'approved' && ! $p->attachments()->where('collection', 'title_deed')->exists()
            && ! $p->ownerships()->whereHas('attachments', fn ($q) => $q->where('collection', 'deed'))->exists()) {
            throw ValidationException::withMessages(['property' => 'A title deed must be available before a property can be approved.']);
        }
        $status = ['approved' => PropertyStatus::Verified, 'rejected' => PropertyStatus::Rejected, 'info_requested' => PropertyStatus::InfoRequested][$decision];
        $p->update(['status' => $status, 'verification_notes' => $comment,
            'verified_by' => $status === PropertyStatus::Verified ? $actor->id : null, 'verified_at' => $status === PropertyStatus::Verified ? now() : null]);
        $this->notifier->notify($p->owner, 'property_verification', "Property “{$p->name}”: ".$status->getLabel(),
            $status === PropertyStatus::Verified ? 'Your property is verified and its available units are now visible to tenants.' : ($comment ?: 'Please review the property details.'));
    }
}
