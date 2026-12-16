<?php

namespace App\Models;

use App\Enums\VerificationStatus;
use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;

class LandlordDetail extends Model
{
    use Auditable;

    protected $guarded = ['id'];
    protected function casts(): array
    {
        return ['trade_license_expiry' => 'date', 'verified_at' => 'datetime', 'verification_status' => VerificationStatus::class];
    }
    public function user() { return $this->belongsTo(User::class); }
    public function verifier() { return $this->belongsTo(User::class, 'verified_by'); }
    public function attachments() { return $this->morphMany(Attachment::class, 'attachable'); }
}
