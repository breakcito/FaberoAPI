<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MuestraExterna extends Model
{
    protected $table = 'muestra_externa';

    public $timestamps = false;

    protected $fillable = [
        'id_empleado_registro',
        'id_proveedor_minero',
        'correlativo',
        'numero_correlativo',
        'created_at',
        'codigo_cliente',
        'fecha_hora_ingreso',
    ];
}
