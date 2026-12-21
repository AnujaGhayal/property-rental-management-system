<?php

namespace App\Policies;

use App\Models\Agreement;
use App\Models\Attachment;
use App\Models\LandlordDetail;
use App\Models\MidTermRequest;
use App\Models\Property;
use App\Models\PropertySubmission;
use App\Models\PropertyOwnership;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/** An attachment is visible to whoever may view the record it belongs to. */
class AttachmentPolicy
{
    public function view(User $u, Attachment $a): bool
    {
        $o = $a->attachable;
        return match (true) {
            $o instanceof Property, $o instanceof Unit, $o instanceof Agreement, $o instanceof Rental, $o instanceof RentalApplication, $o instanceof MidTermRequest => Gate::forUser($u)->allows('view', $o),
            $o instanceof PropertySubmission => $u->id === $o->landlord_id || ($u->isStaff() && (Gate::forUser($u)->allows('view', $o) || $o->approvals()->where('approver_id', $u->id)->exists())),
            $o instanceof PropertyOwnership => Gate::forUser($u)->allows('view', $o->property),
            $o instanceof LandlordDetail => $o->user_id === $u->id || $u->isSuperadmin() || ($u->isAdmin() && $u->can('landlords.manage')),
            default => false,
        };
    }
}
