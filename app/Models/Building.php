<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Building extends Model
{
    use SoftDeletes, Auditable;

    protected $guarded = ['id'];
    protected function casts(): array { return ['has_parking' => 'boolean', 'has_elevator' => 'boolean']; }
    public function property() { return $this->belongsTo(Property::class); }
    public function units() { return $this->hasMany(Unit::class); }
}
