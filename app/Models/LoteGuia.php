<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LoteGuia extends Model
{
    protected $table = 'lote_guia';

    public $timestamps = false;

    protected $fillable = [
        'id_guia', // la guia donde vino el lote o parte de un lote de mineral
        'id_lote_mineral', // el lote de mineral
        'id_particion_lote_mineral', // la parte de un lote de mineral
        // los pesos supuestos/referenciales dados en la guia por cada lote/parte de lote
        'peso_inicial',
        'peso_final',
        'peso_neto',
        //
        'log_cambios',
        'created_at',
    ];
}
