<?php

namespace App\Modules\ContabilidadVenta\Services;

use App\Modules\ContabilidadVenta\Data\ContabilidadVentaData;
use App\Shared\Enums\ContabilidadVenta\EstadoComprobanteVenta;
use App\Shared\Enums\ContabilidadVenta\MedioPagoComprobanteVenta;
use App\Shared\Enums\ContabilidadVenta\TipoPagoComprobanteVenta;
use App\Shared\Helpers\ArchivoHelper;
use App\Shared\Responses\ApiResponse;
use Exception;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

class ContabilidadVentaService
{
    /**
     * Listar comprobantes de venta con filtros opcionales.
     */
    public static function listar_comprobantes(?int $idPlanta = null, ?string $estado = null, ?string $fechaInicio = null, ?string $fechaFin = null): array
    {
        $data = ContabilidadVentaData::get_comprobantes($idPlanta, $estado, $fechaInicio, $fechaFin);

        return ApiResponse::success($data);
    }

    /**
     * Obtener comprobante de venta por ID.
     */
    public static function obtener_comprobante(int $id): array
    {
        $data = ContabilidadVentaData::get_comprobante_by_id($id);
        if (! $data) {
            return ApiResponse::error('Comprobante de venta no encontrado.');
        }

        return ApiResponse::success($data);
    }

    /**
     * Obtener detalles de valorización de venta disponibles para una planta.
     */
    public static function get_detalles_disponibles(int $idPlanta): array
    {
        $data = ContabilidadVentaData::get_detalles_valorizacion_disponibles($idPlanta);

        return ApiResponse::success($data);
    }

    /**
     * Obtener anticipos activos con saldo para una planta.
     */
    public static function get_anticipos_disponibles(int $idPlanta): array
    {
        $data = ContabilidadVentaData::get_anticipos_disponibles($idPlanta);

        return ApiResponse::success($data);
    }

