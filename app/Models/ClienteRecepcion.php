<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Cliente asociado a una recepción de unidad.
 * Una unidad puede traer la carga de VARIOS clientes
 */
class ClienteRecepcion extends Model
{
    protected $table = 'cliente_recepcion';

    public $timestamps = false;

    protected $fillable = [
        'id_recepcion_unidad',
        'id_cliente',
    ];
}
