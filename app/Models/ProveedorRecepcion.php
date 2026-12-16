<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Proveedor asociado a una recepción de unidad.
 *
 * Una unidad puede traer la carga de VARIOS proveedores:
 */
class ProveedorRecepcion extends Model
{
    protected $table = 'proveedor_recepcion';

    public $timestamps = false;

    protected $fillable = [
        'id_recepcion_unidad',
        'id_proveedor_minero',
    ];
}