    /**
     * Crear un nuevo comprobante de venta.
     *
     * @param  array<string,mixed>  $payload
     * @param  UploadedFile[]  $archivosEvidencia
     */
    public static function crear_comprobante(array $payload, array $archivosEvidencia = []): array
    {
        try {
            return DB::transaction(function () use ($payload, $archivosEvidencia) {
                $idPlanta = (int) ($payload['id_planta_destino'] ?? 0);
                if ($idPlanta <= 0) {
                    return ApiResponse::error('Debe seleccionar una planta destino válida.');
                }

                // Autoelegir Fabero si no viene id_empresa
                $idEmpresa = ! empty($payload['id_empresa']) ? (int) $payload['id_empresa'] : 0;
                if ($idEmpresa <= 0) {
                    $idEmpresa = ContabilidadVentaData::obtener_id_empresa_por_defecto();
                }

                $detallesIds = $payload['detalles_ids'] ?? [];
                if (! is_array($detallesIds) || empty($detallesIds)) {
                    return ApiResponse::error('Debe seleccionar al menos un lote valorizado de venta.');
                }

                if (ContabilidadVentaData::existen_detalles_en_comprobante_activo($detallesIds)) {
                    return ApiResponse::error('Uno o más lotes valorizados seleccionados ya forman parte de un comprobante activo.');
                }

                // Sumar subtotales reales desde la BD para garantizar integridad
                $totalDolaresAntesDescuento = ContabilidadVentaData::get_total_subtotal_detalles($detallesIds);
                if ($totalDolaresAntesDescuento <= 0) {
                    return ApiResponse::error('El subtotal de los lotes seleccionados debe ser mayor a cero.');
                }

                $idTipoCambio = ! empty($payload['id_tipo_cambio']) ? (int) $payload['id_tipo_cambio'] : null;
                if ($idTipoCambio !== null && ! ContabilidadVentaData::buscar_tipo_cambio($idTipoCambio)) {
                    return ApiResponse::error('El tipo de cambio indicado no existe.');
                }

                $tipoCambioVenta = isset($payload['tipo_cambio_venta']) ? (float) $payload['tipo_cambio_venta'] : 0.0;
                if ($tipoCambioVenta <= 0) {
                    return ApiResponse::error('El tipo de cambio de venta debe ser mayor a cero.');
                }

                $percentajeIgv = isset($payload['percentaje_igv']) ? (float) $payload['percentaje_igv'] : 0.18;
                $porcentajeDetraccion = isset($payload['porcentaje_detraccion']) ? (float) $payload['porcentaje_detraccion'] : 0.11;

                // Descuento independiente (no se descuenta flete ni penalidad de valorización)
                $descuento = isset($payload['descuento']) ? max(round((float) $payload['descuento'], 2), 0.0) : 0.0;

                $totalDolares = max(round($totalDolaresAntesDescuento - $descuento, 2), 0.0);
                $totalSolesAntesDescuento = round($totalDolaresAntesDescuento * $tipoCambioVenta, 2);
                $totalSoles = max(round($totalDolares * $tipoCambioVenta, 2), 0.0);
                $montoIgvSoles = round($totalSoles * $percentajeIgv, 2);

                // Anticipos
                $anticiposItems = $payload['anticipos'] ?? [];
                $montoPagadoAnticipos = 0.0;
                if (is_array($anticiposItems)) {
                    foreach ($anticiposItems as $ant) {
                        $montoPagadoAnticipos += (float) ($ant['monto_retirado'] ?? 0);
                    }
                }
                $montoPagadoAnticipos = round($montoPagadoAnticipos, 2);

                $baseDetraccion = max(round($totalDolares - $montoPagadoAnticipos, 2), 0.0);
                $montoDetraccion = round($baseDetraccion * $porcentajeDetraccion, 2);
                $montoDetraccionSoles = round($montoDetraccion * $tipoCambioVenta, 2);
                $montoNeto = max(round($totalDolares - $montoPagadoAnticipos - $montoDetraccion, 2), 0.0);

                // Determinar tipo de pago
                if ($montoPagadoAnticipos <= 0.001) {
                    $tipoPago = TipoPagoComprobanteVenta::Transferencia;
                } elseif ($montoNeto <= 0.001) {
                    $tipoPago = TipoPagoComprobanteVenta::Anticipo;
                } else {
                    $tipoPago = TipoPagoComprobanteVenta::Mixto;
                }

                // Archivos adjuntos
                $evidenciasGuardadas = ! empty($archivosEvidencia)
                    ? ArchivoHelper::guardarArchivos('comprobantes_venta', $archivosEvidencia)
                    : [];

                $idEmpleado = (int) ($payload['id_empleado_registro'] ?? auth()->id() ?? 1);

                $campos = [
                    'id_empresa' => $idEmpresa,
                    'id_cliente' => $idPlanta,
                    'id_tipo_cambio' => $idTipoCambio,
                    'id_empleado_registro' => $idEmpleado,
                    'id_empleado_anulacion' => null,
                    'tipo_pago' => $tipoPago->value,
                    'codigo_comprobante' => trim((string) ($payload['codigo_comprobante'] ?? '')),
                    'fecha_emision' => (string) ($payload['fecha_emision'] ?? date('Y-m-d')),
                    'evidencias' => json_encode($evidenciasGuardadas),
                    'tipo_cambio_venta' => $tipoCambioVenta,
                    'percentaje_igv' => $percentajeIgv,
                    'porcentaje_detraccion' => $porcentajeDetraccion,
                    'total_dolares_antes_descuento' => round($totalDolaresAntesDescuento, 2),
                    'total_soles_antes_descuento' => round($totalSolesAntesDescuento, 2),
                    'descuento' => $descuento,
                    'total_dolares' => $totalDolares,
                    'total_soles' => $totalSoles,
                    'monto_igv_soles' => $montoIgvSoles,
                    'monto_pagado_anticipos' => $montoPagadoAnticipos,
                    'monto_detraccion' => $montoDetraccion,
                    'monto_detraccion_soles' => $montoDetraccionSoles,
                    'monto_neto' => $montoNeto,
                ];

                $idComprobante = ContabilidadVentaData::crear_comprobante($campos, $detallesIds, $anticiposItems, $idEmpleado);
                $detalle = ContabilidadVentaData::get_comprobante_by_id($idComprobante);

                return ApiResponse::success($detalle, 'Comprobante de venta creado exitosamente.');
            });
        } catch (Exception $e) {
            return ApiResponse::error('Error al registrar comprobante de venta: '.$e->getMessage());
        }
    }

