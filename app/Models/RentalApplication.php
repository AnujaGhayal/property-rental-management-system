<?php

namespace App\Models;

use App\Enums\ApplicationStatus;
use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class RentalApplication extends Model
{
    use SoftDeletes, Auditable;

    /** Statuses that hold the unit / count as an open application. */
    public const OPEN = ['submitted', 'info_requested', 'accepted'];

    protected $guarded = ['id'];
    protected function casts(): array
    {
        return [
            'desired_start_date' => 'date', 'reservation_expires_at' => 'datetime', 'decided_at' => 'datetime',
            'has_pets' => 'boolean', 'monthly_income' => 'decimal:2', 'status' => ApplicationStatus::class,
        ];
    }
    public function unit() { return $this->belongsTo(Unit::class); }
    public function tenant() { return $this->belongsTo(User::class, 'tenant_id'); }
    public function landlord() { return $this->belongsTo(User::class, 'landlord_id'); }
    public function rental() { return $this->belongsTo(Rental::class); }
    public function approvals() { return $this->morphMany(ApprovalRequest::class, 'subject'); }
    public function attachments() { return $this->morphMany(Attachment::class, 'attachable'); }
    public function isOpen(): bool { return in_array($this->status->value, self::OPEN, true); }
}
