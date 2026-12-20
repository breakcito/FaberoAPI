<?php

namespace App\Models;

use App\Shared\Enums\_Generic\ElementoQuimicoValorizacion;
use Illuminate\Database\Eloquent\Model;

class CondicionComercialCliente extends Model
{
    protected $table = 'condicion_comercial_cliente';

    public $timestamps = false;

    protected $fillable = [
        'id_cliente',
        'elemento_quimico',
        'ley_inicio',
        'ley_fin',
        'maquila',
        'recuperacion',
        'consumo',
        'riesgo_comercial',
        'estado',
        'created_at',
        'observacion',
    ];

    protected function casts(): array
    {
        return [
            'elemento_quimico' => ElementoQuimicoValorizacion::class,
        ];
    }
}
