<?php

namespace App\Models;

use App\Enums\InstalmentStatus;
use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;

class Instalment extends Model
{
    use Auditable;

    protected $guarded = ['id'];
    protected function casts(): array
    {
        return ['period_start' => 'date', 'period_end' => 'date', 'due_date' => 'date', 'amount' => 'decimal:2', 'paid_amount' => 'decimal:2',
            'paid_at' => 'datetime', 'reminder_sent_at' => 'datetime', 'status' => InstalmentStatus::class];
    }
    public function rental() { return $this->belongsTo(Rental::class); }
    public function agreement() { return $this->belongsTo(Agreement::class); }
    public function payments() { return $this->hasMany(Payment::class); }

    public function getOutstandingAttribute(): string
    {
        if (in_array($this->status, [InstalmentStatus::Paid, InstalmentStatus::Waived, InstalmentStatus::Cancelled], true)) return '0.00';
        return bcsub((string) $this->amount, (string) $this->paid_amount, 2);
    }

    /** Status shown to users: unpaid instalments past their due date are "overdue". */
    public function getDisplayStatusAttribute(): InstalmentStatus
    {
        if (in_array($this->status, [InstalmentStatus::Scheduled, InstalmentStatus::PartiallyPaid], true) && $this->due_date->lt(today())) {
            return InstalmentStatus::Overdue;
        }
        return $this->status;
    }

    public function isPayable(): bool { return in_array($this->status, [InstalmentStatus::Scheduled, InstalmentStatus::PartiallyPaid], true); }
}
