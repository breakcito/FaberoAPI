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
        // FaberoAPI/app/Models/PuntoGuia.php
        'id_punto_origen', // si el tipo de ingreso de la recepcion de unidad es una Recepcion de mineral se buscan los puntos de partida del proveedor y el destino queda null pues es la direccion de la sucursal de donde ingreso el vehiculo
        'id_punto_destino', // si el tipo de ingreso de la recepcion de unidad es una Despacho se buscan los puntos de llegada de guia del cliente y el origen queda null pues es la direccion de la sucursal de donde esta saliendo el vehiculo
        //
        'momento', // Entrada | Salida > las guias de entrada son guias para carros que llegaron a la sucursal (desde la empresa de transporte hasta la sucursal) y las de salida son para carros que salieron de la sucursal (de la sucursal a un punto desconocido o en el caso de despacho de mineral van a uno de los puntos de llegada del cliente)
        // cuando registra/confirma una unidad y es una recepcion de mineral el emisor es el proveedor, si es despacho de mineral el emisor por default es la empresa y si es por otros servicios entonces el emisor es el Cliente
        'emisor', // Empresa | Proveedor | Cliente -- quien emite esas guias, Tambien es posible registrar guias de salida al registrar la salida del vehiculo. Es decir, el mismo id_recepcion_unidad podria tener mas de 2 guias registradas. 
        // segun el emisor, se elige alguno de ellos. Si es recepcion de mineral, las guias de ingreso son del proveedor, En el despacho de mineral son de la empresa. Los clientes seran emisores cuando el tipo de ingreso sea Otros Servicios
        'id_empresa_emisora',
        'id_cliente_emisor',
        // si el tipo de ingreso de la recepcion de unidad es Recepción de mineral, sino estos son null o false segun corresponde
        'id_proveedor_emisor', // el proveedor del mineral que emitio esta guia
        'id_concesion', // la concesion del proveedor de donde viene la carga, destacar las concesiones del proveedor /app/Models/ConcesionProveedor.php pero listar las demas /app/Models/Concesion.php
        'peso_guia_remision', // lo que dice la guia que trae el carro
        'peso_vehicular_total', // la suma del peso neto de balanza de los items elegidos
        'con_no_conformidad', // bool - si el peso de la guia de remision con el vehicular total son diferentes. Si es asi se puede subir el archivo de nota de no conformidad
        //
        'motivo_traslado', // Venta sujeta a confirmación” | Traslado entre establecimientos de la misma empresa
        'numero_contacto',
        'correo_enviado', // bool
        'fecha_hora_correo_enviado',
        'fecha_inicio_traslado', // date
        'fecha_emision', // date
        'fecha_en_planta', // date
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
            },
            "nota_no_conformidad": {
            "url": "",
            "path_relativo": "",
            "nombre_original": "",
            "extension": ""
            }
         */
        'created_at',
        'campos_bloqueados', // array de string con el nombre de las columnas que el area de vigilancia no puede editar
        'estado', // estadobase
    ];
}
