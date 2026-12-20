<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SucursalUsuario extends Model
{
    protected $table = 'sucursal_usuario';

    public $timestamps = false;

    protected $fillable = [
        'id_usuario',
        'id_sucursal',
    ];
}
