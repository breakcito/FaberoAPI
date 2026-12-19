<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CuentaBancariaCliente extends Model
{
    protected $table = 'cuenta_bancaria_cliente';

    public $timestamps = false;

    protected $fillable = [
        'id_cliente',
        'id_banco',
        'moneda',
        'numero_cuenta',
        'cci',
        'es_para_detraccion',
        'estado',
    ];
}
