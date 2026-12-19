<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ParticionLoteMineral extends Model
{
    protected $table = 'particion_lote_mineral';

    public $timestamps = false;

    protected $fillable = [
        'id_lote_mineral', // el lote del que esta porcion forma parte
        'id_ticket_balanza', // el ticket de pesaje de balanza al pesarse esta parte
        'id_recepcion_unidad', // en que carro vino esta parte
        'id_empleado_valida', // quien valido su informacion
        //
        'correlativo', // toma el correlativo del lote, por ejemplo 26-LT-003A
        'particion', // A
        'con_codigo_temporal', // saber si el codigo es temporal mientras el area de muestreo no confirme
        'muestreo_confirmado', // saber si el area de muestro ya confirmo el codigo
        //
        'peso_inicial',
        'fecha_hora_peso_inicial',
        'peso_final',
        'fecha_hora_peso_final',
        'peso_neto',
        //
        'evidencias',
        // sirve para cuando se intenta ajustar los pesos de las particiones desde el 
        // modulo de validacion y se quiere bloquear los pesos para evitar ajustes 
        // automaticos, sirve cuando es una particion ficticia/falsa pues cuando 
        // es real no necesita acomodarse
        'es_bloqueado',
        //
        'esta_validado', // saber si se valido la informacion de esta particion
        'fecha_hora_validacion',
        //
        'estado', // estadobase
    ];
}
