<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class MediationContractTypicalPoint extends Model
{
    use HasFactory;
    protected $table = 'mediation_contract_typical_points';
    protected $primaryKey = 'point_id';
}