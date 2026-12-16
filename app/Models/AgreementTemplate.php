<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AgreementTemplate extends Model
{
    protected $guarded = ['id'];
    protected function casts(): array { return ['is_default' => 'boolean']; }
}
