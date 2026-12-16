<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DistribucionDetalle extends Model
{
    protected $table = 'distribucion_detalle';

    public $timestamps = false;

    protected $fillable = [
        'id_recepcion_unidad',
        'id_despacho_detalle',
        'id_ticket_balanza',
        //
        'numero_particion', // la particion 1, 2, 3... null cuando es todo el lote o todo el blending
        'peso_tomado', // es el peso aproximado que ira en el carro - 1000kg
        // informacion registrada en balanza
        'peso_tara', // peso del vehiculo
        'fecha_hora_peso_tara',
        'peso_tara_confirmado', //  bool - saber si se confirmo el peso
        //
        'peso_bruto', // peso del vehiculo luego de cargarle mineral
        'fecha_hora_peso_bruto',
        'peso_bruto_confirmado', //  bool - saber si se confirmo el peso
        //
        'peso_neto', // peso bruto - tara
        'observaciones',
        // informacion que entrega el cliente cuando le llega el mineral
        'peso_neto_cliente', // el peso que dice que tiene 
        'codigo_cliente', // el codigo que le ponen
        'ley_oro_cliente', // la ley de oro que ellos analizan
        'ley_plata_cliente', // la ley de plata que ellos analizan
        'ley_humedad_cliente', // la ley de humedad que ellos analizan
    ];
}
