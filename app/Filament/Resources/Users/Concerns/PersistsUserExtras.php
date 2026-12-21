<?php

namespace App\Filament\Resources\Users\Concerns;

use App\Enums\Role;
use App\Enums\VerificationStatus;
use App\Filament\Resources\Users\UserResource;
use App\Models\User;
use App\Services\AttachmentService;
use App\Support\Audit;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

/** Server-side handling of the virtual fields on the user form (role, profile, landlord / tenant sections). */
trait PersistsUserExtras
{
    protected array $extras = [];

    /** Splits the submitted state into user columns and extras, and enforces who may assign which role. */
    protected function splitUserData(array $data, ?User $record): array
    {
        $actor = auth()->user();
        $held = $record ? array_map(fn ($r) => $r->value, $record->heldRoles()) : [];
        $roles = array_values(array_unique(array_filter((array) ($data['roles'] ?? []))));
        if (($record && $record->is($actor)) || ($record && $roles === [])) {
            $roles = $held;                                            // nobody changes their own roles; a disabled field is not submitted
        }
        if ($roles === [] || array_filter($roles, fn ($r) => ! Role::tryFrom((string) $r))) {
            throw ValidationException::withMessages(['data.roles' => 'Select at least one role.']);
        }
        if (array_intersect($roles, [Role::Landlord->value, Role::Tenant->value]) !== [] && blank($data['email'] ?? null)) {
            throw ValidationException::withMessages(['data.email' => 'Email is required for Tenant and Landlord accounts.']);
        }
        if (in_array(Role::Admin->value, $roles, true) && in_array(Role::Superadmin->value, $roles, true)) {
            throw ValidationException::withMessages(['data.roles' => 'A person is either an Admin or a Superadmin, not both.']);
        }
        $changed = array_merge(array_diff($roles, $held), array_diff($held, $roles));
        $changing = $changed !== [];
        foreach ($changed as $r) {
            if (! in_array($r, UserResource::allowedRoles($actor), true)) {
                throw ValidationException::withMessages(['data.roles' => 'You are not allowed to assign or remove the '.Role::from($r)->getLabel().' role.']);
            }
        }

        $extras = [
            'roles' => $roles, 'changing' => $changing,
            'profile' => Arr::only((array) ($data['profile'] ?? []), ['date_of_birth', 'gender', 'nationality', 'id_type', 'id_number', 'id_expiry_date', 'address_line', 'city', 'country', 'emergency_contact_name', 'emergency_contact_phone']),
            'landlord' => Arr::except((array) ($data['landlord'] ?? []), ['documents']),
            'documents' => array_values(array_filter((array) Arr::get($data, 'landlord.documents', []))),
            'tenant' => (array) ($data['tenant'] ?? []),
        ];
        foreach (['email' => 'email_verified', 'phone' => 'phone_verified'] as $col => $flag) {
            $on = (bool) ($data[$flag] ?? false);
            $has = $record?->{$col.'_verified_at'};
            if ($on && ! $has) {
                $data[$col.'_verified_at'] = now();
            }
            if (! $on && $has) {
                $data[$col.'_verified_at'] = null;
            }
            if ($on && $has) {
                unset($data[$col.'_verified_at']);
            }
        }
        if ($record) {
            unset($data['status']);
        }                           // status changes only through the audited suspend / reactivate action
        $this->extras = $extras;

        return Arr::except($data, ['roles', 'profile', 'landlord', 'tenant', 'email_verified', 'phone_verified']);
    }

    protected function persistExtras(User $user): void
    {
        $x = $this->extras;
        if ($x['changing']) {
            $old = array_map(fn ($r) => $r->value, $user->heldRoles());
            $user->syncRoles($x['roles']);
            Audit::log('user.role_assigned', $user, ['roles' => $old], ['roles' => $x['roles']]);
        }
        $profile = array_filter($x['profile'], fn ($value) => $value !== null && $value !== '');
        if ($profile) {
            $user->profile()->updateOrCreate([], $x['profile']);
        }
        if (in_array(Role::Landlord->value, $x['roles'], true)) {
            $existingDetail = $user->landlordDetail()->first();
            $landlordData = $x['landlord'];
            if (! $existingDetail) {
                $landlordData = ['ownership_type' => filled($landlordData['company_name'] ?? null) ? 'company' : 'individual'] + $landlordData;
            }
            $detail = $user->landlordDetail()->updateOrCreate([], $landlordData);
            if (! $existingDetail && auth()->user()?->isStaff()) {
                $detail->update(['verification_status' => VerificationStatus::Verified, 'verified_by' => auth()->id(), 'verified_at' => now()]);
                Audit::log('landlord.verified_on_creation', $user, null, ['by' => auth()->id(), 'automatic' => true]);
            }
            if ($x['documents']) {
                app(AttachmentService::class)->attachStored($detail, $x['documents'], 'documents', auth()->user());
            }
        }
        if (in_array(Role::Tenant->value, $x['roles'], true)) {
            $user->tenantDetail()->updateOrCreate([], array_merge(['household_size' => 1], array_filter($x['tenant'], fn ($value) => $value !== null)));
        }
    }

    protected function fillUserExtras(array $data, User $record): array
    {
        $data['roles'] = array_map(fn ($r) => $r->value, $record->heldRoles());
        $data['email_verified'] = $record->email_verified_at !== null;
        $data['phone_verified'] = $record->phone_verified_at !== null;
        $data['profile'] = $record->profile?->only(['date_of_birth', 'gender', 'nationality', 'id_type', 'id_number', 'id_expiry_date', 'address_line', 'city', 'country', 'emergency_contact_name', 'emergency_contact_phone']) ?? [];
        $data['landlord'] = $record->landlordDetail?->only(['ownership_type', 'company_name', 'trade_license_number', 'trade_license_expiry', 'tax_registration_number', 'iban', 'bank_name', 'properties_owned_estimate', 'about']) ?? ['ownership_type' => 'individual'];
        $data['tenant'] = $record->tenantDetail?->only(['occupation', 'employer', 'monthly_income', 'household_size', 'current_address', 'has_pets', 'rental_history_notes']) ?? [];

        return $data;
    }
}
