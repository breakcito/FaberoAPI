<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Despacho extends Model
{
    protected $table = 'despacho';

    public $timestamps = false;

    protected $fillable = [
        'id_empresa', //  que empresa hace la venta, fabero o darme. Autoelegir Fabero en base al ID
        'id_cliente', // a que planta/cliente va la carga
        'id_punto_destino', // a donde va la carga
        //
        'id_empleado_registro',
        'id_empleado_anulacion',
        'id_empleado_fin', // quien finaliza/termina el despacho
        //
        'correlativo', // <año>-DES-<numero correlativo>: 26-DES-003
        'numero_correlativo', // 3
        //
        'fecha_hora_anulacion',
        'es_anulado',// bool
        'esta_finalizado', // bool
        'fecha_hora_fin', // fecha/hora de cuando se finaliza el despacho
        'created_at',
    ];
}
