<?php

namespace App\Models;

use App\Enums\MidTermRequestType;
use Illuminate\Database\Eloquent\Model;

class AgreementAmendment extends Model
{
    protected $guarded = ['id'];
    protected function casts(): array { return ['effective_date' => 'date', 'changes' => 'array', 'type' => MidTermRequestType::class]; }
    public function agreement() { return $this->belongsTo(Agreement::class); }
    public function amendedAgreement() { return $this->belongsTo(Agreement::class, 'amended_agreement_id'); }
    public function request() { return $this->belongsTo(MidTermRequest::class, 'mid_term_request_id'); }
}
