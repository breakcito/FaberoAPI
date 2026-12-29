<?php

namespace App\Models;

use App\Shared\Enums\ValorizacionCompra\EstadoValorizacionCompra;
use App\Shared\Enums\ValorizacionCompra\TipoPagoValorizacionCompra;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class ValorizacionCompra extends Model
{
    protected $table = 'valorizacion_compra';

    public $timestamps = false;

    protected $fillable = [
        //
        'id_proveedor_minero', //  sugerir solo los proveedores que tengan lotes con guias pero que no esten valorizados
        'id_contacto_proveedor', // persona a la que se le puede llamar, etc
        'id_concesion', // se muestra en base al proveedor elegido y se saca de las asociaciones entre proveedor_concesion, de donde se extrajo el mineral, sirve para filtrar lotes donde sus guias coincidan con esta concesion
        // cuentas bancarias del proveedor
        'id_cuenta_bancaria',
        'id_cuenta_detraccion',
        //
        'id_empleado_registro',
        'id_empleado_aprobacion', // el que aprueba la propuesta para que se vuelva valorizacion
        'id_empleado_anulacion',
        'id_empleado_solicita_oc', // quien marca el check de "Solicitar OC"
        //
        'correlativo', // FB<año>-<numero correlativo> : FB2026-181
        'numero_correlativo', // 181
        // se da cuanto el comprobante de esta valorizacion /app/Models/ComprobanteCompra.php tiene una nota de credito por dirimencia
        'correlativo_dirimencia', // DRD-<año>-<numero correlativo>
        'numero_correlativo_dirimencia',
        'con_dirimencia', // bool 
        // antes de ser una valorizacion, primero es una propuesta de muchas las cuales comparten los mismos 
        // datos a excepcion de los montos en el detalle de valorizacion, por ende este identificador grupal ayuda a que se agrupen propuestas en un solo grupo y de todas ellas aprobar una sola 
        'uuid_grupo',
        // como se hacen varias propuestas, cada una es una version, v1, v2, etc etc
        'numero_version',
        //
        'tipo_pago', // Transferencia, Anticipo, Mixto (anticipo y transferencia)
        'porcentaje_igv',
        'porcentaje_detraccion',
        'fecha_hora_valorizacion', // fecha hora en que se hace la propuesta
        'evidencias',
        //
        'fecha_hora_solicitud_oc', // cuando marcan "Solcitar OC"
        'fecha_hora_aprobacion', // cuando se aprobó la propuesta para que sea valorizacion
        //
        'evidencias_anulacion',
        'motivo_anulacion',
        'fecha_hora_anulacion',
        //
        'log_cambios',
        'created_at',
        'estado', // enum: Propuesta | Aprobado | Anulado | Desestimada (se pone asi cuando del grupo de propuesta se aprueba una, las demas quedan desestimadas)
    ];

    protected $casts = [
        'id_proveedor_minero' => 'integer',
        'id_contacto_proveedor' => 'integer',
        'id_concesion' => 'integer',
        'id_cuenta_bancaria' => 'integer',
        'id_cuenta_detraccion' => 'integer',
        'id_empleado_registro' => 'integer',
        'id_empleado_aprobacion' => 'integer',
        'id_empleado_anulacion' => 'integer',
        'id_empleado_solicita_oc' => 'integer',
        'numero_version' => 'integer',
        'numero_correlativo_dirimencia' => 'integer',
        'con_dirimencia' => 'boolean',
        'porcentaje_igv' => 'float',
        'porcentaje_detraccion' => 'float',
        'evidencias' => 'array',
        'evidencias_anulacion' => 'array',
        'log_cambios' => 'array',
        'fecha_hora_valorizacion' => 'datetime',
        'fecha_hora_solicitud_oc' => 'datetime',
        'fecha_hora_aprobacion' => 'datetime',
        'fecha_hora_anulacion' => 'datetime',
        'created_at' => 'datetime',
        'tipo_pago' => TipoPagoValorizacionCompra::class,
        'estado' => EstadoValorizacionCompra::class,
    ];

    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(Proveedor::class, 'id_proveedor_minero');
    }

    public function contactoProveedor(): BelongsTo
    {
        return $this->belongsTo(ContactoProveedor::class, 'id_contacto_proveedor');
    }

    public function concesion(): BelongsTo
    {
        return $this->belongsTo(Concesion::class, 'id_concesion');
    }

    public function cuentaBancaria(): BelongsTo
    {
        return $this->belongsTo(CuentaBancariaProveedor::class, 'id_cuenta_bancaria');
    }

    public function cuentaDetraccion(): BelongsTo
    {
        return $this->belongsTo(CuentaBancariaProveedor::class, 'id_cuenta_detraccion');
    }

    public function empleadoRegistro(): BelongsTo
    {
        return $this->belongsTo(Empleado::class, 'id_empleado_registro');
    }

    public function empleadoAprobacion(): BelongsTo
    {
        return $this->belongsTo(Empleado::class, 'id_empleado_aprobacion');
    }

    public function empleadoAnulacion(): BelongsTo
    {
        return $this->belongsTo(Empleado::class, 'id_empleado_anulacion');
    }

    public function empleadoSolicitaOc(): BelongsTo
    {
        return $this->belongsTo(Empleado::class, 'id_empleado_solicita_oc');
    }

    public function detalles(): HasMany
    {
        return $this->hasMany(ValorizacionCompraDetalle::class, 'id_valorizacion_compra');
    }

    public function comprobanteCompra(): HasOne
    {
        return $this->hasOne(ComprobanteCompra::class, 'id_valorizacion_compra');
    }

    public function transaccionesAnticipo(): HasMany
    {
        return $this->hasMany(TransaccionAnticipoProveedor::class, 'id_valorizacion_compra');
    }
}
