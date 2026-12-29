<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class JoiningContract extends Model
{
    protected $table = 'joining_contracts';
    protected $casts = ['signed_at' => 'datetime', 'terminated_at' => 'datetime'];
}
