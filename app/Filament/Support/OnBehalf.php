<?php

namespace App\Filament\Support;

use App\Enums\Role;
use App\Models\User;
use App\Support\Audit;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Validation\ValidationException;

/**
 * Lets an Admin / Superadmin start a tenant-side request (New Rental application, Renewal, Mid-term request) FOR a tenant.
 * The request is exactly what the tenant would have submitted: the landlord still decides, and every signature / acceptance
 * remains the tenant's own. The act is written to the audit log as "created on behalf".
 */
final class OnBehalf
{
    public static function staff(): bool
    {
        return Viewer::is('staff');
    }

    /** Staff may use these forms when they hold the matching permission. */
    public static function canCreate(string $permission): bool
    {
        return Viewer::is('tenant') || (self::staff() && Viewer::can($permission));
    }

    /** First field of the form, only shown to staff. */
    public static function tenantSelect(): Select
    {
        $label = fn (User $u) => $u->name.' ('.($u->email ?? $u->phone).')';

        return Select::make('tenant_id')->label('Tenant (you are acting on their behalf)')->visible(fn () => self::staff())->required(fn () => self::staff())
            ->searchable()->native(false)->live()->dehydrated()
            ->getSearchResultsUsing(fn (string $search) => User::role(Role::Tenant->value)->where('status', 'active')
                ->where(fn ($q) => $q->where('name', 'like', "%$search%")->orWhere('email', 'like', "%$search%")->orWhere('phone', 'like', "%$search%"))
                ->orderBy('name')->limit(50)->get()->mapWithKeys(fn (User $u) => [$u->id => $label($u)])->all())
            ->options(fn () => User::role(Role::Tenant->value)->where('status', 'active')->orderBy('name')->limit(50)->get()->mapWithKeys(fn (User $u) => [$u->id => $label($u)])->all())
            ->getOptionLabelUsing(fn ($value) => ($u = User::find($value)) ? $label($u) : null)
            ->afterStateUpdated(fn ($state, \Filament\Schemas\Components\Utilities\Set $set) => $set('rental_id', null))
            ->createOptionForm([
                \Filament\Forms\Components\TextInput::make('name')->required()->minLength(3)->maxLength(160)->rule(new \App\Rules\PersonName),
                \Filament\Forms\Components\TextInput::make('email')->email()->maxLength(190)->unique('users', 'email')->requiredWithout('phone'),
                \Filament\Forms\Components\TextInput::make('phone')->maxLength(30)->tel()->rule(new \App\Rules\InternationalPhone)->unique('users', 'phone')->requiredWithout('email')->helperText('E-mail or mobile (or both). The tenant signs in with a one-time code sent there.'),
            ])->createOptionModalHeading('Add a tenant who has no account yet')
            ->createOptionAction(fn ($action) => $action->visible(fn () => self::staff() && Viewer::can('tenants.manage')))
            ->createOptionUsing(function (array $data) {
                abort_unless(self::staff() && Viewer::can('tenants.manage'), 403);
                $data['email'] = filled($data['email'] ?? null) ? mb_strtolower(trim($data['email'])) : null;
                $data['phone'] = filled($data['phone'] ?? null) ? \App\Services\OtpService::normalise($data['phone']) : null;
                if ($data['email'] && User::where('email', $data['email'])->exists()) throw ValidationException::withMessages(['email' => 'An account already uses this e-mail address.']);
                if ($data['phone'] && User::where('phone', $data['phone'])->exists()) throw ValidationException::withMessages(['phone' => 'An account already uses this mobile number.']);
                $u = User::create(['name' => $data['name'], 'email' => $data['email'] ?? null, 'phone' => $data['phone'] ?? null, 'status' => 'active',
                    'password' => \Illuminate\Support\Str::random(40), 'email_verified_at' => ! empty($data['email']) ? now() : null, 'phone_verified_at' => ! empty($data['phone']) ? now() : null]);
                $u->assignRole(Role::Tenant->value);
                \App\Models\TenantDetail::create(['user_id' => $u->id, 'household_size' => 1]);
                Audit::log('user.created_on_behalf_flow', $u, null, ['role' => 'tenant', 'by' => auth()->id()]);

                return $u->getKey();
            })
            ->helperText('The tenant is notified. The landlord still decides, and the tenant signs any agreement themselves. Not listed? Use the + to add them.');
    }

    /** The tenant a form is currently about: the picked tenant for staff, otherwise the signed-in tenant. */
    public static function tenantId(Get $get): ?int
    {
        return self::staff() ? ($get('tenant_id') ? (int) $get('tenant_id') : null) : auth()->id();
    }

    /** Server-side: the tenant the request is for. Staff must pick an active tenant account and hold the permission. */
    public static function resolveTenant(array $data, string $permission): User
    {
        $actor = auth()->user();
        if (! self::staff()) return $actor;
        abort_unless(Viewer::can($permission), 403);
        $tenant = User::find($data['tenant_id'] ?? 0);
        if (! $tenant || $tenant->status !== 'active' || ! $tenant->holdsRole(Role::Tenant)) {
            throw ValidationException::withMessages(['data.tenant_id' => 'Select an active tenant account.']);
        }
        if ($tenant->is($actor)) throw ValidationException::withMessages(['data.tenant_id' => 'You cannot raise a request for yourself as staff — switch to your Tenant role to do that.']);

        return $tenant;
    }

    public static function audit(string $action, $record, User $tenant): void
    {
        if (self::staff()) Audit::log($action, $record, null, ['on_behalf_of' => $tenant->id, 'tenant' => $tenant->name], 'Created by staff on behalf of the tenant');
    }
}
