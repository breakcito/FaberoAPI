<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AnticipoCliente extends Model
{
    protected $table = 'anticipo_cliente';

    public $timestamps = false;

    protected $fillable = [
        'id_cliente',
        'id_empleado_registro',
        'codigo_comprobante',
        'saldo_inicial',
        'saldo_actual',
        'evidencias',
        'log_cambios',
        'created_at',
        'estado',
    ];

    protected $casts = [
        'id_cliente' => 'integer',
        'id_empleado_registro' => 'integer',
        'saldo_inicial' => 'float',
        'saldo_actual' => 'float',
        'evidencias' => 'array',
        'log_cambios' => 'array',
        'created_at' => 'datetime',
    ];

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class, 'id_cliente');
    }
}
