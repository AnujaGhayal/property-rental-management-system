<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class NotificationLog extends Model
{
    protected $guarded = ['id'];
    protected function casts(): array { return ['sent_at' => 'datetime', 'read_at' => 'datetime']; }
    public function user() { return $this->belongsTo(User::class); }
    public function approval() { return $this->belongsTo(ApprovalRequest::class, 'approval_id'); }
}
