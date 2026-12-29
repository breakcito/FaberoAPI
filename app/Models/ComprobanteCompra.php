<?php

namespace App\Models;

use App\Shared\Enums\ContabilidadCompra\EstadoComprobanteCompra;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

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

    protected $casts = [
        'fecha_emision' => 'date:Y-m-d',
        'created_at' => 'datetime',
        'evidencias' => 'array',
        'aprobaciones' => 'array',
        'cambios_log' => 'array',
        'es_al_contado' => 'boolean',
        'es_al_credito' => 'boolean',
        'plazo_credito' => 'integer',
        'total_cuotas' => 'integer',
        'tipo_cambio_venta' => 'float',
        'porcentaje_igv' => 'float',
        'porcentaje_detraccion' => 'float',
        'subtotal_sin_descuento' => 'float',
        'descuento' => 'float',
        'monto_pagado_anticipos' => 'float',
        'valor_venta' => 'float',
        'monto_igv' => 'float',
        'total' => 'float',
        'monto_detraccion' => 'float',
        'monto_detraccion_soles' => 'float',
        'monto_neto' => 'float',
        'monto_detraccion_soles_final' => 'float',
        'monto_neto_final' => 'float',
        'avance_pago_neto' => 'float',
        'avance_pago_detraccion' => 'float',
        'estado' => EstadoComprobanteCompra::class,
    ];

    public function valorizacion(): BelongsTo
    {
        return $this->belongsTo(ValorizacionCompra::class, 'id_valorizacion_compra');
    }

    public function tipoCambio(): BelongsTo
    {
        return $this->belongsTo(TipoCambio::class, 'id_tipo_cambio');
    }

    public function empleadoRegistro(): BelongsTo
    {
        return $this->belongsTo(Empleado::class, 'id_empleado_registro');
    }

    public function pagos(): HasMany
    {
        return $this->hasMany(PagoComprobanteCompra::class, 'id_comprobante_compra');
    }

    /**
     * Notas de crédito / débito emitidas contra este comprobante.
     */
    public function notas(): HasMany
    {
        return $this->hasMany(ComprobanteNota::class, 'id_comprobante_compra');
    }
}
