<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LoteMineral extends Model
{
    protected $table = 'lote_mineral';

    public $timestamps = false;

    protected $fillable = [
        'id_recepcion_unidad',
        // si es para comercializacion, se elige porveedor minero, sino, se elige el cliente al que se le brindara algun servicio
        'id_cliente',
        'id_proveedor_minero',
        //
        'id_ticket_balanza',
        'id_punto_origen', // del cliente o del proveedor
        //
        'id_empresa', // la misma empresa siempre, la del id 1, es la empresa de fabero
        //
        'id_empleado_registro', //  el operador de balanza
        'id_empleado_fin_particion', // la persona que finalizo el proceso de pesado de partes de un lote en balanza
        'id_empleado_valida', //  la persona que valido la info del lote
        //
        'condicion_ingreso', // Comercialización / Otros servicios 
        'correlativo', // Si es para otros servicios se usa LT, sino se usa FB: 26-LT-0003 | 26-FB-0003
        'numero_correlativo', // 3
        'con_codigo_temporal', // es temporal mientras el area de muestreo no lo confirme/acomode
        //
        'numero_contacto',
        'observaciones',
        'evidencias',
        //
        'tiene_particion', // bool - para saber si este lote vino en partes (registros en la tabla de particion_lote_mineral)
        'particionado_desde_balanza', // bool - si se particiono en balanza, sino fue asi entonces son particiones falsas/simuladas por fines documentarios
        'particion_finalizada', // bool - si ya se termino de particionar
        'fecha_hora_fin_particion', // cuando se termino de particionar
        // info puesta/dada en el modulo para el area de muestreo
        'muestreo_confirmado', // saber si ya se muestreo para asi ya no mostrarlo en el modulo de muestreo
        'fecha_muestreo', // se coloca en el modulo de muestreo o en el de analisis, lo pone el usuario
        'tipo_producto',
        'tipo_mineral',
        // pesos en kilos
        'peso_inicial', // bruto
        'fecha_hora_peso_inicial',
        'peso_final', // tara
        'fecha_hora_peso_final',
        'peso_neto', // peso inicial - peso final
        'peso_actual', // inicialmente igual al peso neto pero va disminuyendo segun su uso al blendear o despachar 
        // leyes de cierre dadas en el modulo de analisis de mineral
        'fecha_hora_inicio_analisis',
        'ley_oro', // onzas por tonelada
        'ley_plata', // onzas por tonelada
        'ley_humedad', // en porcentaje 
        'ley_recuperacion', // en porcentaje
        'con_valor_comercial', // bool - ayuda a saber si aunque tenga leyes o no, a la hora de valorizar/comprar su valor a pagar sera 0
        //
        'esta_valorizado', // bool - saber si se valorizo este lote, no importa si fue para oro o plata, puesto que se valoriza con todo lo que tiene y no por separado
        //
        'created_at',
        'log_cambios',
        'estado', // EstadoBase
    ];
}
