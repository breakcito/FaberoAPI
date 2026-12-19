<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DespachoDetalle extends Model
{
    protected $table = 'despacho_detalle';

    public $timestamps = false;

    protected $fillable = [
        'id_despacho',
        'id_blending',
        'id_lote_mineral',
        'peso_tomado',
        'peso_actual',
        'codigo_preliminar',
        'ley_oro_final',
        'ley_plata_final',
        'ley_oro_final_confirmada',
        'ley_plata_final_confirmada',
        'esta_valorizado_oro',
        'esta_valorizado_plata',
    ];
}
