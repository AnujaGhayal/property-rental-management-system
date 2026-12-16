<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TenantDetail extends Model
{
    protected $guarded = ['id'];
    protected function casts(): array { return ['monthly_income' => 'decimal:2', 'has_pets' => 'boolean']; }
    public function user() { return $this->belongsTo(User::class); }
}
