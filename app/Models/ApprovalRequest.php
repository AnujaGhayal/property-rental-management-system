<?php

namespace App\Models;

use App\Enums\ApprovalStatus;
use App\Enums\ApprovalType;
use Illuminate\Database\Eloquent\Model;

class ApprovalRequest extends Model
{
    protected $guarded = ['id'];
    protected $hidden = ['token_hash'];
    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'decided_at' => 'datetime', 'status' => ApprovalStatus::class, 'type' => ApprovalType::class];
    }
    public function subject() { return $this->morphTo(); }
    public function approver() { return $this->belongsTo(User::class, 'approver_id'); }
    public function requester() { return $this->belongsTo(User::class, 'requested_by'); }
    public function decider() { return $this->belongsTo(User::class, 'decided_by'); }
    public function notifications() { return $this->hasMany(NotificationLog::class, 'approval_id'); }
    public function isPending(): bool { return $this->status === ApprovalStatus::Pending && $this->expires_at->isFuture(); }
}
