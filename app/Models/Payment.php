<?php

namespace App\Models;

use App\Enums\PaymentStatus;
use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;

/** Simulated payment. No real money or card data is ever handled. */
class Payment extends Model
{
    use Auditable;

    protected $guarded = ['id'];
    protected function casts(): array { return ['amount' => 'decimal:2', 'paid_at' => 'datetime', 'status' => PaymentStatus::class]; }
    public function instalment() { return $this->belongsTo(Instalment::class); }
    public function rental() { return $this->belongsTo(Rental::class); }
    public function payer() { return $this->belongsTo(User::class, 'payer_id'); }
    public function recorder() { return $this->belongsTo(User::class, 'recorded_by'); }
}