    /**
     * Anular un comprobante de venta.
     *
     * @param  array<string,mixed>  $payload
     * @param  UploadedFile[]  $archivosEvidencia
     */
    public static function anular_comprobante(int $id, array $payload, array $archivosEvidencia = []): array
    {
        try {
            return DB::transaction(function () use ($id, $payload, $archivosEvidencia) {
                $comprobante = ContabilidadVentaData::buscar_comprobante($id);
                if (! $comprobante) {
                    return ApiResponse::error('Comprobante de venta no encontrado.');
                }

                if ($comprobante->estado?->value === EstadoComprobanteVenta::Anulado->value || $comprobante->estado === 'Anulado') {
                    return ApiResponse::error('El comprobante de venta ya se encuentra anulado.');
                }

                $motivo = trim((string) ($payload['motivo'] ?? ''));
                if (empty($motivo)) {
                    return ApiResponse::error('El motivo de anulación es obligatorio.');
                }

                $idEmpleadoAnulacion = (int) ($payload['id_empleado_anulacion'] ?? auth()->id() ?? 1);
                $evidenciasGuardadas = ! empty($archivosEvidencia)
                    ? ArchivoHelper::guardarArchivos('comprobantes_venta/anulaciones', $archivosEvidencia)
                    : null;

                ContabilidadVentaData::anular_comprobante($id, $idEmpleadoAnulacion, $motivo, $evidenciasGuardadas);
                $detalle = ContabilidadVentaData::get_comprobante_by_id($id);

                return ApiResponse::success($detalle, 'Comprobante de venta anulado exitosamente.');
            });
        } catch (Exception $e) {
            return ApiResponse::error('Error al anular comprobante: '.$e->getMessage());
        }
    }

    /**
     * Marcar manualmente un comprobante de venta como Pagado.
     */
    public static function marcar_pagado(int $idComprobante): array
    {
        try {
            return DB::transaction(function () use ($idComprobante) {
                $comprobante = ContabilidadVentaData::buscar_comprobante($idComprobante);
                if (! $comprobante) {
                    return ApiResponse::error('Comprobante de venta no encontrado.');
                }

                $estadoActual = $comprobante->estado?->value ?? (string) $comprobante->estado;
                if ($estadoActual === EstadoComprobanteVenta::Anulado->value) {
                    return ApiResponse::error('No se puede marcar como Pagado un comprobante anulado.');
                }

                if ($estadoActual === EstadoComprobanteVenta::Pagado->value) {
                    return ApiResponse::error('El comprobante de venta ya se encuentra Pagado.');
                }

                ContabilidadVentaData::marcar_comprobante_pagado($idComprobante);
                $detalle = ContabilidadVentaData::get_comprobante_by_id($idComprobante);

                return ApiResponse::success($detalle, 'Comprobante de venta marcado como Pagado.');
            });
        } catch (Exception $e) {
            return ApiResponse::error('Error al marcar comprobante como Pagado: '.$e->getMessage());
        }
    }

    /**
     * Listar pagos de un comprobante.
     */
    public static function listar_pagos(int $idComprobante): array
    {
        $rows = ContabilidadVentaData::get_pagos_by_comprobante($idComprobante);

        return ApiResponse::success($rows);
    }

