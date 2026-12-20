<?php

namespace App\Modules\ProgramacionDespachos\Services;

use App\Modules\ProgramacionDespachos\Data\ActaSalidaVehiculoData;
use App\Shared\Responses\ApiResponse;

class ActaSalidaVehiculoService
{
    /**
     * Resuelve los datos del acta de salida de una unidad de despacho (recepcion_unidad).
     *
     * @return array<string, mixed>
     */
    public static function get_por_distribucion(int $idRecepcionUnidad): array
    {
        $data = ActaSalidaVehiculoData::get_por_distribucion($idRecepcionUnidad);

        if ($data === null) {
            return ApiResponse::error('No se encontró la unidad de despacho indicada.');
        }

        return ApiResponse::success($data, 'Acta de salida obtenida correctamente.');
    }
}
