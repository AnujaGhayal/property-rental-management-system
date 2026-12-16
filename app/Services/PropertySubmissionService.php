<?php

namespace App\Services;

use App\Enums\ApprovalType;
use App\Enums\PropertyStatus;
use App\Enums\RequestStatus;
use App\Enums\UnitStatus;
use App\Enums\VerificationStatus;
use App\Models\Property;
use App\Models\PropertyOwnership;
use App\Models\PropertySubmission;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A tenant proposes a property. The named landlord gets an approval request (e-mail/SMS + secure page);
 * on approval the property + first unit are created under that landlord and go to the normal admin verification
 * before tenants can see them. Either decision notifies the tenant with the landlord's message.
 */
class PropertySubmissionService
{
    public function __construct(private ApprovalService $approvals, private NotificationService $notifier) {}

    public function submit(User $tenant, array $d): PropertySubmission
    {
        if (! $tenant->isTenant()) throw ValidationException::withMessages(['tenant' => 'Only tenants use this form.']);
        // The owner can be picked from registered landlords OR typed in by name. An unregistered owner means Admin reviews it.
        $landlord = ! empty($d['landlord_id']) ? User::find($d['landlord_id']) : null;
        // No dropdown pick: try to recognise a registered, verified landlord from the typed name / contact so THEY get Accept/Decline.
        if (! $landlord && (filled($d['landlord_name'] ?? null) || filled($d['landlord_contact'] ?? null))) {
            $name = trim((string) ($d['landlord_name'] ?? '')); $contact = trim((string) ($d['landlord_contact'] ?? ''));
            $matches = User::role('landlord')->where('status', 'active')
                ->whereHas('landlordDetail', fn ($q) => $q->where('verification_status', VerificationStatus::Verified->value))
                ->where(fn ($q) => $q->when($contact !== '', fn ($w) => $w->orWhere('email', $contact)->orWhere('phone', $contact))
                    ->when($name !== '', fn ($w) => $w->orWhereRaw('LOWER(name) = ?', [mb_strtolower($name)])))->get();
            if ($matches->count() === 1) { $landlord = $matches->first(); $d['landlord_id'] = $landlord->id; }
        }
        if (! empty($d['landlord_id']) && (! $landlord || ! $landlord->isLandlord() || $landlord->landlordDetail?->verification_status !== VerificationStatus::Verified || $landlord->status !== 'active')) {
            throw ValidationException::withMessages(['landlord_id' => 'That landlord is not available. Clear the selection and type the owner\'s name instead.']);
        }
        if (! $landlord && mb_strlen(trim((string) ($d['landlord_name'] ?? ''))) < 3) {
            throw ValidationException::withMessages(['landlord_name' => 'Enter the landlord (owner) name.']);
        }
        if ((float) ($d['annual_rent'] ?? 0) <= 0) throw ValidationException::withMessages(['annual_rent' => 'Rent must be greater than zero.']);
        if ((float) ($d['security_deposit'] ?? 0) < 0) throw ValidationException::withMessages(['security_deposit' => 'The deposit cannot be negative.']);
        if (PropertySubmission::where('tenant_id', $tenant->id)->where('landlord_id', $landlord?->id)->where('status', RequestStatus::Submitted->value)
            ->where('name', $d['name'])->where('unit_number', $d['unit_number'])->exists()) {
            throw ValidationException::withMessages(['name' => 'You already submitted this property to that landlord and it is awaiting a decision.']);
        }

        return DB::transaction(function () use ($tenant, $landlord, $d) {
            $s = PropertySubmission::create(collect($d)->only(['name', 'type', 'description', 'address_line', 'area', 'city', 'emirate', 'postal_code', 'title_deed_number', 'relationship',
                'landlord_name', 'landlord_contact', 'unit_number', 'bedrooms', 'bathrooms', 'area_sqm', 'furnishing', 'annual_rent', 'security_deposit', 'message'])->all()
                + ['tenant_id' => $tenant->id, 'landlord_id' => $landlord?->id, 'status' => RequestStatus::Submitted]);
            if ($landlord) {
                $this->approvals->request(ApprovalType::PropertySubmission, $s, $landlord, $tenant, "{$tenant->name} proposes adding the property “{$s->name}” (unit {$s->unit_number}) to your portfolio.");
                $to = $landlord->name;
            } else {
                foreach (User::role('admin')->where('status', 'active')->get()->whenEmpty(fn () => User::role('superadmin')->where('status', 'active')->get()) as $admin) {
                    $this->approvals->request(ApprovalType::PropertySubmission, $s, $admin, $tenant, "{$tenant->name} proposes the property “{$s->name}” owned by “{$s->landlord_name}” (not a registered landlord). Review it and assign the landlord account when approving.");
                }
                $to = 'the administrators (owner “'.$s->landlord_name.'” is not registered yet)';
            }
            $this->notifier->notify($tenant, 'property_submission_sent', 'Property submitted', "“{$s->name}” was sent to {$to} for approval. You will be notified of the decision.");
            return $s;
        });
    }

