<?php

namespace App\Services;

use App\Data\ValorizacionCompraAuxData;
use App\Modules\CuentasBancariasProveedor\Services\CuentasBancariasProveedorService;
use App\Modules\Proveedores\Services\ProveedoresService;
use App\Shared\Responses\ApiResponse;

class ValorizacionCompraAuxService
{
    /**
     * Obtener listado de proveedores que poseen lotes comercializables con guías y no valorizados
     */
    public static function get_proveedores_con_lotes(): array
    {
        return ValorizacionCompraAuxData::get_proveedores_con_lotes();
    }

    /**
     * Obtener concesiones asociadas a un proveedor
     */
    public static function get_concesiones_proveedor(int $idProveedor): array
    {
        return ValorizacionCompraAuxData::get_concesiones_proveedor($idProveedor);
    }

    /**
     * Asociar una concesión existente a un proveedor.
     */
    public static function asociar_concesion_proveedor(int $idProveedor, int $idConcesion): array
    {
        return ProveedoresService::asociar_concesion($idProveedor, $idConcesion);
    }

    /**
     * Obtener contactos registrados de un proveedor.
     */
    public static function get_contactos_proveedor(int $idProveedor): array
    {
        return ProveedoresService::get_contactos($idProveedor);
    }

    /**
     * Registrar un nuevo contacto para un proveedor.
     */
    public static function crear_contacto_proveedor(
        int $idProveedor,
        int $idEmpleadoRegistro,
        string $nombreCompleto,
        ?string $dni,
        ?string $telefono,
        ?string $correo
    ): array {
        return ProveedoresService::crear_contacto(
            $idProveedor,
            $idEmpleadoRegistro,
            $nombreCompleto,
            $dni,
            $telefono,
            $correo
        );
    }

    /**
     * Obtener cuentas bancarias (ordinarias y detracción) de un proveedor
     */
    public static function get_cuentas_bancarias_proveedor(int $idProveedor): array
    {
        return ValorizacionCompraAuxData::get_cuentas_bancarias_proveedor($idProveedor);
    }

    /**
     * Registrar una cuenta bancaria para un proveedor.
     */
    public static function crear_cuenta_bancaria_proveedor(
        int $idProveedor,
        int $idBanco,
        string $moneda,
        string $numeroCuenta,
        ?string $cci,
        int $esParaDetraccion
    ): array {
        return CuentasBancariasProveedorService::crear_cuenta_bancaria(
            $idProveedor,
            $idBanco,
            $moneda,
            $numeroCuenta,
            $cci,
            $esParaDetraccion
        );
    }

    /**
     * Obtener anticipos con saldo disponible de un proveedor
     */
    public static function get_anticipos_proveedor(int $idProveedor): array
    {
        return ValorizacionCompraAuxData::get_anticipos_proveedor($idProveedor);
    }

    /**
     * Obtener lotes disponibles con sus análisis y condiciones comerciales por ley
     */
    public static function get_lotes_disponibles_valorizacion(int $idProveedor, ?int $idValorizacionEdicion = null): array
    {
        return ValorizacionCompraAuxData::get_lotes_disponibles_valorizacion($idProveedor, $idValorizacionEdicion);
    }

    /**
     * Obtener valorizaciones aprobadas de un proveedor (las que aún no tienen comprobante)
     * para usarlas en el formulario de registro de comprobantes.
     */
    public static function get_valorizaciones_aprobadas_por_proveedor(int $idProveedor): array
    {
        $data = ValorizacionCompraAuxData::get_valorizaciones_aprobadas_por_proveedor($idProveedor);

        return ApiResponse::success($data, 'Valorizaciones aprobadas obtenidas correctamente.');
    }
}
