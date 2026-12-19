<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RecepcionUnidad extends Model
{
    protected $table = 'recepcion_unidad';

    public $timestamps = false;

    protected $fillable = [
        'id_sucursal', // a que sucursal llego
        //
        'id_despacho', // para saber de que despacho de mineral viene esta recepcion/vehiculo
        //
        'id_empleado_autoriza', // ara saber quien realizo la programacion y si no es una programacion, para indicar quien esta autorizando este ingreso
        'id_empleado_recepcion', //  para saber quien confirmo o registro la llegada del vehiculo - el vigilante
        //
        'id_empresa_transporte',
        'id_conductor',
        'id_vehiculo',
        'id_tipo_vehiculo',
        'id_vehiculo_carreta', //  es la placa 2
        'id_ticket_recepcion_unidades', // el nro de ticket que tiene esta recepcion
        //
        'tipo_ingreso', // Recepción de Mineral / Despacho de Mineral / Otros Servicios (es cuando llegan clientes para servicios de pesaje de balanza o molino o carguio etc etc etc etc, es diferente en despacho que es cuando llegan carros para llevar mineral de la empresa para venderle a un cliente)
        'es_recepcion_ficticia', // bool - true si es un registro de una recepcion de mineral fantasma para simular lo que esta en el papel aunque no sea esa la realidad, es un ingreso falso
        //
        'es_programacion', // bool - si este ingreso ha sido programado
        'fecha_estimada_llegada', // cuando aprox podria llegar si esta programado
        // solo si es por un despacho 
        'fecha_llegada_cliente',
        'estado_despacho', // En Espera (por default), En Planta, Salió de Planta, Llegó al Cliente
        //
        'fecha_hora_ingreso',
        'estado_ingreso', // Con Carga / Vacío
        'evidencias', // json de evidencias de ingreso
        'observacion', // observacion de ingreso
        //
        'estado_pesaje', // Sin Pesar / En Proceso / Pesado
        'fecha_hora_inicio_pesaje', // cuando inician el pesaje
        'fecha_hora_final_pesaje', // cuando finaliza el pesaje
        //
        'estado_salida', // Con Carga / Vacío
        'fecha_hora_salida',
        'observacion_salida',
        //
        'estado', // En Planta / Fuera de Planta
        //
        'created_at',
        'log_cambios', // las ediciones realizadas
        'campos_bloqueados', // array de string con el nombre de las columnas que el area de vigilancia no puede editar
    ];
}
