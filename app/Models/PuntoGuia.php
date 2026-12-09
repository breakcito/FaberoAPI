<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PuntoGuia extends Model
{
    protected $table = 'punto_guia';

    public $timestamps = false;

    protected $fillable = [
        // ubigeo
        'id_departamento',
        'id_provincia',
        'id_distrito',
        // puede ser el punto de algun proveedor o de un cliente, pero solo de uno
        'id_proveedor',
        'id_cliente',
        //
        'tipo', // enum: Llegada | Partida
        'direccion',
        'estado', // EstadoBase /app/Shared/Enums/_Generic/EstadoBase.php
    ];
}
