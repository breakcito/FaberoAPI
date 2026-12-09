<?php

namespace App\Modules\Organigrama\Data;

use App\Models\Cargo;
use App\Shared\Enums\_Generic\EstadoBase;
use Illuminate\Support\Facades\DB;

class CargosData
{
    /**
     * Listar o obtener un cargo
     */
    public static function get_cargos(?int $id_area = null, ?int $id_cargo = null): array|object
    {
        $sql = '
        SELECT
            c.id AS id_cargo,
            c.nombre,
            c.estado,
            c.id_area,
            a.nombre AS area_nombre
        FROM
            cargo c
        INNER JOIN area a ON a.id = c.id_area
        WHERE
            1 = 1
        ';

        $params = [];

        if ($id_area !== null) {
            $sql .= ' AND c.id_area = :id_area';
            $params['id_area'] = $id_area;
        }

        if ($id_cargo !== null) {
            $sql .= ' AND c.id = :id_cargo';
            $params['id_cargo'] = $id_cargo;

            return DB::selectOne($sql, $params) ?? (object) [];
        }

        $sql .= ' ORDER BY c.estado ASC, c.nombre ASC';

        return DB::select($sql, $params);
    }

    /**
     * Obtener cargo por ID
     */
    public static function get_cargo_by_id(int $id_cargo): array|object
    {
        return self::get_cargos(id_cargo: $id_cargo);
    }

    /**
     * Crear cargo
     */
    public static function crear_cargo(string $nombre, int $id_area): int
    {
        return Cargo::insertGetId([
            'nombre' => $nombre,
            'id_area' => $id_area,
            'estado' => EstadoBase::Activo->value,
        ]);
    }

    /**
     * Actualizar el cargo (nombre y área)
     */
    public static function actualizar_cargo(int $id_cargo, string $nombre, int $id_area): bool
    {
        return (bool) Cargo::where('id', $id_cargo)->update([
            'nombre' => $nombre,
            'id_area' => $id_area,
        ]);
    }

    /**
     * Reasignar el área de un cargo (drag & drop entre áreas)
     */
    public static function actualizar_area_cargo(int $id_cargo, int $id_area): bool
    {
        return (bool) Cargo::where('id', $id_cargo)->update([
            'id_area' => $id_area,
        ]);
    }

    /**
     * Verificar duplicado en la misma área (excluye el cargo en edición)
     */
    public static function verificar_nombre_duplicado(string $nombre, int $id_area, ?int $except_id = null): bool
    {
        $query = Cargo::where('nombre', $nombre)->where('id_area', $id_area);

        if ($except_id !== null) {
            $query->where('id', '!=', $except_id);
        }

        return $query->exists();
    }

    /**
     * El cargo existe
     */
    public static function existe_cargo(int $id_cargo): bool
    {
        return Cargo::where('id', $id_cargo)->exists();
    }

    /**
     * Alternar estado
     */
    public static function cambiar_estado(int $id_cargo): string
    {
        $cargo = Cargo::findOrFail($id_cargo);
        $nuevo_estado = $cargo->estado === EstadoBase::Activo->value
            ? EstadoBase::Inactivo->value
            : EstadoBase::Activo->value;

        $cargo->update(['estado' => $nuevo_estado]);

        return $nuevo_estado;
    }
}
