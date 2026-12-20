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
}
