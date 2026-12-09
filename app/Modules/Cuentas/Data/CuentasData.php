<?php

namespace App\Modules\Cuentas\Data;

use App\Models\Rol;
use Illuminate\Support\Facades\DB;

class CuentasData
{
    /**
     * Listar todas las cuentas de usuario con información de empleado, cliente y rol.
     *
     * El empleado y el cliente son opcionales: un usuario `Interno` se
     * vincula a `empleado` y uno `Cliente` a `planta_destino`.
     */
    public static function get_cuentas(): array
    {
        $sql = '
            SELECT 
                u.id as id_usuario,
                u.username,
                u.estado,
                u.tipo,
                u.codigo,
                u.id_rol,
                u.id_empleado,
                u.id_cliente,
                u.permisos,
                u.password_plano,
                r.nombre as nombre_rol,
                e.nombre as nombre_empleado,
                e.apellido as apellido_empleado,
                e.id_empresa as id_empresa_pertenece,
                e.path_foto,
                emp.razon_social as empresa_pertenece,
                pd.razon_social as nombre_cliente,
                pd.ruc as ruc_cliente
            FROM usuario u
            LEFT JOIN empleado e ON e.id = u.id_empleado
            LEFT JOIN empresa emp ON emp.id = e.id_empresa
            LEFT JOIN planta_destino pd ON pd.id = u.id_cliente
            INNER JOIN rol r ON r.id = u.id_rol
            ORDER BY u.tipo ASC, e.apellido ASC, pd.razon_social ASC
        ';

        return DB::select($sql);
    }

    /**
     * Sucursales asociadas a cada usuario, agrupadas por id_usuario.
     *
     * @return array<int, object>
     */
    public static function get_sucursales_por_usuario(): array
    {
        return DB::table('sucursal_usuario')
            ->select('id_usuario', 'id_sucursal')
            ->get()
            ->groupBy('id_usuario')
            ->all();
    }

    /**
     * Reemplaza las sucursales asociadas a un usuario.
     *
     * @param  array<int, int>  $sucursales
     */
    public static function reemplazar_sucursales(int $id_usuario, array $sucursales): void
    {
        DB::table('sucursal_usuario')->where('id_usuario', $id_usuario)->delete();

        if (empty($sucursales)) {
            return;
        }

        $filas = [];
        foreach ($sucursales as $id_sucursal) {
            $filas[] = [
                'id_usuario' => $id_usuario,
                'id_sucursal' => $id_sucursal,
            ];
        }

        DB::table('sucursal_usuario')->insert($filas);
    }

    /**
     * Listar empleados que aún no tienen una cuenta de usuario creada
     */
    public static function get_empleados_sin_cuenta(): array
    {
        $sql = "
            SELECT 
                e.id as id_empleado,
                CONCAT(e.nombre, ' ', e.apellido) as nombre_completo,
                e.dni,
                e.path_foto,
                e.id_empresa as id_empresa_pertenece
            FROM empleado e
            LEFT JOIN usuario u ON u.id_empleado = e.id
            WHERE u.id IS NULL AND e.estado = 'Activo'
            ORDER BY e.apellido ASC
        ";

        return DB::select($sql);
    }

    /**
     * Obtener los roles activos del sistema
     */
    public static function get_roles_disponibles(): array
    {
        return Rol::where('estado', 'Activo')
            ->select('id', 'nombre')
            ->orderBy('nombre', 'ASC')
            ->get()
            ->toArray();
    }

    /**
     * Obtener un usuario por ID
     */
    public static function get_usuario_by_id(int $id_usuario)
    {
        $sql = '
            SELECT 
                u.id as id_usuario,
                u.username,
                u.estado,
                u.tipo,
                u.codigo,
                u.id_rol,
                u.id_empleado,
                u.id_cliente,
                u.permisos,
                u.password_plano,
                r.nombre as nombre_rol,
                e.nombre as nombre_empleado,
                e.apellido as apellido_empleado,
                e.id_empresa as id_empresa_pertenece,
                e.path_foto,
                emp.razon_social as empresa_pertenece,
                pd.razon_social as nombre_cliente,
                pd.ruc as ruc_cliente
            FROM usuario u
            LEFT JOIN empleado e ON e.id = u.id_empleado
            LEFT JOIN empresa emp ON emp.id = e.id_empresa
            LEFT JOIN planta_destino pd ON pd.id = u.id_cliente
            INNER JOIN rol r ON r.id = u.id_rol
            WHERE u.id = :id_usuario
        ';

        return DB::selectOne($sql, ['id_usuario' => $id_usuario]);
    }

    /**
     * Insertar un nuevo usuario
     */
    public static function insert_usuario(array $data): int
    {
        return DB::table('usuario')->insertGetId($data);
    }

    /**
     * Actualizar datos del usuario
     */
    public static function update_usuario(int $id_usuario, array $data): bool
    {
        return (bool) DB::table('usuario')
            ->where('id', $id_usuario)
            ->update($data);
    }

    /**
     * El username ya está en uso por otra cuenta.
     */
    public static function existe_username(string $username, ?int $except_id = null): bool
    {
        $query = DB::table('usuario')->where('username', $username);

        if ($except_id !== null) {
            $query->where('id', '!=', $except_id);
        }

        return $query->exists();
    }

    /**
     * RUC del cliente (planta destino) al que pertenece un usuario tipo Cliente.
     */
    public static function get_ruc_cliente(int $id_cliente): ?string
    {
        $ruc = DB::table('planta_destino')->where('id', $id_cliente)->value('ruc');

        return $ruc !== null ? (string) $ruc : null;
    }

    /**
     * Cantidad de usuarios que comparten un mismo rol.
     */
    public static function contar_usuarios_con_rol(int $id_rol): int
    {
        return (int) DB::table('usuario')->where('id_rol', $id_rol)->count();
    }

    /**
     * Nombre completo del empleado para nombrar su rol interno.
     */
    public static function get_nombre_empleado(int $id_empleado): ?string
    {
        $emp = DB::table('empleado')
            ->where('id', $id_empleado)
            ->first(['nombre', 'apellido']);

        if (! $emp) {
            return null;
        }

        $nombre = trim(((string) ($emp->nombre ?? '')).' '.((string) ($emp->apellido ?? '')));

        return $nombre !== '' ? $nombre : null;
    }

    /**
     * Razón social del cliente (planta destino) para nombrar su rol interno.
     */
    public static function get_nombre_cliente(int $id_cliente): ?string
    {
        $razon = DB::table('planta_destino')
            ->where('id', $id_cliente)
            ->value('razon_social');

        $nombre = trim((string) ($razon ?? ''));

        return $nombre !== '' ? $nombre : null;
    }
}