    /**
     * Registrar un nuevo pago (Planta Destino paga a Empresa Fabero).
     *
     * @param  array<string,mixed>  $payload
     * @param  UploadedFile[]  $archivosEvidencia
     */
    public static function registrar_pago(int $idComprobante, array $payload, array $archivosEvidencia = []): array
    {
        try {
            return DB::transaction(function () use ($idComprobante, $payload, $archivosEvidencia) {
                $comprobante = ContabilidadVentaData::buscar_comprobante($idComprobante);
                if (! $comprobante) {
                    return ApiResponse::error('Comprobante de venta no encontrado.');
                }

                if ($comprobante->estado?->value === EstadoComprobanteVenta::Anulado->value || $comprobante->estado === 'Anulado') {
                    return ApiResponse::error('No se pueden registrar pagos en un comprobante anulado.');
                }

                $idCuentaEmpresa = ! empty($payload['id_cuenta_bancaria_empresa']) ? (int) $payload['id_cuenta_bancaria_empresa'] : 0;
                if ($idCuentaEmpresa <= 0) {
                    return ApiResponse::error('Debe seleccionar la cuenta bancaria de la empresa.');
                }

                $esParaDetraccion = ! empty($payload['es_para_detraccion']) && filter_var($payload['es_para_detraccion'], FILTER_VALIDATE_BOOLEAN);
                $marcarComoPagado = ! empty($payload['marcar_como_pagado']) && filter_var($payload['marcar_como_pagado'], FILTER_VALIDATE_BOOLEAN);
                $monto = (float) ($payload['monto_pagado'] ?? 0);
                if ($monto <= 0) {
                    return ApiResponse::error('El monto a pagar debe ser mayor a cero.');
                }

                $medioPago = MedioPagoComprobanteVenta::tryFrom((string) ($payload['medio_pago'] ?? ''))
                    ?? MedioPagoComprobanteVenta::Transferencia;

                if ($medioPago !== MedioPagoComprobanteVenta::Efectivo && empty($payload['numero_operacion'])) {
                    return ApiResponse::error('El número de operación es obligatorio para transferencias y depósitos.');
                }

                $evidenciasGuardadas = ! empty($archivosEvidencia)
                    ? ArchivoHelper::guardarArchivos('pagos_comprobante_venta', $archivosEvidencia)
                    : [];

                $campos = [
                    'id_comprobante_venta' => $idComprobante,
                    'id_cuenta_bancaria_planta' => ! empty($payload['id_cuenta_bancaria_planta']) ? (int) $payload['id_cuenta_bancaria_planta'] : null,
                    'id_cuenta_bancaria_empresa' => $idCuentaEmpresa,
                    'id_empleado_registro' => (int) ($payload['id_empleado_registro'] ?? auth()->id() ?? 1),
                    'id_empleado_anulacion' => null,
                    'es_para_detraccion' => $esParaDetraccion ? 1 : 0,
                    'medio_pago' => $medioPago->value,
                    'monto_pagado' => $monto,
                    'fecha_hora_pago' => (string) ($payload['fecha_hora_pago'] ?? now()->toDateTimeString()),
                    'numero_operacion' => ! empty($payload['numero_operacion']) ? trim((string) $payload['numero_operacion']) : null,
                    'observacion' => ! empty($payload['observacion']) ? trim((string) $payload['observacion']) : null,
                    'evidencias' => json_encode($evidenciasGuardadas),
                ];

                ContabilidadVentaData::registrar_pago($campos, $marcarComoPagado);
                $comprobanteActualizado = ContabilidadVentaData::get_comprobante_by_id($idComprobante);

                return ApiResponse::success($comprobanteActualizado, 'Pago registrado exitosamente.');
            });
        } catch (Exception $e) {
            return ApiResponse::error('Error al registrar pago: '.$e->getMessage());
        }
    }

    /**
     * Anular un pago individual.
     *
     * @param  array<string,mixed>  $payload
     * @param  UploadedFile[]  $archivosEvidencia
     */
    public static function anular_pago(int $idPago, array $payload, array $archivosEvidencia = []): array
    {
        try {
            return DB::transaction(function () use ($idPago, $payload, $archivosEvidencia) {
                $motivo = trim((string) ($payload['motivo'] ?? ''));
                if (empty($motivo)) {
                    return ApiResponse::error('El motivo de anulación es obligatorio.');
                }

                $idEmpleadoAnulacion = (int) ($payload['id_empleado_anulacion'] ?? auth()->id() ?? 1);
                $evidenciasGuardadas = ! empty($archivosEvidencia)
                    ? ArchivoHelper::guardarArchivos('pagos_comprobante_venta/anulaciones', $archivosEvidencia)
                    : null;

                $ok = ContabilidadVentaData::anular_pago($idPago, $idEmpleadoAnulacion, $motivo, $evidenciasGuardadas);
                if (! $ok) {
                    return ApiResponse::error('El pago no existe o ya ha sido anulado.');
                }

                return ApiResponse::success(null, 'Pago anulado exitosamente.');
            });
        } catch (Exception $e) {
            return ApiResponse::error('Error al anular pago: '.$e->getMessage());
        }
    }
}
