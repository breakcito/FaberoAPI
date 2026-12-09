<?php

namespace App\Modules\Cuentas;

use App\Data\AccesoUsuarioData;
use App\Modules\Cuentas\Data\CuentasData;
use App\Modules\Roles\Data\PermisosData;
use App\Modules\Roles\Data\RolesData;
use App\Shared\Enums\_Generic\CodigoPermiso;
use App\Shared\Enums\_Generic\NivelAcceso;
use App\Shared\Helpers\ArchivoHelper;
use App\Shared\Responses\ApiResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class CuentasService
{
    /** Clave que se asigna al resetear la contraseña de una cuenta. */
    public const CLAVE_RESET = '123456';

    public static function get_cuentas(): array|object
    {
        $cuentas = CuentasData::get_cuentas();

        $asociaciones = CuentasData::get_sucursales_por_usuario();

        foreach ($cuentas as $cuenta) {
            $id_usuario = $cuenta->id_usuario;
            // Las cuentas creadas antes del campo `tipo` son internas.
            $cuenta->tipo = $cuenta->tipo ?? 'Interno';
            $cuenta->sucursales = isset($asociaciones[$id_usuario])
                ? $asociaciones[$id_usuario]->pluck('id_sucursal')->toArray()
                : [];
            $cuenta->permisos = CodigoPermiso::decodificar($cuenta->permisos);
        }

        return ApiResponse::success($cuentas);
    }

    /**
     * Catálogo de permisos específicos por usuario
     */
    public static function get_catalogo_permisos(): array|object
    {
        return ApiResponse::success(CodigoPermiso::catalogo());
    }

    public static function get_empleados_sin_cuenta(): array|object
    {
        return ApiResponse::success(CuentasData::get_empleados_sin_cuenta());
    }

    public static function get_roles_disponibles(): array|object
    {
        return ApiResponse::success(CuentasData::get_roles_disponibles());
    }

    /**
     * Crear una nueva cuenta de usuario.
     *
     * Un usuario `Interno` se vincula a un empleado; uno `Cliente`, a una
     * planta destino (y su RUC es el username por defecto).
     *
     * @param  array<int, int>  $sucursales
     * @param  array<int, string>  $permisos
     * @param  array<int, array{tipo: string, id: int, nivel_acceso: string}>  $accesos
     */
    public static function crear_cuenta(
        ?int $id_rol,
        string $tipo,
        ?int $id_empleado,
        ?int $id_cliente,
        ?string $codigo,
        string $username,
        string $password,
        array $sucursales = [],
        array $permisos = [],
        array $accesos = []
    ): array|object {
        try {
            return DB::transaction(function () use ($id_rol, $tipo, $id_empleado, $id_cliente, $codigo, $username, $password, $sucursales, $permisos, $accesos) {
                $esCliente = $tipo === 'Cliente';
                $hojas = AccesoUsuarioData::get_hojas_del_arbol();
                $accesosNormalizados = self::normalizar_accesos($accesos, $hojas);

                // Si no se pasa rol explícito, se crea un rol exclusivo 1-a-1
                // nombrado como el empleado (o cliente) y se puebla modulo_rol.
                if ($id_rol === null) {
                    if (empty($accesosNormalizados)) {
                        return ApiResponse::error('Debe asignar acceso al menos a una vista.');
                    }

                    $nombreRol = self::resolver_nombre_rol($tipo, $id_empleado, $id_cliente, $username);
                    $id_rol = RolesData::crear_rol([
                        'nombre' => $nombreRol,
                        'descripcion' => "Rol exclusivo de la cuenta {$username}",
                        'estado' => 'Activo',
                    ]);

                    PermisosData::reemplazar_permisos_rol($id_rol, $accesosNormalizados);
                }

                // El usuario Cliente no tiene empleado: su identidad es el cliente.
                $id_usuario = CuentasData::insert_usuario([
                    'id_rol' => $id_rol,
                    'id_empleado' => $esCliente ? null : $id_empleado,
                    'id_cliente' => $esCliente ? $id_cliente : null,
                    'tipo' => $tipo,
                    'codigo' => $esCliente ? null : $codigo,
                    'username' => $username,
                    'password' => Hash::make($password),
                    'password_plano' => $esCliente ? $password : null,
                    'estado' => 'Activo',
                    'permisos' => json_encode(CodigoPermiso::normalizar($permisos)),
                ]);

                if (! $esCliente) {
                    CuentasData::reemplazar_sucursales($id_usuario, $sucursales);
                }

                // El resto de vistas del árbol se guarda como Visor (fallback).
                // El cliente queda siempre en Visor.
                $accesosCompletos = self::completar_con_fallback($accesosNormalizados, $esCliente, $hojas);

                AccesoUsuarioData::reemplazar_accesos($id_usuario, $accesosCompletos);

                $creado = CuentasData::get_usuario_by_id($id_usuario);
                if ($creado) {
                    $creado->sucursales = $esCliente ? [] : $sucursales;
                    $creado->permisos = CodigoPermiso::decodificar($creado->permisos);
                }

                return ApiResponse::success($creado, 'Cuenta creada correctamente.');
            });
        } catch (\DomainException $e) {
            return ApiResponse::error($e->getMessage());
        }
    }

    /**
     * Actualizar datos de la cuenta (incluyendo contraseña opcional).
     *
     * El tipo de la cuenta es fijo: se define al crearla y define si la
     * cuenta está ligada a un empleado o a una planta destino.
     *
     * @param  array<int, int>|null  $sucursales
     * @param  array<int, string>|null  $permisos
     * @param  array<int, array{tipo: string, id: int, nivel_acceso: string}>|null  $accesos
     */
    public static function actualizar_cuenta(
        int $id_usuario,
        ?int $id_rol,
        ?int $id_cliente,
        ?string $codigo,
        string $username,
        ?string $password = null,
        ?string $estado = null,
        ?array $sucursales = null,
        ?array $permisos = null,
        ?array $accesos = null
    ): array|object {
        try {
            return DB::transaction(function () use ($id_usuario, $id_rol, $id_cliente, $codigo, $username, $password, $estado, $sucursales, $permisos, $accesos) {
                $usuario = CuentasData::get_usuario_by_id($id_usuario);

                if (! $usuario) {
                    return ApiResponse::error('La cuenta no existe.');
                }

                $esCliente = $usuario->tipo === 'Cliente';
                $idRolFinal = $id_rol ?? (int) $usuario->id_rol;
                $hojas = $accesos !== null ? AccesoUsuarioData::get_hojas_del_arbol() : null;
                $accesosNormalizados = ($accesos !== null && $hojas !== null)
                    ? self::normalizar_accesos($accesos, $hojas)
                    : null;

                // En modo rol propio (sin id_rol explícito), sincroniza modulo_rol.
                // Si el rol actual es compartido por más de un usuario, se crea uno
                // exclusivo para no alterar las vistas de las demás cuentas.
                if ($id_rol === null && $accesosNormalizados !== null) {
                    if (empty($accesosNormalizados)) {
                        return ApiResponse::error('Debe asignar acceso al menos a una vista.');
                    }

                    $idRolActual = (int) $usuario->id_rol;
                    if (CuentasData::contar_usuarios_con_rol($idRolActual) > 1) {
                        $nombreRol = self::resolver_nombre_rol(
                            (string) $usuario->tipo,
                            $usuario->id_empleado ? (int) $usuario->id_empleado : null,
                            $esCliente ? ($id_cliente ?? ($usuario->id_cliente ? (int) $usuario->id_cliente : null)) : null,
                            $username
                        );
                        $idRolFinal = RolesData::crear_rol([
                            'nombre' => $nombreRol,
                            'descripcion' => "Rol exclusivo de la cuenta {$username}",
                            'estado' => 'Activo',
                        ]);
                    }

                    PermisosData::reemplazar_permisos_rol($idRolFinal, $accesosNormalizados);
                }

                $updateData = [
                    'id_rol' => $idRolFinal,
                    'id_cliente' => $esCliente ? $id_cliente : null,
                    'codigo' => $esCliente ? null : $codigo,
                    'username' => $username,
                ];

                if (! empty($password)) {
                    $updateData['password'] = Hash::make($password);
                    $updateData['password_plano'] = $esCliente ? $password : null;
                }

                if (! empty($estado)) {
                    $updateData['estado'] = $estado;
                }

                if ($permisos !== null) {
                    $updateData['permisos'] = json_encode(CodigoPermiso::normalizar($permisos));
                }

                CuentasData::update_usuario($id_usuario, $updateData);

                if (! $esCliente && $sucursales !== null) {
                    CuentasData::reemplazar_sucursales($id_usuario, $sucursales);
                }

                if ($accesosNormalizados !== null && $hojas !== null) {
                    $accesosCompletos = self::completar_con_fallback($accesosNormalizados, $esCliente, $hojas);

                    AccesoUsuarioData::reemplazar_accesos($id_usuario, $accesosCompletos);
                }

                return ApiResponse::success(null, 'Cuenta actualizada correctamente.');
            });
        } catch (\DomainException $e) {
            return ApiResponse::error($e->getMessage());
        }
    }

    /**
     * Resetear la contraseña de una cuenta a la clave por defecto.
     */
    public static function resetear_clave(int $id_usuario): array|object
    {
        $usuario = CuentasData::get_usuario_by_id($id_usuario);

        if (! $usuario) {
            return ApiResponse::error('La cuenta no existe.');
        }

        $esCliente = $usuario->tipo === 'Cliente';

        CuentasData::update_usuario($id_usuario, [
            'password' => Hash::make(self::CLAVE_RESET),
            'password_plano' => $esCliente ? self::CLAVE_RESET : null,
        ]);

        return ApiResponse::success(
            ['password' => self::CLAVE_RESET],
            'Contraseña reseteada a '.self::CLAVE_RESET.'.'
        );
    }

    /**
     * Accesos (Visor/Editor) de un usuario por vista.
     */
    public static function get_accesos_usuario(int $id_usuario): array|object
    {
        return ApiResponse::success(AccesoUsuarioData::get_accesos_usuario($id_usuario));
    }

    /**
     * Elimina la cuenta (borrado lógico): la cuenta queda en estado
     * `Eliminado` y el usuario original se libera para poder reusarlo.
     *
     * El username pasa a `{usuario}#{id}`: así el identificador queda libre
     * para crear otra cuenta con el mismo nombre y el original queda
     * documentado en el historial.
     */
    public static function eliminar_cuenta(int $id_usuario, int $id_usuario_actual): array|object
    {
        if ($id_usuario === $id_usuario_actual) {
            return ApiResponse::error('No puede eliminar su propia cuenta.');
        }

        $usuario = CuentasData::get_usuario_by_id($id_usuario);

        if (! $usuario) {
            return ApiResponse::error('La cuenta no existe.');
        }

        if ($usuario->estado === 'Eliminado') {
            return ApiResponse::error('La cuenta ya está eliminada.');
        }

        CuentasData::update_usuario($id_usuario, [
            'estado' => 'Eliminado',
            'username' => $usuario->username.'#'.$id_usuario,
        ]);

        return ApiResponse::success(null, 'Cuenta eliminada correctamente.');
    }

    /**
     * Cambia el estado de la cuenta (Activo | Inactivo | Eliminado).
     *
     * Al reactivar una cuenta eliminada se restituye su username original
     * (el que se liberó al eliminarla), siempre que siga libre.
     */
    public static function cambiar_estado_cuenta(int $id_usuario, string $estado): array|object
    {
        if (! in_array($estado, ['Activo', 'Inactivo', 'Eliminado'], true)) {
            return ApiResponse::error('El estado de la cuenta no es válido.');
        }

        $usuario = CuentasData::get_usuario_by_id($id_usuario);

        if (! $usuario) {
            return ApiResponse::error('La cuenta no existe.');
        }

        $update = ['estado' => $estado];

        if ($estado === 'Activo' && str_contains($usuario->username, '#')) {
            $original = explode('#', $usuario->username)[0];

            if ($original !== '' && ! CuentasData::existe_username($original, $id_usuario)) {
                $update['username'] = $original;
            }
        }

        CuentasData::update_usuario($id_usuario, $update);

        return ApiResponse::success(null, 'Estado de la cuenta actualizado.');
    }

    /**
     * Guardar los accesos (Visor/Editor) de un usuario por vista.
     *
     * @param  array<int, array{tipo: string, id: int, nivel_acceso: string}>  $accesos
     */
    public static function guardar_accesos_usuario(int $id_usuario, array $accesos): array|object
    {
        $usuario = CuentasData::get_usuario_by_id($id_usuario);

        if (! $usuario) {
            return ApiResponse::error('La cuenta no existe.');
        }

        // Las vistas sin asignar quedan en Visor; el cliente, siempre.
        $hojas = AccesoUsuarioData::get_hojas_del_arbol();
        $accesosNormalizados = self::normalizar_accesos($accesos, $hojas);
        $nivel = self::completar_con_fallback($accesosNormalizados, $usuario->tipo === 'Cliente', $hojas);

        AccesoUsuarioData::reemplazar_accesos($id_usuario, $nivel);

        return ApiResponse::success(AccesoUsuarioData::get_accesos_usuario($id_usuario), 'Accesos actualizados correctamente.');
    }

    /**
     * Actualizar la foto del empleado asociado a una cuenta
     */
    public static function actualizar_foto_empleado(int $id_empleado, UploadedFile $archivo): array|object
    {
        // 1. Guardar el archivo en la carpeta de perfiles
        $resultados = ArchivoHelper::guardarArchivos('perfiles', [$archivo]);

        if (empty($resultados)) {
            return ApiResponse::error('Error al procesar el archivo.');
        }

        $pathRelativo = $resultados[0]['path_relativo'];

        // 2. Actualizar en la base de datos (tabla empleado)
        DB::table('empleado')
            ->where('id', $id_empleado)
            ->update(['path_foto' => asset('storage/'.$pathRelativo)]);

        return ApiResponse::success(
            ['url' => asset('storage/'.$pathRelativo)],
            'Foto actualizada correctamente.'
        );
    }

    /**
     * Normaliza los accesos recibidos en memoria contra las hojas válidas del árbol
     * (sin disparar consultas N+1).
     *
     * @param  array<int, array{tipo: string, id: int, nivel_acceso: string}>  $accesos
     * @param  array<int, array{tipo: string, id: int}>  $hojas
     * @return array<int, array{tipo: string, id: int, nivel_acceso: string}>
     */
    private static function normalizar_accesos(array $accesos, array $hojas): array
    {
        $validos = array_map(
            fn (NivelAcceso $n) => $n->value,
            NivelAcceso::cases()
        );

        $hojasSet = [];
        foreach ($hojas as $hoja) {
            $hojasSet[$hoja['tipo'].':'.$hoja['id']] = true;
        }

        $normalizado = [];
        foreach ($accesos as $acceso) {
            $tipo = $acceso['tipo'] ?? null;
            $id = (int) ($acceso['id'] ?? 0);
            $nivel = $acceso['nivel_acceso'] ?? null;

            if (! in_array($tipo, ['menu', 'submenu', 'modulo'], true)) {
                continue;
            }

            if (! in_array($nivel, $validos, true)) {
                continue;
            }

            if ($id < 1 || ! isset($hojasSet[$tipo.':'.$id])) {
                continue;
            }

            $normalizado[] = [
                'tipo' => $tipo,
                'id' => $id,
                'nivel_acceso' => $nivel,
            ];
        }

        return $normalizado;
    }

    /**
     * Completa los accesos sobre TODAS las vistas del árbol.
     *
     * Las vistas que no vengan en `$accesosNormalizados` se guardan como `Visor`
     * (fallback). Las cuentas de cliente quedan siempre en `Visor`.
     *
     * @param  array<int, array{tipo: string, id: int, nivel_acceso: string}>  $accesosNormalizados
     * @param  array<int, array{tipo: string, id: int}>  $hojas
     * @return array<int, array{tipo: string, id: int, nivel_acceso: string}>
     */
    private static function completar_con_fallback(array $accesosNormalizados, bool $esCliente, array $hojas): array
    {
        $asignados = [];
        foreach ($accesosNormalizados as $acceso) {
            $asignados[$acceso['tipo'].':'.$acceso['id']] = $acceso['nivel_acceso'];
        }

        $completos = [];
        foreach ($hojas as $hoja) {
            $clave = $hoja['tipo'].':'.$hoja['id'];

            $completos[] = [
                'tipo' => $hoja['tipo'],
                'id' => $hoja['id'],
                'nivel_acceso' => $esCliente
                    ? NivelAcceso::Visor->value
                    : ($asignados[$clave] ?? NivelAcceso::Visor->value),
            ];
        }

        return $completos;
    }

    /**
     * Nombre para el rol exclusivo de la cuenta: nombre del empleado (o razón
     * social del cliente) recortado al límite de `rol.nombre` (64 chars).
     */
    private static function resolver_nombre_rol(
        string $tipo,
        ?int $id_empleado,
        ?int $id_cliente,
        string $username
    ): string {
        $nombre = null;
        if ($tipo === 'Cliente' && $id_cliente !== null) {
            $nombre = CuentasData::get_nombre_cliente($id_cliente);
        } elseif ($id_empleado !== null) {
            $nombre = CuentasData::get_nombre_empleado($id_empleado);
        }

        return mb_substr($nombre ?: $username, 0, 64);
    }
}
