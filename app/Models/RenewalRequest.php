<?php

namespace App\Models;

use App\Enums\RequestStatus;
use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class RenewalRequest extends Model
{
    use SoftDeletes, Auditable;

    protected $guarded = ['id'];
    protected function casts(): array
    {
        return [
            'proposed_start_date' => 'date', 'proposed_end_date' => 'date', 'counter_start_date' => 'date', 'counter_end_date' => 'date',
            'proposed_annual_rent' => 'decimal:2', 'proposed_security_deposit' => 'decimal:2',
            'counter_annual_rent' => 'decimal:2', 'counter_security_deposit' => 'decimal:2',
            'decided_at' => 'datetime', 'status' => RequestStatus::class,
        ];
    }
    public function rental() { return $this->belongsTo(Rental::class); }
    public function tenant() { return $this->belongsTo(User::class, 'tenant_id'); }
    public function landlord() { return $this->belongsTo(User::class, 'landlord_id'); }
    public function newRental() { return $this->belongsTo(Rental::class, 'new_rental_id'); }
    public function approvals() { return $this->morphMany(ApprovalRequest::class, 'subject'); }
}
