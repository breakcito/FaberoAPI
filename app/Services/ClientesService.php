<?php

namespace App\Services;

use App\Data\ClientesData;
use App\Shared\Enums\_Generic\EstadoBase;
use App\Shared\Responses\ApiResponse;

class ClientesService
{
    /**
     * Listar clientes con filtros opcionales.
     */
    public static function get_clientes(
        ?int $id_cliente = null,
        ?EstadoBase $estado = null,
        ?bool $para_venta_mineral = null,
        ?string $busqueda = null,
        ?bool $con_cuentas = null,
        ?bool $con_puntos_llegada = null
    ): array {
        $clientes = ClientesData::get_clientes(
            id_cliente: $id_cliente,
            estado: $estado,
            para_venta_mineral: $para_venta_mineral,
            busqueda: $busqueda,
            con_cuentas: $con_cuentas,
            con_puntos_llegada: $con_puntos_llegada,
        );

        return ApiResponse::success($clientes);
    }

    /**
     * Registrar un cliente y devolverlo con el mismo shape del listado.
     *
     * @param  array{
     *   ruc: string,
     *   razon_social: string,
     *   direccion?: string|null,
     *   telefono?: string|null,
     *   correo?: string|null,
     *   para_venta_mineral?: bool|null
     * }  $data
     */
    public static function crear_cliente(array $data): array
    {
        $ruc = trim($data['ruc']);
        if (ClientesData::existe_ruc($ruc)) {
            return ApiResponse::error('El RUC ingresado ya está registrado para otro cliente');
        }

        $id = ClientesData::crear_cliente([
            'ruc' => $ruc,
            'razon_social' => trim($data['razon_social']),
            'direccion' => isset($data['direccion']) && trim($data['direccion']) !== '' ? trim($data['direccion']) : null,
            'telefono' => isset($data['telefono']) && trim($data['telefono']) !== '' ? trim($data['telefono']) : null,
            'correo' => isset($data['correo']) && trim($data['correo']) !== '' ? trim($data['correo']) : null,
            'para_venta_mineral' => ! empty($data['para_venta_mineral']),
        ]);

        $nuevo = ClientesData::get_clientes(id_cliente: $id)[0] ?? null;

        return ApiResponse::success($nuevo, 'Cliente registrado correctamente');
    }
}
