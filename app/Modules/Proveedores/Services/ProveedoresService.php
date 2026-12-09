<?php

namespace App\Modules\Proveedores\Services;

use App\Modules\CuentasBancariasProveedor\Data\CuentasBancariasProveedorData;
use App\Modules\Proveedores\Data\ProveedoresData;
use App\Shared\Responses\ApiResponse;
use Illuminate\Support\Facades\DB;

class ProveedoresService
{
    public static function get_proveedores(): array
    {
        $data = ProveedoresData::get_proveedores();

        return ApiResponse::success($data, 'Proveedores obtenidos correctamente');
    }

    /**
     * @param  array  $cuentas  Listado de cuentas bancarias (opcional)
     *                          - id_banco (int)
     *                          - moneda (string)
     *                          - numero_cuenta (string)
     *                          - cci (string|null)
     *                          - es_para_detraccion (int)
     */
    public static function crear_proveedor(
        string $tipoEntidad,
        ?string $dni,
        ?string $ruc,
        string $razonSocial,
        ?string $direccion,
        ?string $telefono,
        ?string $correo,
        array $cuentas = [],
        ?string $origenGuias = null,
        ?string $destinoGuias = null
    ): array {
        return DB::transaction(function () use ($tipoEntidad, $dni, $ruc, $razonSocial, $direccion, $telefono, $correo, $cuentas, $origenGuias, $destinoGuias) {
            $id = ProveedoresData::crear_proveedor(
                $tipoEntidad,
                $dni,
                $ruc,
                $razonSocial,
                $direccion,
                $telefono,
                $correo,
                $origenGuias,
                $destinoGuias
            );

            foreach ($cuentas as $cta) {
                CuentasBancariasProveedorData::crear_cuenta_bancaria(
                    $id,
                    $cta['id_banco'],
                    $cta['moneda'],
                    $cta['numero_cuenta'],
                    $cta['cci'] ?? null,
                    (int) ($cta['es_para_detraccion'] ?? 0)
                );
            }

            $new_proveedor = ProveedoresData::get_proveedor_by_id($id);

            return ApiResponse::success($new_proveedor, 'Proveedor registrado correctamente');
        });
    }

    public static function editar_proveedor(
        int $id,
        string $tipoEntidad,
        ?string $dni,
        ?string $ruc,
        string $razonSocial,
        ?string $direccion,
        ?string $telefono,
        ?string $correo,
        ?string $origenGuias = null,
        ?string $destinoGuias = null
    ): array {
        ProveedoresData::editar_proveedor($id, $tipoEntidad, $dni, $ruc, $razonSocial, $direccion, $telefono, $correo, $origenGuias, $destinoGuias);
        $updated = ProveedoresData::get_proveedor_by_id($id);

        return ApiResponse::success($updated, 'Proveedor editado correctamente');
    }

    public static function cambiar_estado_proveedor(int $id, string $estado): array
    {
        ProveedoresData::cambiar_estado_proveedor($id, $estado);
        $updated = ProveedoresData::get_proveedor_by_id($id);

        return ApiResponse::success($updated, 'Estado del proveedor cambiado correctamente');
    }

    public static function eliminar_proveedor(int $id): array
    {
        ProveedoresData::eliminar_proveedor($id);

        return ApiResponse::success(null, 'Proveedor eliminado correctamente');
    }

    public static function get_concesiones(int $id_proveedor): array
    {
        $data = ProveedoresData::get_concesiones($id_proveedor);

        return ApiResponse::success($data, 'Concesiones del proveedor obtenidas correctamente');
    }

    public static function asociar_concesion(int $id_proveedor, int $id_concesion): array
    {
        if (ProveedoresData::existe_concesion_proveedor($id_proveedor, $id_concesion)) {
            return ApiResponse::error('Esta concesión ya está asociada a este proveedor');
        }
        ProveedoresData::asociar_concesion($id_proveedor, $id_concesion);

        return ApiResponse::success(null, 'Concesión asociada correctamente');
    }

    public static function desasociar_concesion(int $id_proveedor, int $id_concesion): array
    {
        ProveedoresData::desasociar_concesion($id_proveedor, $id_concesion);

        return ApiResponse::success(null, 'Concesión desasociada correctamente');
    }

