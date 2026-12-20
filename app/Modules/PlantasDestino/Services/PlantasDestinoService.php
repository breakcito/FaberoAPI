<?php

namespace App\Modules\PlantasDestino\Services;

use App\Modules\PlantasDestino\Data\PlantasDestinoData;
use App\Shared\Responses\ApiResponse;

class PlantasDestinoService
{
    public static function get_plantas(?bool $para_venta_mineral = null): array
    {
        $data = PlantasDestinoData::get_plantas(para_venta_mineral: $para_venta_mineral);

        return ApiResponse::success($data, 'Clientes obtenidos correctamente');
    }

    /**
     * Listar clientes activos en formato simplificado (id, ruc, razon_social, para_venta_mineral) para dropdowns.
     */
    public static function get_plantas_despachable(): array
    {
        $rows = PlantasDestinoData::get_plantas_despachable();

        return ApiResponse::success($rows, 'Clientes activos obtenidos correctamente');
    }

    public static function get_planta(int $id): array
    {
        $data = PlantasDestinoData::get_planta_by_id($id);
        if (empty((array) $data)) {
            return ApiResponse::error('Planta de destino no encontrada');
        }

        return ApiResponse::success($data, 'Planta de destino obtenida correctamente');
    }

    public static function crear_planta(
        string $ruc,
        string $razon_social,
        ?string $direccion,
        ?string $telefono,
        ?string $correo,
        bool $para_venta_mineral = false
    ): array {
        if (PlantasDestinoData::existe_ruc($ruc)) {
            return ApiResponse::error('El RUC ingresado ya está registrado para otro cliente');
        }

        $id = PlantasDestinoData::crear_planta($ruc, $razon_social, $direccion, $telefono, $correo, $para_venta_mineral);
        $nuevaPlanta = PlantasDestinoData::get_planta_by_id($id);

        return ApiResponse::success($nuevaPlanta, 'Cliente registrado correctamente');
    }

    public static function editar_planta(
        int $id,
        string $ruc,
        string $razon_social,
        ?string $direccion,
        ?string $telefono,
        ?string $correo,
        ?bool $para_venta_mineral = null
    ): array {
        if (PlantasDestinoData::existe_ruc($ruc, $id)) {
            return ApiResponse::error('El RUC ingresado ya está registrado para otro cliente');
        }

        PlantasDestinoData::editar_planta($id, $ruc, $razon_social, $direccion, $telefono, $correo, $para_venta_mineral);
        $updated = PlantasDestinoData::get_planta_by_id($id);

        return ApiResponse::success($updated, 'Cliente editado correctamente');
    }

    public static function cambiar_estado_planta(int $id, string $estado): array
    {
        PlantasDestinoData::cambiar_estado_planta($id, $estado);
        $updated = PlantasDestinoData::get_planta_by_id($id);

        return ApiResponse::success($updated, 'Estado de la planta de destino cambiado correctamente');
    }

    public static function get_puntos_llegada(int $id_cliente): array
    {
        $data = PlantasDestinoData::get_puntos_llegada($id_cliente);

        return ApiResponse::success($data, 'Puntos de llegada obtenidos correctamente');
    }

    public static function crear_punto_llegada(
        int $id_cliente,
        int $id_departamento,
        int $id_provincia,
        int $id_distrito,
        string $direccion
    ): array {
        $cliente = PlantasDestinoData::get_planta_by_id($id_cliente);
        if (empty((array) $cliente)) {
            return ApiResponse::error('No se encontró el cliente.', 404);
        }

        $id = PlantasDestinoData::crear_punto_llegada(
            $id_cliente,
            $id_departamento,
            $id_provincia,
            $id_distrito,
            $direccion
        );

        $punto = PlantasDestinoData::get_punto_llegada_por_id($id);

        return ApiResponse::success($punto, 'Punto de llegada registrado correctamente');
    }

    public static function editar_punto_llegada(
        int $id,
        int $id_departamento,
        int $id_provincia,
        int $id_distrito,
        string $direccion
    ): array {
        if (! PlantasDestinoData::get_punto_llegada_por_id($id)) {
            return ApiResponse::error('No se encontró el punto de llegada.', 404);
        }

        PlantasDestinoData::editar_punto_llegada(
            $id,
            $id_departamento,
            $id_provincia,
            $id_distrito,
            $direccion
        );

        $punto = PlantasDestinoData::get_punto_llegada_por_id($id);

        return ApiResponse::success($punto, 'Punto de llegada actualizado correctamente');
    }

    public static function cambiar_estado_punto_llegada(int $id, string $estado): array
    {
        if (! PlantasDestinoData::get_punto_llegada_por_id($id)) {
            return ApiResponse::error('No se encontró el punto de llegada.', 404);
        }

        PlantasDestinoData::cambiar_estado_punto_llegada($id, $estado);
        $punto = PlantasDestinoData::get_punto_llegada_por_id($id);

        return ApiResponse::success($punto, 'Estado del punto de llegada actualizado correctamente');
    }
}
