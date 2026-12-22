<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TicketBalanza extends Model
{
    protected $table = 'ticket_balanza';

    public $timestamps = false;

    protected $fillable = [
        'numero_correlativo',
        'correlativo',
        'id_lote_mineral',
        'id_particion_lote_mineral',
        'id_distribucion_detalle',
        'esta_anulado',
        'created_at',
    ];
}
