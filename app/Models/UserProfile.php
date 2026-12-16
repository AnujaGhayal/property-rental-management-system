<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UserProfile extends Model
{
    protected $guarded = ['id'];
    protected function casts(): array { return ['date_of_birth' => 'date', 'id_expiry_date' => 'date']; }
    public function user() { return $this->belongsTo(User::class); }
}
