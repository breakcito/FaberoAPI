<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Cliente extends Model
{
    protected $table = 'cliente';

    public $timestamps = false;

    protected $fillable = [
        'ruc',
        'razon_social',
        'direccion',
        'telefono',
        'correo',
        'para_venta_mineral', // bool - para saber si se le vende mineral
        'estado',
    ];
}
