<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Blending extends Model
{
    protected $table = 'blending';

    public $timestamps = false;

    protected $fillable = [
        'id_empresa', // siempre el id 1 de fabero
        'id_empleado_registro',
        'id_empleado_confirma',
        //
        'correlativo', // <año>-BL-<XXX> : 26-BL-003
        'numero_correlativo', // 3
        //
        'fecha_hora_blending', // lo pone el usuario
        'observacion',
        'notas',
        //
        'fecha_hora_confirmacion',
        'esta_confirmado',
        //
        'peso_neto', // el total mezclado/acumulado
        'peso_actual', // va disminuyendo a medida que se va utilizando en otros blends o despachos o aumentando si se agregan lotes o disminuir si se quitan lotes. 
        //
        'ley_oro', // onzas por tonelada
        'ley_plata', // // onzas por tonelada
        'ley_humedad', // porcentaje
        'ley_recuperacion', // porcentaje
        //
        'evidencias',
        //
        'log_cambios',
        'created_at',
    ];
}
