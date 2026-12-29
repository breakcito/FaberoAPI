<?php

namespace App\Models;


use Illuminate\Database\Eloquent\Model;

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

}
