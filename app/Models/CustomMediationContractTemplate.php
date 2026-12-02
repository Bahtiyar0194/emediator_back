<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CustomMediationContractTemplate extends Model
{
    use HasFactory;
    protected $table = 'custom_mediation_contract_templates';
    protected $primaryKey = 'template_id';
}
