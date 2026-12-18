<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Guia extends Model
{
    protected $table = 'guia';

    public $timestamps = false;

    protected $fillable = [
        'id_empleado_registro',
        'id_recepcion_unidad', // de que vehiculo son estas guias
        'tipo_proceso', // "Recepción de Mineral", "Despacho de Mineral", "Otro"
        //
        'id_punto_guia', // si el tipo de proceso es una Despacho (se buscan los puntos de llegada de guia del cliente), el punto de guia es el destino, sino (se buscan los puntos de partida del proveedor) es el origen. FaberoAPI/app/Models/PuntoGuia.php
        //
        // si el tipo de proceso es Recepción de mineral, sino es null
        'id_proveedor_emisor', // el proveedor del mineral
        'id_concesion', // la concesion del proveedor
        //
        // cuando registra/confirma una recepcion de unidad, el momento es Entrada. Cuando se marca la salida, el momento es Salid
        'momento', // Entrada | Salida (las guias de salida pueden ser registradas desde el modulo de recepcion de unidades al registrar la salida de los vehiculos)
        // si es una guia de entrada y es una recepcion de mineral el emisor es el proveedor, si es despacho de mineral el emisor por default es la empresa pero puede ser el cliente tambien
        'emisor', // Empresa | Proveedor | Cliente -- quien emite esas guias, al registrar/confirmar una recepcion de unidad cuando es recepcion de mineral las guias son del proveedor pero si es por despacho de mineral es de la empresa. Tambien es posible registrar guias de salida al registrar la salida del vehiculo
        // segun el emisor, se elige alguno de ellos
        'id_empresa_emisora',
        'id_cliente_emisor', // planta destino
        //
        'peso_guia_remision', // lo que dice la guia que trae el carro
        'peso_vehicular_total', // la suma del peso neto de balanza de los items elegidos
        'con_no_conformidad', // bool - si el peso de la guia de remision con el vehicular total son diferentes
        //
        'motivo_traslado', // Venta | Otros servicios
        'fecha_inicio_traslado', // date
        'fecha_emision', // datetime
        'fecha_en_planta', // datetime
        //
        'guia_remitente',
        'guia_transportista',
        'sin_guia_transportista', // bool
        //
        'documentos', // json
        /**
         * {
            "guia_remitente": {
                    "url": "",
                    "path_relativo": "",
                    "nombre_original": "",
                    "extension": ""
                },
            "guia_transportista": {
                    "url": "",
                    "path_relativo": "",
                    "nombre_original": "",
                    "extension": ""
          
                    }
            }
         */
        'created_at',
        'estado', // estadobase
    ];
}
