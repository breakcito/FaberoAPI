<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GuiaPrimerTramo extends Model
{
    protected $table = 'guia_primer_tramo';

    public $timestamps = false;

    protected $fillable = [
        'id_recepcion_unidad', // de que vehiculo es esta guia
        //
        'id_sucursal', // en que sucursal de la empresa se dio
        'id_proveedor', // el proveedor que emitio estas guias
        //
        'id_concesion', // listar como destacadas aquellas concesiones relacionadas al proveedor en la tabla concesion_proveedor pero luego listar las demas restantes
        // datos que deben concidir siempre con los datos de la tabla de recepcion_unidad
        'id_conductor',
        'id_vehiculo',
        'id_empresa_transporte',
        'id_vehiculo_carreta',
        'id_empresa_transporte_carreta', // en la recepcion no se indica esto asi que es excliusivo de las guias
        //
        'id_empleado_registro',
        'motivo_traslado', // Venta | Otros Servicios
        //
        'documentos', // json : 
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
            },
            "nota_no_conformidad": {
            "url": "",
            "path_relativo": "",
            "nombre_original": "",
            "extension": ""
            }
            }
         */
        // fechas que pone el usuario
        'fecha_inicio_traslado',
        'fecha_emision',
        'fecha_en_planta',
        // guias
        'guia_remitente',
        'guia_transportista',
        'sin_guia_transportista',
        //
        'log_cambios', // en caso de edicion
        //
        'con_no_conformidad', // bool
        'peso_guia_remision', // lo que dice la guia que trae el carro
        'peso_vehicular_total', // la suma del peso neto de balanza de los items elegidos
        //
        'created_at',
        'estado', // estadobase
    ];
}
