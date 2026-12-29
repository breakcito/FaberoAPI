<?php

namespace App\Services;

use App\Data\ProveedoresData;
use App\Shared\Enums\_Generic\EstadoBase;
use App\Shared\Enums\_Generic\TipoEntidad;
use App\Shared\Responses\ApiResponse;

class ProveedoresService
{
    /**
     * Listar almacenes.
     */
    public static function get_proveedores(
        ?int $id_proveedor = null,
        ?EstadoBase $estado = null,
        ?TipoEntidad $tipoEntidad = null
    ) {
        $empleados = ProveedoresData::get_proveedores(
            id_proveedor: $id_proveedor,
            estado: $estado,
            tipoEntidad: $tipoEntidad
        );

        return ApiResponse::success($empleados);
    }

    /**
     * Registrar un proveedor y devolverlo con el mismo shape del listado.
     *
     * @param  array{
     *   tipo_entidad?: string|null,
     *   dni?: string|null,
     *   ruc?: string|null,
     *   razon_social: string,
     *   direccion?: string|null,
     *   telefono?: string|null,
     *   correo?: string|null
     * }  $data
     */
    public static function crear_proveedor(array $data): array
    {
        if (trim($data['razon_social']) === '') {
            return ApiResponse::error('La razón social es requerida');
        }

        $id = ProveedoresData::crear_proveedor([
            'tipo_entidad' => $data['tipo_entidad'] ?? null,
            'dni' => isset($data['dni']) && trim($data['dni']) !== '' ? trim($data['dni']) : null,
            'ruc' => isset($data['ruc']) && trim($data['ruc']) !== '' ? trim($data['ruc']) : null,
            'razon_social' => trim($data['razon_social']),
            'direccion' => isset($data['direccion']) && trim($data['direccion']) !== '' ? trim($data['direccion']) : null,
            'telefono' => isset($data['telefono']) && trim($data['telefono']) !== '' ? trim($data['telefono']) : null,
            'correo' => isset($data['correo']) && trim($data['correo']) !== '' ? trim($data['correo']) : null,
        ]);

        $nuevo = ProveedoresData::get_proveedores(id_proveedor: $id)[0] ?? null;

        return ApiResponse::success($nuevo, 'Proveedor registrado correctamente');
    }
}
