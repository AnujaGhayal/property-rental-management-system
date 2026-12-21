<?php

namespace App\Models;

use App\Enums\Furnishing;
use App\Enums\PropertyType;
use App\Enums\RequestStatus;
use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/** A tenant-proposed property. Becomes a real Property only after the named landlord approves. */
class PropertySubmission extends Model
{
    use SoftDeletes, Auditable;

    protected $guarded = ['id'];
    protected function casts(): array
    {
        return ['decided_at' => 'datetime', 'annual_rent' => 'decimal:2', 'security_deposit' => 'decimal:2', 'area_sqm' => 'decimal:2',
            'type' => PropertyType::class, 'furnishing' => Furnishing::class, 'status' => RequestStatus::class];
    }
    public function tenant() { return $this->belongsTo(User::class, 'tenant_id'); }
    public function decider() { return $this->belongsTo(User::class, 'decided_by'); }
    public function landlord() { return $this->belongsTo(User::class, 'landlord_id'); }
    public function property() { return $this->belongsTo(Property::class); }
    public function attachments() { return $this->morphMany(Attachment::class, 'attachable'); }
    public function approvals() { return $this->morphMany(ApprovalRequest::class, 'subject'); }
}
