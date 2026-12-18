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
 * A tenant proposes a property. The named landlord gets an approval request (e-mail + secure page);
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
        $picked = ! empty($d['landlord_id']);
        $landlord = $picked ? User::find($d['landlord_id']) : null;
        // No dropdown pick: try to recognise a registered, verified landlord from the typed name / contact so THEY get Accept/Decline.
        if (! $landlord && filled($d['landlord_contact'] ?? null)) {
            $landlord = User::role('landlord')->where('status', 'active')->where('email', trim($d['landlord_contact']))->first();
            if ($landlord) $d['landlord_id'] = $landlord->id;
        }
        if (! $landlord && (filled($d['landlord_name'] ?? null) || filled($d['landlord_contact'] ?? null))) {
            $name = trim((string) ($d['landlord_name'] ?? '')); $contact = trim((string) ($d['landlord_contact'] ?? ''));
            $matches = User::role('landlord')->where('status', 'active')
                ->whereHas('landlordDetail', fn ($q) => $q->where('verification_status', VerificationStatus::Verified->value))
                ->where(fn ($q) => $q->when($contact !== '', fn ($w) => $w->orWhere('email', $contact)->orWhere('phone', $contact))
                    ->when($name !== '', fn ($w) => $w->orWhereRaw('LOWER(name) = ?', [mb_strtolower($name)])))->get();
            if ($matches->count() === 1) { $landlord = $matches->first(); $d['landlord_id'] = $landlord->id; }
        }
        if ($landlord && $landlord->is($tenant)) throw ValidationException::withMessages(['landlord_id' => 'You cannot name yourself as the owner — add your own property from the landlord side of your account.']);
        // Only an explicit dropdown pick must be a verified landlord; an owner recognised by e-mail just needs an active landlord account.
        if ($picked && (! $landlord || ! $landlord->holdsRole(\App\Enums\Role::Landlord) || $landlord->landlordDetail?->verification_status !== VerificationStatus::Verified || $landlord->status !== 'active')) {
            throw ValidationException::withMessages(['landlord_id' => 'That landlord is not available. Clear the selection and type the owner\'s name instead.']);
        }
        if (! $landlord) {
            if (mb_strlen(trim((string) ($d['landlord_name'] ?? ''))) < 3) throw ValidationException::withMessages(['landlord_name' => 'Enter the landlord (owner) name.']);
            if (! filter_var(trim((string) ($d['landlord_contact'] ?? '')), FILTER_VALIDATE_EMAIL)) {
                throw ValidationException::withMessages(['landlord_contact' => 'The owner is not registered yet. Enter their email address so we can invite them to approve.']);
            }
        }
        if ((float) ($d['annual_rent'] ?? 0) <= 0) throw ValidationException::withMessages(['annual_rent' => 'Rent must be greater than zero.']);
        if ((float) ($d['security_deposit'] ?? 0) < 0) throw ValidationException::withMessages(['security_deposit' => 'The deposit cannot be negative.']);
        if (PropertySubmission::where('tenant_id', $tenant->id)->where(fn ($q) => $landlord ? $q->where('landlord_id', $landlord->id) : $q->whereNull('landlord_id')->whereRaw('LOWER(landlord_contact) = ?', [mb_strtolower(trim((string) ($d['landlord_contact'] ?? '')))]))
            ->where('status', RequestStatus::Submitted->value)
            ->where('name', $d['name'])->where('unit_number', $d['unit_number'])->exists()) {
            throw ValidationException::withMessages(['name' => 'You already submitted this property to that landlord and it is awaiting a decision.']);
        }

        return DB::transaction(function () use ($tenant, $landlord, $d) {
            $s = PropertySubmission::create(collect($d)->only(['name', 'type', 'description', 'address_line', 'area', 'city', 'emirate', 'postal_code', 'relationship',
                'landlord_name', 'landlord_contact', 'unit_number', 'bedrooms', 'bathrooms', 'area_sqm', 'furnishing', 'annual_rent', 'security_deposit', 'message'])->all()
                + ['tenant_id' => $tenant->id, 'landlord_id' => $landlord?->id, 'title_deed_number' => '', 'status' => RequestStatus::Submitted]);
            if ($landlord) {
                $this->approvals->request(ApprovalType::PropertySubmission, $s, $landlord, $tenant, "{$tenant->name} proposes adding the property “{$s->name}” (unit {$s->unit_number}) to your portfolio.");
                $to = $landlord->name;
            } else {
                $this->invite($s);
                $to = $s->landlord_name.' ('.$s->landlord_contact.') — invited by email to register and approve';
            }
            $this->notifier->notify($tenant, 'property_submission_sent', 'Property submitted', "“{$s->name}” was sent to {$to} for approval. You will be notified of the decision.");
            return $s;
        });
    }

    /** E-mail an unregistered owner an invitation to register (as landlord) and review the submission. */
    public function invite(PropertySubmission $s): bool
    {
        try {
            \Illuminate\Support\Facades\Mail::to($s->landlord_contact)->send(new \App\Mail\NotificationMail(
                'Please approve a property listing',
                "{$s->tenant->name} wants to add the property “{$s->name}” (unit {$s->unit_number}, AED ".number_format((float) $s->annual_rent, 2)." / year) under your name.\n\nCreate your landlord account with THIS email address ({$s->landlord_contact}) and you will be asked to accept or decline it. Nothing is added unless you accept.",
                url('/register?type=landlord&email='.urlencode($s->landlord_contact)), 'Register & review'));
            \App\Support\Audit::log('property_submission.owner_invited', $s, null, ['email' => $s->landlord_contact]);
            return true;
        } catch (\Throwable $e) {
            // A mail outage must never lose the tenant's submission: record it and let them resend.
            \App\Support\Audit::log('property_submission.owner_invite_failed', $s, null, ['email' => $s->landlord_contact, 'error' => substr($e->getMessage(), 0, 200)]);
            $this->notifier->notify($s->tenant, 'property_submission_invite_failed', 'Invitation not delivered', "We could not email {$s->landlord_contact} about “{$s->name}”. Open the submission and choose “Resend invitation”.");
            return false;
        }
    }

    /** Tenant re-sends the invitation while the owner still has not registered. */
    public function resendInvite(PropertySubmission $s, User $actor): bool
    {
        if ($actor->id !== $s->tenant_id || $s->landlord_id || $s->status !== RequestStatus::Submitted) throw ValidationException::withMessages(['invite' => 'This invitation cannot be resent.']);
        return $this->invite($s);
    }

    /** After a landlord verifies their email at registration: attach the submissions waiting for them and request approval. */
    public function linkInvitations(User $user): int
    {
        if (! $user->isLandlord() || ! $user->email || ! $user->email_verified_at) return 0;
        $n = 0;
        PropertySubmission::whereNull('landlord_id')->where('status', RequestStatus::Submitted->value)->whereRaw('LOWER(landlord_contact) = ?', [mb_strtolower($user->email)])->get()
            ->each(function ($s) use ($user, &$n) {
                $s->update(['landlord_id' => $user->id]);
                $this->approvals->request(ApprovalType::PropertySubmission, $s, $user, $s->tenant, "{$s->tenant->name} proposes adding the property “{$s->name}” (unit {$s->unit_number}) to your portfolio.");
                $this->notifier->notify($s->tenant, 'property_submission_sent', 'Owner registered', "{$user->name} registered and has been asked to approve “{$s->name}”.");
                $n++;
            });
        return $n;
    }

    public function applyDecision(PropertySubmission $s, string $decision, ?string $comment, User $actor, array $extra = []): void
    {
        if ($decision === 'approved' && ! $s->landlord_id) {
            $l = User::find($extra['landlord_id'] ?? 0);
            if (! $l || ! $l->holdsRole(\App\Enums\Role::Landlord)) throw ValidationException::withMessages(['landlord_id' => 'Choose the landlord account that owns this property.']);
            $s->update(['landlord_id' => $l->id]);
            $s->setRelation('landlord', $l);
        }
        $s->update(['decided_by' => $actor->id, 'decided_at' => now(), 'decision_notes' => $comment]);
        $who = $actor->isStaff() && $actor->id !== $s->landlord_id ? 'administrator' : 'landlord';
        $note = $comment ? ' Message: '.$comment : '';

        if ($decision === 'approved') {
            DB::transaction(function () use ($s, $actor) {
                $p = Property::create(['owner_id' => $s->landlord_id, 'name' => $s->name, 'type' => $s->type, 'description' => $s->description, 'address_line' => $s->address_line,
                    'area' => $s->area, 'city' => $s->city, 'emirate' => $s->emirate, 'postal_code' => $s->postal_code, 'status' => PropertyStatus::Verified, 'verified_by' => $actor->id, 'verified_at' => now(),
                    'verification_notes' => 'Approved by the owner from a tenant submission.']);
                PropertyOwnership::create(['property_id' => $p->id, 'owner_id' => $s->landlord_id, 'title_deed_number' => (string) ($s->title_deed_number ?? '')]);
                Unit::create(['property_id' => $p->id, 'unit_number' => $s->unit_number, 'bedrooms' => $s->bedrooms, 'bathrooms' => $s->bathrooms, 'area_sqm' => $s->area_sqm,
                    'furnishing' => $s->furnishing, 'annual_rent' => $s->annual_rent, 'security_deposit' => $s->security_deposit, 'status' => UnitStatus::Available]);
                $s->update(['status' => RequestStatus::Accepted, 'property_id' => $p->id]);
            });
            $this->notifier->notify($s->tenant, 'property_submission_approved', 'Property approved', "The {$who} approved “{$s->name}”. It has been added and is now live in the listings.{$note}");
        } elseif ($decision === 'rejected') {
            $s->update(['status' => RequestStatus::Rejected]);
            $this->notifier->notify($s->tenant, 'property_submission_rejected', 'Property declined', "The {$who} declined “{$s->name}”.{$note}");
        } else {
            $s->update(['status' => RequestStatus::InfoRequested]);
            $this->notifier->notify($s->tenant, 'property_submission_info', 'More information needed', "The {$who} asked about “{$s->name}”:{$note}");
        }
    }
}
