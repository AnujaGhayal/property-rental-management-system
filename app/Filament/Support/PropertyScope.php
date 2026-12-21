<?php

namespace App\Filament\Support;

use App\Models\Property;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/** Which properties a user may attach units to — used for form options and server-side checks. */
final class PropertyScope
{
    /** Landlords: their own properties. Staff: everything when they hold $permission. Everyone else: nothing. */
    public static function properties(?User $u, string $permission): Builder
    {
        $q = Property::query();
        if (! $u) return $q->whereRaw('1 = 0');
        if ($u->isLandlord()) return $q->where('owner_id', $u->id);
        if (ToolsKit::can($permission, $u)) return $q;

        return $q->whereRaw('1 = 0');
    }

    public static function assertProperty(?int $propertyId, string $permission, string $field = 'data.property_id'): Property
    {
        $p = $propertyId ? self::properties(auth()->user(), $permission)->find($propertyId) : null;
        if (! $p) {
            throw ValidationException::withMessages([$field => 'Select one of your own properties.']);
        }

        return $p;
    }

}
