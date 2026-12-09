<?php

namespace App\Modules\Roles\Data;

use App\Models\Rol;

class RolesData
{
    /**
     * Listar roles activos
     */
    public static function get_roles()
    {
        return Rol::where('estado', 'Activo')
            ->orderBy('id', 'desc')
            ->get();
    }

    /**
     * Obtener un rol por su ID
     */
    public static function get_rol_by_id(int $id)
    {
        return Rol::find($id);
    }

    /**
     * Guardar un nuevo rol en la base de datos
     *
     * @param  array{nombre: string, descripcion: ?string, estado: string}  $data
     */
    public static function crear_rol(array $data): int
    {
        $rol = Rol::create($data);

        return $rol->id;
    }

    /**
     * Actualizar nombre y descripción de un rol
     *
     * @param  array{nombre: string, descripcion: ?string}  $data
     */
    public static function actualizar_rol(int $id, array $data): bool
    {
        return (bool) Rol::where('id', $id)->update($data);
    }
}
