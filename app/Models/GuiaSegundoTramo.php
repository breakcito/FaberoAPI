<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GuiaSegundoTramo extends Model
{
    protected $table = 'guia_segundo_tramo';

    public $timestamps = false;

    protected $fillable = [
        'id_ditribucion',
        'id_empleado_reistro',
        'motivo_traslado',
        'fecha_inicio_traslado',
        'fecha_emision',
        'fecha_en_planta',
        'guia_transportista',
        'guia_remitente',
        'sin_guia_transportista',
        'log_cambios',
        'documentos',
        'created_at',
        'estado',
        'id_empresa',
        'id_planta_destino',
    ];
}