    public static function get_contactos(int $id_proveedor): array
    {
        $data = ProveedoresData::get_contactos($id_proveedor);

        return ApiResponse::success($data, 'Contactos del proveedor obtenidos correctamente');
    }

    public static function crear_contacto(
        int $id_proveedor,
        int $id_empleado_registro,
        string $nombre_completo,
        ?string $dni,
        ?string $telefono,
        ?string $correo
    ): array {
        if (! ProveedoresData::get_proveedor_by_id($id_proveedor)) {
            return ApiResponse::error('No se encontró el proveedor.', 404);
        }

        $id = ProveedoresData::crear_contacto(
            $id_proveedor,
            $id_empleado_registro,
            $nombre_completo,
            $dni,
            $telefono,
            $correo
        );

        $contacto = ProveedoresData::get_contacto_por_id($id);

        return ApiResponse::success($contacto, 'Contacto registrado correctamente');
    }

    public static function editar_contacto(
        int $id_contacto,
        string $nombre_completo,
        ?string $dni,
        ?string $telefono,
        ?string $correo
    ): array {
        if (! ProveedoresData::get_contacto_por_id($id_contacto)) {
            return ApiResponse::error('No se encontró el contacto.', 404);
        }

        ProveedoresData::editar_contacto($id_contacto, $nombre_completo, $dni, $telefono, $correo);

        $contacto = ProveedoresData::get_contacto_por_id($id_contacto);

        return ApiResponse::success($contacto, 'Contacto actualizado correctamente');
    }

    public static function eliminar_contacto(int $id_contacto): array
    {
        if (! ProveedoresData::get_contacto_por_id($id_contacto)) {
            return ApiResponse::error('No se encontró el contacto.', 404);
        }

        ProveedoresData::eliminar_contacto($id_contacto);

        return ApiResponse::success(null, 'Contacto eliminado correctamente');
    }

    /**
     * Contacto que debe figurar en los documentos del proveedor.
     *
     * Si el proveedor no tiene contactos registrados, se replica la
     * información del propio proveedor (razón social, teléfono y correo).
     */
    public static function get_contacto_documento(int $id_proveedor): array
    {
        $data = ProveedoresData::get_contacto_documento($id_proveedor);

        return ApiResponse::success($data, 'Contacto del proveedor obtenido correctamente');
    }

    public static function get_puntos_partida(int $id_proveedor): array
    {
        $data = ProveedoresData::get_puntos_partida($id_proveedor);

        return ApiResponse::success($data, 'Puntos de partida obtenidos correctamente');
    }

    public static function crear_punto_partida(
        int $id_proveedor,
        int $id_departamento,
        int $id_provincia,
        int $id_distrito,
        string $direccion
    ): array {
        if (! ProveedoresData::get_proveedor_by_id($id_proveedor)) {
            return ApiResponse::error('No se encontró el proveedor.', 404);
        }

        $id = ProveedoresData::crear_punto_partida(
            $id_proveedor,
            $id_departamento,
            $id_provincia,
            $id_distrito,
            $direccion
        );

        $punto = ProveedoresData::get_punto_partida_por_id($id);

        return ApiResponse::success($punto, 'Punto de partida registrado correctamente');
    }

    public static function editar_punto_partida(
        int $id,
        int $id_departamento,
        int $id_provincia,
        int $id_distrito,
        string $direccion
    ): array {
        if (! ProveedoresData::get_punto_partida_por_id($id)) {
            return ApiResponse::error('No se encontró el punto de partida.', 404);
        }

        ProveedoresData::editar_punto_partida(
            $id,
            $id_departamento,
            $id_provincia,
            $id_distrito,
            $direccion
        );

        $punto = ProveedoresData::get_punto_partida_por_id($id);

        return ApiResponse::success($punto, 'Punto de partida actualizado correctamente');
    }

    public static function cambiar_estado_punto_partida(int $id, string $estado): array
    {
        if (! ProveedoresData::get_punto_partida_por_id($id)) {
            return ApiResponse::error('No se encontró el punto de partida.', 404);
        }

        ProveedoresData::cambiar_estado_punto_partida($id, $estado);
        $punto = ProveedoresData::get_punto_partida_por_id($id);

        return ApiResponse::success($punto, 'Estado del punto de partida actualizado correctamente');
    }
}
