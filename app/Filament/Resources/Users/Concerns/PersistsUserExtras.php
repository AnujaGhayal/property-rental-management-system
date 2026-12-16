<?php

namespace App\Filament\Resources\Users\Concerns;

use App\Enums\Role;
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
        $role = $data['role'] ?? null;
        if ($record && $record->is($actor)) {
            $role = $record->primaryRole()?->value;                    // nobody changes their own role
        } elseif ($record && ! $record->primaryRole()) {
            // roleless legacy rows may be given a role below
        } elseif ($record && $role === null) {
            $role = $record->primaryRole()?->value;                    // field was disabled (not dehydrated)
        }
        if (! Role::tryFrom((string) $role)) {
            throw ValidationException::withMessages(['data.role' => 'Select a role.']);
        }
        $changing = ! $record || $record->primaryRole()?->value !== $role;
        if ($changing && ! in_array($role, UserResource::allowedRoles($actor), true)) {
            throw ValidationException::withMessages(['data.role' => 'You are not allowed to assign the '.Role::from($role)->getLabel().' role.']);
        }

        $extras = [
            'role' => $role, 'changing' => $changing,
            'profile' => Arr::only((array) ($data['profile'] ?? []), ['date_of_birth', 'gender', 'nationality', 'id_type', 'id_number', 'id_expiry_date', 'address_line', 'city', 'country', 'emergency_contact_name', 'emergency_contact_phone']),
            'landlord' => Arr::except((array) ($data['landlord'] ?? []), ['documents']),
            'documents' => array_values(array_filter((array) Arr::get($data, 'landlord.documents', []))),
            'tenant' => (array) ($data['tenant'] ?? []),
        ];
        foreach (['email' => 'email_verified', 'phone' => 'phone_verified'] as $col => $flag) {
            $on = (bool) ($data[$flag] ?? false);
            $has = $record?->{$col.'_verified_at'};
            if ($on && ! $has) $data[$col.'_verified_at'] = now();
            if (! $on && $has) $data[$col.'_verified_at'] = null;
            if ($on && $has) unset($data[$col.'_verified_at']);
        }
        if ($record) unset($data['status']);                           // status changes only through the audited suspend / reactivate action
        $this->extras = $extras;

        return Arr::except($data, ['role', 'profile', 'landlord', 'tenant', 'email_verified', 'phone_verified']);
    }

    protected function persistExtras(User $user): void
    {
        $x = $this->extras;
        if ($x['changing']) {
            $old = $user->primaryRole()?->value;
            $user->syncRoles([$x['role']]);
            Audit::log('user.role_assigned', $user, ['role' => $old], ['role' => $x['role']]);
        }
        $profile = array_filter($x['profile'], fn ($value) => $value !== null && $value !== '');
        if ($profile) $user->profile()->updateOrCreate([], $x['profile']);
        if ($x['role'] === Role::Landlord->value) {
            $detail = $user->landlordDetail()->updateOrCreate([], $x['landlord'] ?: ['ownership_type' => 'individual']);
            if ($x['documents']) app(AttachmentService::class)->attachStored($detail, $x['documents'], 'documents', auth()->user());
        }
        if ($x['role'] === Role::Tenant->value) {
            $user->tenantDetail()->updateOrCreate([], array_merge(['household_size' => 1], array_filter($x['tenant'], fn ($value) => $value !== null)));
        }
    }

    protected function fillUserExtras(array $data, User $record): array
    {
        $data['role'] = $record->primaryRole()?->value;
        $data['email_verified'] = $record->email_verified_at !== null;
        $data['phone_verified'] = $record->phone_verified_at !== null;
        $data['profile'] = $record->profile?->only(['date_of_birth', 'gender', 'nationality', 'id_type', 'id_number', 'id_expiry_date', 'address_line', 'city', 'country', 'emergency_contact_name', 'emergency_contact_phone']) ?? [];
        $data['landlord'] = $record->landlordDetail?->only(['ownership_type', 'company_name', 'trade_license_number', 'trade_license_expiry', 'tax_registration_number', 'iban', 'bank_name', 'properties_owned_estimate', 'about']) ?? ['ownership_type' => 'individual'];
        $data['tenant'] = $record->tenantDetail?->only(['occupation', 'employer', 'monthly_income', 'household_size', 'current_address', 'has_pets', 'rental_history_notes']) ?? [];

        return $data;
    }
}
