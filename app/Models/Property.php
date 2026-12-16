<?php

namespace App\Models;

use App\Enums\PropertyStatus;
use App\Enums\PropertyType;
use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Property extends Model
{
    use SoftDeletes, Auditable;

    protected $guarded = ['id'];
    protected function casts(): array
    {
        return ['amenities' => 'array', 'verified_at' => 'datetime', 'status' => PropertyStatus::class, 'type' => PropertyType::class];
    }

    public function owner() { return $this->belongsTo(User::class, 'owner_id'); }
    public function buildings() { return $this->hasMany(Building::class); }
    public function units() { return $this->hasMany(Unit::class); }
    public function ownerships() { return $this->hasMany(PropertyOwnership::class); }
    public function rentals() { return $this->hasMany(Rental::class); }
    public function attachments() { return $this->morphMany(Attachment::class, 'attachable'); }
    public function verifier() { return $this->belongsTo(User::class, 'verified_by'); }

    public function isPubliclyAvailable(): bool { return $this->status === PropertyStatus::Verified; }

    public function scopeVerified(Builder $q): Builder { return $q->where('status', PropertyStatus::Verified->value); }
    public function scopeOwnedBy(Builder $q, User $u): Builder { return $q->where('owner_id', $u->id); }
}
