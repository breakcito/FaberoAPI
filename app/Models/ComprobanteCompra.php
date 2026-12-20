<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ComprobanteCompra extends Model
{
    protected $table = 'comprobante_compra';

    public $timestamps = false;

    protected $fillable = [
        'id_valorizacion_compra',
        'id_tipo_cambio',
        'id_empleado_registro',
        //
        'serie',
        'numero',
        //
        'fecha_emision',
        'porcentaje_igv',
        'tipo_cambio_venta',
        'metodo_pago', // Transferencia (default) / Depósito / Efectivo
        'porcentaje_detraccion',
        //
        'es_al_contado', // bool
        'es_al_credito', // bool
        //
        'evidencias',
        // si es al credito
        'plazo_credito',
        'plazo_credito_periodo',
        'total_cuotas',
        //
        'subtotal_sin_descuento',
        'descuento',
        'monto_pagado_anticipos',
        'valor_venta',
        'monto_igv',
        'total',
        'monto_detraccion',
        'monto_detraccion_soles',
        'monto_detraccion_soles_final',
        'monto_neto',
        'monto_neto_final',
        'avance_pago_neto',
        'avance_pago_detraccion',
        // json de aprobaciones - solo proceder con los pagos 
        'aprobaciones',
        /**
         {
        "tipo": "Comercial/Contabilidad/Gerencia",
        "id_empleado": "",
        "created_at": "",
        "esta_aprobado": false
        },
         */
        //
        'cambios_log',
        'created_at',
        'estado', // En Espera / En Proceso / Pagado / Anulado
    ];
}
