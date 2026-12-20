<?php

namespace App\Modules\CondicionesComercialesPlanta\Data;

use Illuminate\Support\Facades\DB;

class CondicionesComercialesPlantaData
{
    /**
     * Obtener las condiciones comerciales registradas para una planta destino.
     */
    public static function get_condiciones_por_planta(int $idPlanta, ?string $estado = null): array
    {
        $query = DB::table('condicion_comercial_cliente as ccc')
            ->where('ccc.id_cliente', $idPlanta);

        if ($estado !== null && $estado !== '' && $estado !== 'Todos') {
            $query->where('ccc.estado', $estado);
        }

        $results = $query->select([
            'ccc.id',
            'ccc.id_cliente as id_planta',
            'ccc.elemento_quimico',
            'ccc.ley_inicio',
            'ccc.ley_fin',
            'ccc.maquila',
            'ccc.recuperacion',
            'ccc.consumo',
            'ccc.riesgo_comercial',
            'ccc.observacion',
            'ccc.estado',
            'ccc.created_at',
        ])
            ->orderBy('ccc.id', 'DESC')
            ->get()
            ->toArray();

        foreach ($results as $row) {
            $row->id = (int) $row->id;
            $row->id_planta = (int) $row->id_planta;
            $row->ley_inicio = (float) $row->ley_inicio;
            $row->ley_fin = (float) $row->ley_fin;
            $row->maquila = (float) $row->maquila;
            $row->recuperacion = (float) $row->recuperacion;
            $row->consumo = (float) $row->consumo;
            $row->riesgo_comercial = (float) $row->riesgo_comercial;
        }

        return $results;
    }

    /**
     * Obtener una condición comercial específica por su ID.
     */
    public static function get_condicion_por_id(int $id): ?object
    {
        $row = DB::table('condicion_comercial_cliente')
            ->select([
                'id',
                'id_cliente as id_planta',
                'elemento_quimico',
                'ley_inicio',
                'ley_fin',
                'maquila',
                'recuperacion',
                'consumo',
                'riesgo_comercial',
                'observacion',
                'estado',
                'created_at',
            ])
            ->where('id', $id)
            ->first();

        if (! $row) {
            return null;
        }

        $row->id = (int) $row->id;
        $row->id_planta = (int) $row->id_planta;
        $row->ley_inicio = (float) $row->ley_inicio;
        $row->ley_fin = (float) $row->ley_fin;
        $row->maquila = (float) $row->maquila;
        $row->recuperacion = (float) $row->recuperacion;
        $row->consumo = (float) $row->consumo;
        $row->riesgo_comercial = (float) $row->riesgo_comercial;

        return $row;
    }
}
