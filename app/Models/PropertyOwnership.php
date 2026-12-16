<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PropertyOwnership extends Model
{
    protected $guarded = ['id'];
    protected function casts(): array { return ['acquired_on' => 'date', 'ownership_share' => 'decimal:2']; }
    public function property() { return $this->belongsTo(Property::class); }
    public function owner() { return $this->belongsTo(User::class, 'owner_id'); }
    public function attachments() { return $this->morphMany(Attachment::class, 'attachable'); }
}
