<?php

namespace App\Modules\ProgramacionDespachos\Controllers;

use App\Modules\ProgramacionDespachos\Services\ActaSalidaVehiculoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;

class ActaSalidaVehiculoController extends Controller
{
    /**
     * GET /api/programacion-despachos/distribuciones/{id}/acta-salida
     * ({id} corresponde a recepcion_unidad.id).
     */
    public function get_acta(int $id): JsonResponse
    {
        $resultado = ActaSalidaVehiculoService::get_por_distribucion($id);
        $status = ($resultado['success'] ?? false) === true ? 200 : 404;

        return response()->json($resultado, $status);
    }
}
