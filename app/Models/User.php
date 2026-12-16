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
    use HasFactory, HasRoles, SoftDeletes, Auditable;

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
        return $this->status === 'active' && $this->isVerified() && $this->primaryRole() !== null;
    }

    public function isVerified(): bool
    {
        return $this->email_verified_at !== null || $this->phone_verified_at !== null;
    }

    public function primaryRole(): ?Role
    {
        foreach ([Role::Superadmin, Role::Admin, Role::Landlord, Role::Tenant] as $r) {
            if ($this->hasRole($r->value)) return $r;
        }
        return null;
    }

    public function isSuperadmin(): bool { return $this->hasRole(Role::Superadmin->value); }
    public function isAdmin(): bool { return $this->hasRole(Role::Admin->value); }
    public function isStaff(): bool { return $this->isSuperadmin() || $this->isAdmin(); }
    public function isLandlord(): bool { return $this->hasRole(Role::Landlord->value); }
    public function isTenant(): bool { return $this->hasRole(Role::Tenant->value); }

    /** Destination for a notification channel, only if that contact point is verified. */
    public function routeFor(string $channel): ?string
    {
        return match ($channel) {
            'email' => $this->email_verified_at ? $this->email : null,
            'sms' => $this->phone_verified_at ? $this->phone : null,
            default => null,
        };
    }

    public function profile(): HasOne { return $this->hasOne(UserProfile::class); }
    public function landlordDetail(): HasOne { return $this->hasOne(LandlordDetail::class); }
    public function tenantDetail(): HasOne { return $this->hasOne(TenantDetail::class); }
    public function properties(): HasMany { return $this->hasMany(Property::class, 'owner_id'); }
    public function rentalsAsTenant(): HasMany { return $this->hasMany(Rental::class, 'tenant_id'); }
    public function rentalsAsLandlord(): HasMany { return $this->hasMany(Rental::class, 'landlord_id'); }
    public function notificationLogs(): HasMany { return $this->hasMany(NotificationLog::class); }
}
