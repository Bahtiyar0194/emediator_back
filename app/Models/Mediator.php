<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Mediator extends Model
{
    use HasFactory;
    protected $table = 'mediators';
    protected $primaryKey = 'id';

    // Анкета для каталога: документам (снимок медиатора) и их сторонам эти поля не нужны
    protected $hidden = ['cert_file', 'registry_url', 'location_id', 'languages', 'specializations', 'about'];
}
