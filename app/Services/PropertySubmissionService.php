<?php

namespace App\Services;

use App\Enums\ApprovalType;
use App\Enums\Emirate;
use App\Enums\Furnishing;
use App\Enums\PropertyType;
use App\Enums\PropertyStatus;
use App\Enums\RequestStatus;
use App\Enums\Role;
use App\Enums\UnitStatus;
use App\Enums\VerificationStatus;
use App\Models\Property;
use App\Models\PropertyOwnership;
use App\Models\PropertySubmission;
use App\Models\ApprovalRequest;
use App\Models\Unit;
use App\Models\User;
use App\Rules\PositiveUnitNumber;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Http\UploadedFile;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Rule;

/**
 * A tenant proposes a property. The landlord accepts and submits the title deed; an administrator then
 * reviews the deed before the property and first unit are created.
 */
class PropertySubmissionService
{
    public function __construct(private ApprovalService $approvals, private NotificationService $notifier) {}

    public function submit(User $tenant, array $d): PropertySubmission
    {
        if (! $tenant->isTenant()) throw ValidationException::withMessages(['tenant' => 'Only tenants use this form.']);
        // A registered account and manually entered owner details are exclusive choices.
        $d['landlord_name'] = is_string($d['landlord_name'] ?? null) ? trim($d['landlord_name']) : '';
        $d['landlord_contact'] = is_string($d['landlord_contact'] ?? null) ? mb_strtolower(trim($d['landlord_contact'])) : '';
        foreach (['name', 'description', 'address_line', 'area', 'city', 'emirate', 'postal_code', 'unit_number', 'furnishing', 'message'] as $field) {
            if (is_string($d[$field] ?? null)) $d[$field] = trim($d[$field]);
        }
        $picked = filled($d['landlord_id'] ?? null);
        $cityFormat = "/^[\\pL\\pM ]+$/u";
        $emailFormat = '/^[^@\\s]+@[A-Za-z0-9](?:[A-Za-z0-9-]*[A-Za-z0-9])?(?:\\.[A-Za-z0-9](?:[A-Za-z0-9-]*[A-Za-z0-9])?)+$/';
        Validator::make($d, [
            'landlord_id' => ['nullable', 'integer'],
            'landlord_name' => $picked ? ['nullable', 'string', 'max:160'] : ['required', 'string', 'min:3', 'max:160'],
            'landlord_contact' => ['required', 'string', 'email:rfc', Rule::regex($emailFormat), 'max:190'],
            'name' => ['required', 'string', 'min:3', 'max:160'],
            'type' => ['required', 'string', 'in:'.implode(',', array_keys(PropertyType::residentialOptions()))],
            'description' => ['nullable', 'string', 'max:2000'],
            'address_line' => ['required', 'string', 'min:5', 'max:255'],
            'area' => ['nullable', 'string', 'max:120'],
            'city' => ['required', 'string', 'min:2', 'max:80', Rule::regex($cityFormat)],
            'emirate' => ['required', 'string', 'in:'.implode(',', array_keys(Emirate::options()))],
            'postal_code' => ['nullable', 'string', 'max:20'],
            'unit_number' => ['required', 'string', 'max:30', new PositiveUnitNumber],
            'bedrooms' => ['required', 'integer', 'min:0', 'max:20'],
            'bathrooms' => ['required', 'integer', 'min:1', 'max:20'],
            'area_sqm' => ['nullable', 'numeric', 'min:1', 'max:9999999.99'],
            'furnishing' => ['required', 'string', 'in:'.implode(',', array_keys(Furnishing::options()))],
            'annual_rent' => ['required', 'numeric', 'min:1', 'max:9999999999.99'],
            'security_deposit' => ['required', 'numeric', 'min:0', 'max:9999999999.99'],
            'message' => ['nullable', 'string', 'max:2000'],
        ], [
            'landlord_id.integer' => 'Choose a valid registered landlord.',
            'landlord_name.required' => 'Enter the landlord (owner) name.', 'landlord_name.min' => 'The landlord name must be at least 3 characters.',
            'landlord_name.max' => 'The landlord name may not exceed 160 characters.',
            'landlord_contact.required' => 'Enter the landlord’s email address.',
            'landlord_contact.email' => 'Enter a valid email address with a complete domain.',
            'landlord_contact.regex' => 'Enter a valid email address with a complete domain.',
            'landlord_contact.max' => 'The landlord email may not exceed 190 characters.',
            'name.required' => 'Enter the property name.', 'name.min' => 'The property name must be at least 3 characters.',
            'name.max' => 'The property name may not exceed 160 characters.',
            'type.required' => 'Choose a property type.', 'type.in' => 'Choose a valid property type.',
            'description.max' => 'The description may not exceed 2,000 characters.',
            'address_line.required' => 'Enter the property address.', 'address_line.min' => 'Enter a more complete property address.',
            'address_line.max' => 'The address may not exceed 255 characters.',
            'area.max' => 'The area / community may not exceed 120 characters.',
            'city.required' => 'Enter the city.', 'city.min' => 'The city must be at least 2 characters.',
            'city.max' => 'The city may not exceed 80 characters.', 'city.regex' => 'City can contain letters and spaces only.',
            'emirate.required' => 'Choose an emirate.', 'emirate.in' => 'Choose a valid UAE emirate.',
            'postal_code.max' => 'The postal code may not exceed 20 characters.',
            'unit_number.required' => 'Enter the unit number.', 'unit_number.max' => 'The unit number may not exceed 30 characters.',
            'bedrooms.required' => 'Enter the number of bedrooms.', 'bedrooms.integer' => 'Bedrooms must be a whole number.',
            'bedrooms.min' => 'Bedrooms cannot be negative.', 'bedrooms.max' => 'Bedrooms may not exceed 20.',
            'bathrooms.required' => 'Enter the number of bathrooms.', 'bathrooms.integer' => 'Bathrooms must be a whole number.',
            'bathrooms.min' => 'Bathrooms must be at least 1.', 'bathrooms.max' => 'Bathrooms may not exceed 20.',
            'area_sqm.numeric' => 'Enter a valid unit area.', 'area_sqm.min' => 'Unit area must be greater than zero.',
            'area_sqm.max' => 'Unit area is too large.',
            'furnishing.required' => 'Choose a furnishing status.', 'furnishing.in' => 'Choose a valid furnishing status.',
            'annual_rent.required' => 'Enter the annual rent.', 'annual_rent.numeric' => 'Enter a valid annual rent.',
            'annual_rent.min' => 'Annual rent must be greater than zero.', 'annual_rent.max' => 'Annual rent is too large.',
            'security_deposit.required' => 'Enter the security deposit (use 0 if none).',
            'security_deposit.numeric' => 'Enter a valid security deposit.', 'security_deposit.min' => 'The security deposit cannot be negative.',
            'security_deposit.max' => 'The security deposit is too large.', 'message.max' => 'The message may not exceed 2,000 characters.',
        ])->validate();
        $manualDetails = $d['landlord_name'] !== '';
        if ($picked && (! is_scalar($d['landlord_id']) || ! ctype_digit((string) $d['landlord_id']))) {
            throw ValidationException::withMessages(['landlord_id' => 'Choose a valid registered landlord.']);
        }
        if ($picked && $manualDetails) {
            throw ValidationException::withMessages([
                'landlord_id' => 'Choose a registered landlord or enter owner details, not both.',
                'landlord_name' => 'Clear the registered landlord selection before entering owner details.',
            ]);
        }
        if (! $picked && ! $manualDetails) {
            throw ValidationException::withMessages(['landlord_name' => 'Select a registered landlord or enter the owner details.']);
        }
        // A tenant can submit only after the owner has a registered landlord account.
        $landlord = $picked ? User::find($d['landlord_id']) : null;
        if ($picked && $landlord && mb_strtolower(trim((string) $landlord->email)) !== mb_strtolower(trim((string) $d['landlord_contact']))) {
            throw ValidationException::withMessages(['landlord_contact' => 'The email must match the selected registered landlord.']);
        }
        if (! $picked && ! $landlord && filled($d['landlord_contact'] ?? null)) {
            $landlord = User::role('landlord')->where('status', 'active')->where('email', trim($d['landlord_contact']))->first();
            if ($landlord) $d['landlord_id'] = $landlord->id;
        }
        if (! $picked && ! $landlord && (filled($d['landlord_name'] ?? null) || filled($d['landlord_contact'] ?? null))) {
            $name = trim((string) ($d['landlord_name'] ?? '')); $contact = trim((string) ($d['landlord_contact'] ?? ''));
            $matches = User::role('landlord')->where('status', 'active')
                ->whereHas('landlordDetail', fn ($q) => $q->where('verification_status', VerificationStatus::Verified->value))
                ->where(fn ($q) => $q->when($contact !== '', fn ($w) => $w->orWhere('email', $contact)->orWhere('phone', $contact))
                    ->when($name !== '', fn ($w) => $w->orWhereRaw('LOWER(name) = ?', [mb_strtolower($name)])))->get();
            if ($matches->count() === 1) { $landlord = $matches->first(); $d['landlord_id'] = $landlord->id; }
        }
        if ($landlord && $landlord->is($tenant)) throw ValidationException::withMessages(['landlord_id' => 'You cannot name yourself as the owner — add your own property from the landlord side of your account.']);
        // Tenant submissions go to the registered landlord for approval; verification follows title deed review.
        if ($picked && (! $landlord || ! $landlord->holdsRole(\App\Enums\Role::Landlord) || $landlord->status !== 'active' || blank($landlord->email))) {
            throw ValidationException::withMessages(['landlord_id' => 'Choose an active registered landlord with an email address.']);
        }
        if ((float) ($d['annual_rent'] ?? 0) <= 0) throw ValidationException::withMessages(['annual_rent' => 'Rent must be greater than zero.']);
        if ((float) ($d['security_deposit'] ?? 0) < 0) throw ValidationException::withMessages(['security_deposit' => 'The deposit cannot be negative.']);
        if (PropertySubmission::where('tenant_id', $tenant->id)->where(fn ($q) => $landlord ? $q->where('landlord_id', $landlord->id) : $q->whereNull('landlord_id')->whereRaw('LOWER(landlord_contact) = ?', [mb_strtolower(trim((string) ($d['landlord_contact'] ?? '')))]))
            ->where('status', RequestStatus::Submitted->value)
            ->where('name', $d['name'])->where('unit_number', $d['unit_number'])->exists()) {
            throw ValidationException::withMessages(['name' => 'You already submitted this property to that landlord and it is awaiting a decision.']);
        }

        return DB::transaction(function () use ($tenant, $landlord, $d) {
            $s = PropertySubmission::create(collect($d)->only(['name', 'type', 'description', 'address_line', 'area', 'city', 'emirate', 'postal_code',
                'landlord_name', 'landlord_contact', 'unit_number', 'bedrooms', 'bathrooms', 'area_sqm', 'furnishing', 'annual_rent', 'security_deposit', 'message'])->all()
                + ['tenant_id' => $tenant->id, 'landlord_id' => $landlord?->id, 'title_deed_number' => '', 'relationship' => 'not_provided', 'status' => RequestStatus::Submitted]);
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

    public function applyDecision(PropertySubmission $s, string $decision, ?string $comment, User $actor, array $extra = [], ?ApprovalRequest $approval = null): void
    {
        $approver = $approval?->approver;
        $hasTitleDeed = $s->attachments()->where('collection', 'title_deed')->exists();
        $landlordStep = $approval && (int) $approval->approver_id === (int) $s->landlord_id && ! $hasTitleDeed;
        if ($landlordStep && ! $approver?->holdsRole(Role::Landlord)) throw new AuthorizationException('The assigned owner is not a landlord account.');
        if ($landlordStep && $actor->id !== $s->landlord_id) throw new AuthorizationException('Only the property landlord can accept or decline this submission.');

        if ($decision === 'approved' && ! $s->landlord_id) {
            $l = User::find($extra['landlord_id'] ?? 0);
            if (! $l || ! $l->holdsRole(Role::Landlord)) throw ValidationException::withMessages(['landlord_id' => 'Choose the landlord account that owns this property.']);
            $s->update(['landlord_id' => $l->id]);
            $s->setRelation('landlord', $l);
        }

        if ($decision === 'approved' && $landlordStep) {
            $deed = $extra['title_deed_document'] ?? null;
            if (! $deed instanceof UploadedFile) throw ValidationException::withMessages(['title_deed_document' => 'Upload the title deed document before accepting this property.']);
            app(AttachmentService::class)->store($s, $deed, 'title_deed', $actor, 'Title deed');
            $this->approvals->requestFromAdmins(ApprovalType::PropertySubmission, $s, $actor,
                "{$actor->name} accepted {$s->name} and submitted its title deed. Review the deed before final approval.", $actor->id);
            $this->notifier->notify($s->tenant, 'property_submission_deed_submitted', 'Title deed submitted for review',
                "{$s->landlord?->name} accepted “{$s->name}” and submitted the title deed. It is now awaiting administrator review.".($comment ? " Message: {$comment}" : ''));
            \App\Support\Audit::log('property_submission.deed_submitted', $s, null, ['attachment' => $s->attachments()->latest('id')->value('id')], null, $actor);
            return;
        }

        if ($decision === 'approved' && (! $approval || ! $approver?->isStaff())) {
            throw ValidationException::withMessages(['approval' => 'An administrator must review the title deed before this property is accepted.']);
        }
        if ($decision === 'approved' && ! $s->attachments()->where('collection', 'title_deed')->exists()) {
            throw ValidationException::withMessages(['approval' => 'The title deed must be submitted before administrator approval.']);
        }
        $s->update(['decided_by' => $actor->id, 'decided_at' => now(), 'decision_notes' => $comment]);
        $who = $actor->isStaff() && $actor->id !== $s->landlord_id ? 'administrator' : 'landlord';
        $note = $comment ? ' Message: '.$comment : '';

        if ($decision === 'approved') {
            DB::transaction(function () use ($s, $actor) {
                $p = Property::create(['owner_id' => $s->landlord_id, 'name' => $s->name, 'type' => $s->type, 'description' => $s->description, 'address_line' => $s->address_line,
                    'area' => $s->area, 'city' => $s->city, 'emirate' => $s->emirate, 'postal_code' => $s->postal_code, 'status' => PropertyStatus::Verified, 'verified_by' => $actor->id, 'verified_at' => now(),
                    'verification_notes' => 'Approved after landlord title deed submission and administrator review.']);
                $ownership = PropertyOwnership::create(['property_id' => $p->id, 'owner_id' => $s->landlord_id, 'title_deed_number' => (string) ($s->title_deed_number ?? '')]);
                $s->attachments()->where('collection', 'title_deed')->get()->each(function ($attachment) use ($ownership) {
                    $ownershipAttachment = $attachment->replicate();
                    $ownershipAttachment->attachable_type = $ownership->getMorphClass();
                    $ownershipAttachment->attachable_id = $ownership->getKey();
                    $ownershipAttachment->collection = 'deed';
                    $ownershipAttachment->save();
                });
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
