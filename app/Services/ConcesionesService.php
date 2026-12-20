<?php

namespace App\Services;

use App\Data\ConcesionesData;
use App\Shared\Responses\ApiResponse;
use Illuminate\Support\Facades\DB;

class ConcesionesService
{
    public static function get_concesiones(): array
    {
        $data = ConcesionesData::get_concesiones();

        return ApiResponse::success($data, 'Concesiones obtenidas correctamente');
    }

    /**
     * Obtener concesiones filtradas por proveedor.
     */
    public static function get_concesiones_by_proveedor(int $idProveedor): array
    {
        $data = ConcesionesData::get_concesiones_by_proveedor($idProveedor);

        return ApiResponse::success($data, 'Concesiones del proveedor obtenidas correctamente');
    }

    public static function crear_concesion(
        int $idDepartamento,
        int $idProvincia,
        int $idDistrito,
        string $nombre,
        ?string $codigoReinfo,
        ?int $idProveedor = null
    ): array {
        $id = DB::transaction(function () use ($idDepartamento, $idProvincia, $idDistrito, $nombre, $codigoReinfo, $idProveedor): int {
            $id = ConcesionesData::crear_concesion(
                $idDepartamento,
                $idProvincia,
                $idDistrito,
                $nombre,
                $codigoReinfo
            );

            if ($idProveedor !== null && $idProveedor > 0) {
                ConcesionesData::asociar_proveedor($id, $idProveedor);
            }

            return $id;
        });

        $nuevaConcesion = ConcesionesData::get_concesion_by_id($id);

        return ApiResponse::success($nuevaConcesion, 'Concesión creada correctamente');
    }

    public static function editar_concesion(
        int $id,
        int $idDepartamento,
        int $idProvincia,
        int $idDistrito,
        string $nombre,
        ?string $codigoReinfo
    ): array {
        ConcesionesData::editar_concesion(
            $id,
            $idDepartamento,
            $idProvincia,
            $idDistrito,
            $nombre,
            $codigoReinfo
        );

        $updated = ConcesionesData::get_concesion_by_id($id);

        return ApiResponse::success($updated, 'Concesión editada correctamente');
    }

    public static function cambiar_estado_concesion(int $id, string $estado): array
    {
        ConcesionesData::cambiar_estado_concesion($id, $estado);
        $updated = ConcesionesData::get_concesion_by_id($id);

        return ApiResponse::success($updated, 'Estado de la concesión cambiado correctamente');
    }
}
