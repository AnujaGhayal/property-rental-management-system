<?php

namespace App\Models;

use App\Enums\Role;
use App\Models\Concerns\Auditable;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasName;
use Filament\Panel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable implements FilamentUser, HasName
{
    use Auditable, HasFactory, HasRoles, SoftDeletes;

    protected $guarded = ['id'];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'phone_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    public function getFilamentName(): string
    {
        return $this->name ?: ($this->email ?? $this->phone ?? 'User');
    }

    public function canAccessPanel(Panel $panel): bool
    {
        $roles = $this->heldRoles();

        return $this->status === 'active' && $this->isVerified() && $roles !== [];
    }

    public function isVerified(): bool
    {
        return $this->email_verified_at !== null || $this->phone_verified_at !== null;
    }

    /** Every role this account holds, highest first. */
    public function heldRoles(): array
    {
        return array_values(array_filter([Role::Superadmin, Role::Admin, Role::Landlord, Role::Tenant], fn (Role $r) => $this->hasRole($r->value)));
    }

    /**
     * The role the signed-in user is currently acting as (chosen at sign-in or via the role switcher).
     * Only meaningful for the authenticated user themselves; for anyone else, or outside a web session, null = no restriction.
     */
    public function activeRole(): ?Role
    {
        if (! app()->bound('request') || ! request()->hasSession() || (int) auth()->id() !== (int) $this->getKey()) {
            return null;
        }
        $r = Role::tryFrom((string) request()->session()->get('active_role'));

        return $r && $this->hasRole($r->value) ? $r : null;
    }

    /** The acting role if one is chosen, otherwise the highest role held. */
    public function primaryRole(): ?Role
    {
        return $this->activeRole() ?? ($this->heldRoles()[0] ?? null);
    }

    private function actsAs(Role $role): bool
    {
        if (! $this->hasRole($role->value)) {
            return false;
        }
        $active = $this->activeRole();

        return $active === null || $active === $role;
    }

    public function isSuperadmin(): bool
    {
        return $this->actsAs(Role::Superadmin);
    }

    public function isAdmin(): bool
    {
        return $this->actsAs(Role::Admin);
    }

    public function isStaff(): bool
    {
        return $this->isSuperadmin() || $this->isAdmin();
    }

    public function isLandlord(): bool
    {
        return $this->actsAs(Role::Landlord);
    }

    public function isTenant(): bool
    {
        return $this->actsAs(Role::Tenant);
    }

    /** True if the account holds the role, whichever role it is currently acting as (use for data about OTHER people). */
    public function holdsRole(Role $role): bool
    {
        return $this->hasRole($role->value);
    }

    /** Destination for a notification channel, only if that contact point is verified. */
    public function routeFor(string $channel): ?string
    {
        return match ($channel) {
            'email' => $this->email_verified_at ? $this->email : null,
            'sms' => config('prms.sms_enabled') && $this->phone_verified_at ? $this->phone : null,
            default => null,
        };
    }

    public function profile(): HasOne
    {
        return $this->hasOne(UserProfile::class);
    }

    public function landlordDetail(): HasOne
    {
        return $this->hasOne(LandlordDetail::class);
    }

    public function tenantDetail(): HasOne
    {
        return $this->hasOne(TenantDetail::class);
    }

    public function properties(): HasMany
    {
        return $this->hasMany(Property::class, 'owner_id');
    }

    public function rentalsAsTenant(): HasMany
    {
        return $this->hasMany(Rental::class, 'tenant_id');
    }

    public function rentalsAsLandlord(): HasMany
    {
        return $this->hasMany(Rental::class, 'landlord_id');
    }

    public function notificationLogs(): HasMany
    {
        return $this->hasMany(NotificationLog::class);
    }
}
