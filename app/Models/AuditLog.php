<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AuditLog extends Model
{
    public const UPDATED_AT = null;
    protected $guarded = ['id'];
    protected function casts(): array { return ['old_values' => 'array', 'new_values' => 'array', 'created_at' => 'datetime']; }
    public function user() { return $this->belongsTo(User::class); }
    public function subject() { return $this->morphTo(); }
    public function save(array $options = []) { if ($this->exists) throw new \LogicException('Audit logs are immutable.'); return parent::save($options); }
    public function delete() { throw new \LogicException('Audit logs cannot be deleted.'); }
}
