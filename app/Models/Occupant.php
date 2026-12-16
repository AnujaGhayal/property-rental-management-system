<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Occupant extends Model
{
    use SoftDeletes, Auditable;

    protected $guarded = ['id'];
    protected function casts(): array { return ['date_of_birth' => 'date', 'moved_in_on' => 'date', 'moved_out_on' => 'date']; }
    public function rental() { return $this->belongsTo(Rental::class); }
}
