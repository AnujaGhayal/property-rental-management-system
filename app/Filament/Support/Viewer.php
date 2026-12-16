<?php

namespace App\Filament\Support;

use App\Models\User;

/** Small helpers shared by Filament pages/resources/widgets for role + permission checks. */
class Viewer
{
    public static function user(): ?User
    {
        $u = auth()->user();
        return $u instanceof User ? $u : null;
    }

    public static function is(string $role): bool
    {
        $u = self::user();
        return (bool) $u && match ($role) {
            'superadmin' => $u->isSuperadmin(), 'admin' => $u->isAdmin(), 'landlord' => $u->isLandlord(), 'tenant' => $u->isTenant(), 'staff' => $u->isStaff(),
            default => false,
        };
    }

    /** Superadmin always; Admin only with the permission. */
    public static function can(string $permission): bool
    {
        $u = self::user();
        return (bool) $u && ($u->isSuperadmin() || ($u->isAdmin() && $u->can($permission)));
    }
}