    public function applyDecision(PropertySubmission $s, string $decision, ?string $comment, User $actor, array $extra = []): void
    {
        if ($decision === 'approved' && ! $s->landlord_id) {
            $l = User::find($extra['landlord_id'] ?? 0);
            if (! $l || ! $l->isLandlord()) throw ValidationException::withMessages(['landlord_id' => 'Choose the landlord account that owns this property.']);
            $s->update(['landlord_id' => $l->id]);
            $s->setRelation('landlord', $l);
        }
        $s->update(['decided_by' => $actor->id, 'decided_at' => now(), 'decision_notes' => $comment]);
        $who = $actor->isStaff() && $actor->id !== $s->landlord_id ? 'administrator' : 'landlord';
        $note = $comment ? ' Message: '.$comment : '';

        if ($decision === 'approved') {
            DB::transaction(function () use ($s) {
                $p = Property::create(['owner_id' => $s->landlord_id, 'name' => $s->name, 'type' => $s->type, 'description' => $s->description, 'address_line' => $s->address_line,
                    'area' => $s->area, 'city' => $s->city, 'emirate' => $s->emirate, 'postal_code' => $s->postal_code, 'status' => PropertyStatus::PendingVerification]);
                PropertyOwnership::create(['property_id' => $p->id, 'owner_id' => $s->landlord_id, 'title_deed_number' => $s->title_deed_number]);
                Unit::create(['property_id' => $p->id, 'unit_number' => $s->unit_number, 'bedrooms' => $s->bedrooms, 'bathrooms' => $s->bathrooms, 'area_sqm' => $s->area_sqm,
                    'furnishing' => $s->furnishing, 'annual_rent' => $s->annual_rent, 'security_deposit' => $s->security_deposit, 'status' => UnitStatus::Available]);
                $s->update(['status' => RequestStatus::Accepted, 'property_id' => $p->id]);
                $this->approvals->requestFromAdmins(ApprovalType::PropertyVerification, $p, $s->landlord, "Property “{$p->name}” was added from a tenant submission and needs verification.");
            });
            $this->notifier->notify($s->tenant, 'property_submission_approved', 'Property approved', "The {$who} approved “{$s->name}”. It has been added and is now awaiting admin verification before it appears in listings.{$note}");
        } elseif ($decision === 'rejected') {
            $s->update(['status' => RequestStatus::Rejected]);
            $this->notifier->notify($s->tenant, 'property_submission_rejected', 'Property declined', "The {$who} declined “{$s->name}”.{$note}");
        } else {
            $s->update(['status' => RequestStatus::InfoRequested]);
            $this->notifier->notify($s->tenant, 'property_submission_info', 'More information needed', "The {$who} asked about “{$s->name}”:{$note}");
        }
    }
}
