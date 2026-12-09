<?php

namespace App\Modules\Organigrama;

use App\Modules\Organigrama\Data\AreasData;
use App\Modules\Organigrama\Data\CargosData;
use App\Shared\Responses\ApiResponse;

class OrganigramaService
{
    /**
     * ÁREAS
     */
    public static function get_areas(bool $con_cargos = false): array|object
    {
        $areas = AreasData::get_areas(con_cargos: $con_cargos);

        return ApiResponse::success($areas);
    }

    public static function crear_area(string $nombre): array|object
    {
        if (AreasData::verificar_nombre_duplicado($nombre)) {
            return ApiResponse::error('Ya existe un área con este nombre.');
        }

        $id = AreasData::crear_area($nombre);
        $nueva = AreasData::get_area_by_id($id, con_cargos: true);

        return ApiResponse::success($nueva, 'Área creada correctamente');
    }

    /**
     * Editar el nombre del área
     */
    public static function editar_area(int $id_area, string $nombre): array|object
    {
        if (! AreasData::existe_area($id_area)) {
            return ApiResponse::error('El área no existe.');
        }

        if (AreasData::verificar_nombre_duplicado($nombre, $id_area)) {
            return ApiResponse::error('Ya existe un área con este nombre.');
        }

        AreasData::actualizar_area($id_area, $nombre);
        $editada = AreasData::get_area_by_id($id_area, con_cargos: true);

        return ApiResponse::success($editada, 'Área actualizada correctamente');
    }

    /**
     * CARGOS
     */
    public static function get_cargos(int $id_area): array|object
    {
        $cargos = CargosData::get_cargos(id_area: $id_area);

        return ApiResponse::success($cargos);
    }

    public static function crear_cargo(string $nombre, int $id_area): array|object
    {
        if (CargosData::verificar_nombre_duplicado($nombre, $id_area)) {
            return ApiResponse::error('Ya existe este cargo en la misma área.');
        }

        $id = CargosData::crear_cargo($nombre, $id_area);
        $nuevo = CargosData::get_cargo_by_id($id);

        return ApiResponse::success($nuevo, 'Cargo creado correctamente');
    }

    /**
     * Editar el cargo (nombre y área)
     */
    public static function editar_cargo(int $id_cargo, string $nombre, int $id_area): array|object
    {
        if (! CargosData::existe_cargo($id_cargo)) {
            return ApiResponse::error('El cargo no existe.');
        }

        if (! AreasData::existe_area($id_area)) {
            return ApiResponse::error('El área no existe.');
        }

        if (CargosData::verificar_nombre_duplicado($nombre, $id_area, $id_cargo)) {
            return ApiResponse::error('Ya existe este cargo en la misma área.');
        }

        CargosData::actualizar_cargo($id_cargo, $nombre, $id_area);
        $editado = CargosData::get_cargo_by_id($id_cargo);

        return ApiResponse::success($editado, 'Cargo actualizado correctamente');
    }

    /**
     * Reasignar un cargo a otra área (drag & drop)
     */
    public static function actualizar_area_cargo(int $id_cargo, int $id_area): array|object
    {
        $cargo = CargosData::get_cargo_by_id($id_cargo);
        if (! is_object($cargo) || ! isset($cargo->id_cargo)) {
            return ApiResponse::error('El cargo no existe.');
        }

        if (! AreasData::existe_area($id_area)) {
            return ApiResponse::error('El área destino no existe.');
        }

        if (CargosData::verificar_nombre_duplicado((string) $cargo->nombre, $id_area, $id_cargo)) {
            return ApiResponse::error('Ya existe un cargo con este nombre en el área destino.');
        }

        CargosData::actualizar_area_cargo($id_cargo, $id_area);
        $actualizado = CargosData::get_cargo_by_id($id_cargo);

        return ApiResponse::success($actualizado, 'Cargo movido correctamente');
    }

    public static function cambiar_estado_cargo(int $id_cargo): array|object
    {
        $nuevo_estado = CargosData::cambiar_estado($id_cargo);

        return ApiResponse::success(null, "Cargo marcado como $nuevo_estado");
    }
}
