<?php

namespace App\Models;

use App\Enums\AgreementStatus;
use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Agreement extends Model
{
    use SoftDeletes, Auditable;

    /** Once locked (first signature), only these columns may change. */
    private const MUTABLE_AFTER_LOCK = ['status', 'updated_at', 'tenant_signed_at', 'tenant_signed_ip', 'tenant_signature_name',
        'landlord_signed_at', 'landlord_signed_ip', 'landlord_signature_name', 'content_hash'];

    protected $guarded = ['id'];
    protected function casts(): array
    {
        return [
            'terms' => 'array', 'start_date' => 'date', 'end_date' => 'date', 'status' => AgreementStatus::class,
            'tenant_signed_at' => 'datetime', 'landlord_signed_at' => 'datetime', 'locked_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (Agreement $a) {
            if ($a->getOriginal('locked_at') === null) return;
            $illegal = array_diff(array_keys($a->getDirty()), self::MUTABLE_AFTER_LOCK);
            if ($illegal) {
                throw new \DomainException('A signed agreement is immutable; create a new version instead. Attempted: '.implode(', ', $illegal));
            }
            // already-recorded signatures can never be altered
            foreach (['tenant_signed_at', 'landlord_signed_at'] as $f) {
                if ($a->getOriginal($f) !== null && $a->isDirty($f)) throw new \DomainException('Existing signatures cannot be changed.');
            }
        });
        static::deleting(function (Agreement $a) {
            if ($a->locked_at !== null) throw new \DomainException('A signed agreement cannot be deleted.');
        });
    }

    public function rental() { return $this->belongsTo(Rental::class); }
    public function parent() { return $this->belongsTo(Agreement::class, 'parent_agreement_id'); }
    public function children() { return $this->hasMany(Agreement::class, 'parent_agreement_id'); }
    public function template() { return $this->belongsTo(AgreementTemplate::class); }
    public function amendments() { return $this->hasMany(AgreementAmendment::class); }
    public function attachments() { return $this->morphMany(Attachment::class, 'attachable'); }
    public function approvals() { return $this->morphMany(ApprovalRequest::class, 'subject'); }
    public function isFullySigned(): bool { return $this->tenant_signed_at !== null && $this->landlord_signed_at !== null; }
    public function isLocked(): bool { return $this->locked_at !== null; }
}
