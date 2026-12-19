<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ValorizacionCompramineralDetalle extends Model
{
    protected $table = 'valorizacion_compramineral_detalle';

    public $timestamps = false;

    protected $fillable = [
        'id_valorizacion_compra',
        'id_lote_mineral',
        'id_condicion_comercial',
        'elemento_quimico',
        'inter',
        'des_inter',
        'recuperacion',
        'maquila',
        'consumo',
        'factor',
        'precio_por_tonelada',
        'subtotal',
        'log_cambios',
        'id_valor_elemento_quimico',
        'id_grupo_analisis',
        'monto_penalidad',
        'monto_flete',
        'descuento',
        'subtotal_sin_descuento',
        'fecha_documento',
    ];
}
