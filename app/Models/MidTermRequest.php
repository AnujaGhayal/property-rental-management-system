<?php

namespace App\Models;

use App\Enums\MidTermRequestType;
use App\Enums\RequestStatus;
use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/** A tenant's request to change an ACTIVE rental. Not to be confused with the "Midterm" rental registration. */
class MidTermRequest extends Model
{
    use SoftDeletes, Auditable;

    protected $guarded = ['id'];
    protected function casts(): array
    {
        return ['effective_date' => 'date', 'payload' => 'array', 'decided_at' => 'datetime',
            'type' => MidTermRequestType::class, 'status' => RequestStatus::class];
    }
    public function rental() { return $this->belongsTo(Rental::class); }
    public function tenant() { return $this->belongsTo(User::class, 'tenant_id'); }
    public function landlord() { return $this->belongsTo(User::class, 'landlord_id'); }
    public function amendmentAgreement() { return $this->belongsTo(Agreement::class, 'amendment_agreement_id'); }
    public function approvals() { return $this->morphMany(ApprovalRequest::class, 'subject'); }
    public function attachments() { return $this->morphMany(Attachment::class, 'attachable'); }
}
