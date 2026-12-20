<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InterfacesPesosbalanzas extends Model
{
    protected $table = 'interfaces_pesosbalanzas';

    protected $primaryKey = 'Id';

    public $timestamps = false;

    protected $fillable = [
        'cod_balanza',
        'peso',
        'descripcion',
    ];
}
