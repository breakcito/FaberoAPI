<?php

namespace App\Modules\ContabilidadCompra\Services;

use App\Models\ComprobanteCompra;
use App\Models\ComprobanteNota;
use App\Modules\ContabilidadCompra\Data\ComprobanteNotaData;
use App\Modules\ContabilidadCompra\Data\ContabilidadCompraData;
use App\Shared\Enums\_Generic\Periodo;
use App\Shared\Enums\ContabilidadCompra\EstadoComprobanteCompra;
use App\Shared\Enums\ContabilidadCompra\MotivoNotaCreditoComprobante;
use App\Shared\Enums\ContabilidadCompra\MotivoNotaDebitoComprobante;
use App\Shared\Enums\ContabilidadCompra\TipoNotaComprobante;
use App\Shared\Helpers\ArchivoHelper;
use App\Shared\Helpers\CorrelativoHelper;
use App\Shared\Responses\_Generic\RES_CambiosLog;
use App\Shared\Responses\ApiResponse;
use DateTimeInterface;
use Exception;
use Illuminate\Support\Facades\DB;

class ComprobanteNotaService
{
    private const MOTIVO_NC_MONTO = 'Modificación por monto';

    private const MOTIVO_NC_DATOS = 'Modificación de datos';

    private const MOTIVO_NC_ANULACION = 'Anulación de la operación';

    private const MOTIVO_ND_AUMENTO = 'Aumento en el valor';

    private const MOTIVO_ND_DESCUENTO = 'Descuento en el valor';

    /**
     * Listar las notas de un comprobante.
     */
    public static function listar_notas(int $idComprobante): array
    {
        $comprobante = ComprobanteCompra::find($idComprobante);
        if (! $comprobante) {
            return ApiResponse::error("Comprobante con ID {$idComprobante} no encontrado.");
        }

        $notas = ComprobanteNotaData::get_notas_by_comprobante($idComprobante);

        return ApiResponse::success($notas, 'Notas del comprobante obtenidas correctamente.');
    }

    /**
     * Registrar una nota de crédito o débito sobre un comprobante.
     *
     * Nota de Crédito soporta 3 motivos:
     * - "Modificación por monto": dirimencia, recalcula montos finales.
     * - "Modificación de datos": solo evidencia documental, no altera montos.
     * - "Anulación de la operación": anula el comprobante o, si llegan datos de
     *   refacturación (serie, numero, fecha_emision_comprobante, tipo_cambio_venta),
     *   actualiza el comprobante y registra el cambio en `cambios_log`.
     *
     * Nota de Débito: siempre es por dirimencia. Soporta sentido
     * "Aumento en el valor" (+monto) | "Descuento en el valor" (-monto),
     * persistido en `comprobante_nota.motivo`.
     *
     * @param  array<string,mixed>  $payload
     * @param  array<int,\Illuminate\Http\UploadedFile>  $archivosEvidencia
     */
    public static function registrar_nota(int $idComprobante, array $payload, array $archivosEvidencia = []): array
    {
        // --- VALIDACIONES (fuera de la transacción) ---
        $comprobante = ComprobanteCompra::find($idComprobante);
        if (! $comprobante) {
            return ApiResponse::error("Comprobante con ID {$idComprobante} no encontrado.");
        }

        $estadoActual = ContabilidadCompraService::estado_valor($comprobante->estado);
        if ($estadoActual === EstadoComprobanteCompra::Anulado->value) {
            return ApiResponse::error('No se pueden emitir notas sobre un comprobante anulado.');
        }

        $tipo = TipoNotaComprobante::tryFrom((string) ($payload['tipo'] ?? ''));
        if (! $tipo) {
            return ApiResponse::error('Tipo de nota inválido. Use Credito o Debito.');
        }

        $idEmpleado = (int) ($payload['id_empleado_registro'] ?? 0);
        $rawMotivo = trim((string) ($payload['motivo'] ?? ''));
        $rawSentido = trim((string) ($payload['sentido'] ?? ''));

        if ($tipo === TipoNotaComprobante::Debito) {
            $codigoMotivo = $rawSentido !== '' ? $rawSentido : $rawMotivo;
            if (! self::motivoValidoParaTipo($tipo, $codigoMotivo)) {
                return ApiResponse::error(
                    "El sentido/motivo '{$codigoMotivo}' no es válido para Nota de Débito. Use 'Aumento en el valor' o 'Descuento en el valor'."
                );
            }
        } else {
            $codigoMotivo = $rawMotivo;
            if (! self::motivoValidoParaTipo($tipo, $codigoMotivo)) {
                return ApiResponse::error(
                    "El motivo '{$codigoMotivo}' no es válido para Nota de Crédito. Use 'Modificación por monto', 'Modificación de datos' o 'Anulación de la operación'."
                );
            }
        }

        $esNcDatos = $tipo === TipoNotaComprobante::Credito
            && in_array($codigoMotivo, [self::MOTIVO_NC_DATOS, '02', '03'], true);
        $esNcAnulacion = $tipo === TipoNotaComprobante::Credito
            && in_array($codigoMotivo, [self::MOTIVO_NC_ANULACION, '01'], true);
        $esMonetaria = ! $esNcDatos && ! $esNcAnulacion;

        $signo = ComprobanteNotaData::resolver_signo_nota($tipo->value, $codigoMotivo);

        // Comprobantes sin valor comercial: no admiten notas monetarias de dirimencia.
        if ($esMonetaria && (float) $comprobante->total <= 0) {
            return ApiResponse::error('No se pueden emitir notas monetarias sobre un comprobante sin valor comercial.');
        }

        $monto = $esMonetaria ? round((float) ($payload['monto'] ?? 0), 2) : 0.0;
        if ($esMonetaria && $monto <= 0) {
            return ApiResponse::error('El monto de la nota debe ser mayor a 0.');
        }

        // Exclusión mutua solo entre notas monetarias (dirimencia) de crédito y débito.
        if ($esMonetaria) {
            $tipoContrario = $tipo === TipoNotaComprobante::Credito
                ? TipoNotaComprobante::Debito
                : TipoNotaComprobante::Credito;

            if (ComprobanteNotaData::existe_nota_vigente_de_tipo($idComprobante, $tipoContrario->value)) {
                return ApiResponse::error(
                    "El comprobante ya tiene una {$tipoContrario->descripcion()} vigente. "
                    .'No se pueden registrar notas de crédito y de débito de dirimencia en el mismo comprobante.'
                );
            }
        }

        $fechaEmision = (string) ($payload['fecha_emision'] ?? '');
        $fechaComprobante = $comprobante->fecha_emision instanceof DateTimeInterface
            ? $comprobante->fecha_emision->format('Y-m-d')
            : substr((string) $comprobante->fecha_emision, 0, 10);
        if ($fechaEmision < $fechaComprobante) {
            return ApiResponse::error('La fecha de emisión de la nota no puede ser anterior a la del comprobante.');
        }

        $codigoNota = trim((string) ($payload['codigo_nota'] ?? ''));
        if ($codigoNota !== '' && ComprobanteNotaData::existe_codigo_nota($idComprobante, $codigoNota)) {
            return ApiResponse::error("Ya existe una nota con el código '{$codigoNota}' en este comprobante.");
        }

        if ($esMonetaria) {
            $montoNeto = (float) $comprobante->monto_neto;
            $deltaActual = ComprobanteNotaData::sumar_delta_neto($idComprobante);
            $montoNetoFinal = round($montoNeto + $deltaActual + ($signo * $monto), 2);

            if ($montoNetoFinal < 0) {
                return ApiResponse::error('El monto de la nota excede el monto neto del comprobante.');
            }
        }

        // Datos opcionales de refacturación para NC "Anulación de la operación"
        $datosRefacturacion = [];
        if ($esNcAnulacion) {
            if (! empty($payload['serie'])) {
                $datosRefacturacion['serie'] = $payload['serie'];
            }
            if (! empty($payload['numero'])) {
                $datosRefacturacion['numero'] = $payload['numero'];
            }
            if (! empty($payload['fecha_emision_comprobante'])) {
                $datosRefacturacion['fecha_emision'] = $payload['fecha_emision_comprobante'];
            }
            if (isset($payload['tipo_cambio_venta']) && $payload['tipo_cambio_venta'] !== null && $payload['tipo_cambio_venta'] !== '') {
                $datosRefacturacion['tipo_cambio_venta'] = $payload['tipo_cambio_venta'];
            }
        }
        $esRefacturacion = $esNcAnulacion && ! empty($datosRefacturacion);

        // --- ESCRITURAS (dentro de la transacción) ---
        DB::beginTransaction();
        try {
            $documentosGuardados = ! empty($archivosEvidencia)
                ? ArchivoHelper::guardarArchivos('notas-comprobantes', $archivosEvidencia)
                : [];

            $dirimenciaAsignada = false;
            $correlativoDirimencia = null;
            $pagosAnulados = 0;
            $notasPreviasAnuladas = 0;

            if ($esNcAnulacion && ! $esRefacturacion) {
                // Anulación total de la operación: anular pagos y notas previas,
                // luego insertar la NC de anulación (queda visible como sustento).
                $motivoAnulacion = $codigoNota !== ''
                    ? "Anulación por Nota de Crédito {$codigoNota}"
                    : 'Anulación por Nota de Crédito (Anulación de la operación)';

                $pagosAnulados = ContabilidadCompraData::anular_pagos_del_comprobante($idComprobante, $idEmpleado, $motivoAnulacion);
                $notasPreviasAnuladas = ComprobanteNotaData::anular_notas_del_comprobante($idComprobante, $idEmpleado, $motivoAnulacion);

                $idNota = ComprobanteNotaData::insertar_nota([
                    'id_comprobante_compra' => $idComprobante,
                    'id_empleado_registro' => $idEmpleado,
                    'tipo' => $tipo->value,
                    'fecha_emision' => $fechaEmision,
                    'codigo_nota' => $codigoNota !== '' ? $codigoNota : null,
                    'motivo' => $codigoMotivo,
                    'monto' => 0,
                    'documentos' => ! empty($documentosGuardados) ? json_encode(array_values($documentosGuardados)) : null,
                ]);

                $logActual = ContabilidadCompraData::parse_json_array($comprobante->cambios_log ?? null);
                $logActual[] = RES_CambiosLog::crear($idEmpleado, $motivoAnulacion, [
                    [
                        'campo_bd' => 'estado',
                        'campo' => 'Estado',
                        'valor_anterior' => $estadoActual,
                        'valor_nuevo' => EstadoComprobanteCompra::Anulado->value,
                    ],
                ]);

                ContabilidadCompraData::anular_comprobante(
                    $idComprobante,
                    $idEmpleado,
                    $motivoAnulacion,
                    EstadoComprobanteCompra::Anulado,
                    $logActual
                );

                $mensaje = "Nota de Crédito registrada y comprobante anulado. {$pagosAnulados} pago(s) y {$notasPreviasAnuladas} nota(s) previa(s) anulados.";
            } else {
                $idNota = ComprobanteNotaData::insertar_nota([
                    'id_comprobante_compra' => $idComprobante,
                    'id_empleado_registro' => $idEmpleado,
                    'tipo' => $tipo->value,
                    'fecha_emision' => $fechaEmision,
                    'codigo_nota' => $codigoNota !== '' ? $codigoNota : null,
                    'motivo' => $codigoMotivo,
                    'monto' => $monto,
                    'documentos' => ! empty($documentosGuardados) ? json_encode(array_values($documentosGuardados)) : null,
                ]);

                if ($esRefacturacion) {
                    $actualizacion = ContabilidadCompraService::preparar_actualizacion_comprobante($comprobante, $datosRefacturacion);
                    $campos = $actualizacion['campos'];
                    $cambios = $actualizacion['cambios'];

                    if (! empty($cambios)) {
                        $motivoLog = isset($payload['motivo_refacturacion']) && trim((string) $payload['motivo_refacturacion']) !== ''
                            ? trim((string) $payload['motivo_refacturacion'])
                            : ($codigoNota !== ''
                                ? "Refacturación por Nota de Crédito {$codigoNota}"
                                : 'Refacturación por Nota de Crédito');

                        $logActual = ContabilidadCompraData::parse_json_array($comprobante->cambios_log ?? null);
                        $logActual[] = RES_CambiosLog::crear($idEmpleado, $motivoLog, $cambios);
                        $campos['cambios_log'] = json_encode(array_values($logActual));

                        ContabilidadCompraData::actualizar_comprobante($idComprobante, $campos);

                        $comprobante->refresh();
                        $nuevoEstado = ContabilidadCompraService::resolver_estado_por_pagos($comprobante);
                        if ($nuevoEstado !== null) {
                            ContabilidadCompraData::actualizar_estado($idComprobante, $nuevoEstado);
                        }
                    }

                    $mensaje = ! empty($cambios)
                        ? 'Nota de Crédito registrada y comprobante refacturado correctamente.'
                        : 'Nota de Crédito registrada (sin cambios en los datos del comprobante).';
                } elseif ($esNcDatos) {
                    $mensaje = 'Nota de Crédito por modificación de datos registrada correctamente (sin alteración de montos).';
                } else {
                    // Nota monetaria de dirimencia (NC por monto o ND aumento/descuento)
                    ComprobanteNotaData::recalcular_montos_finales($idComprobante);

                    if (ComprobanteNotaData::contar_notas_vigentes($idComprobante) === 1) {
                        $dirimenciaAsignada = self::asignar_dirimencia((int) $comprobante->id_valorizacion_compra);
                        $valorizacion = ComprobanteNotaData::get_valorizacion_de_comprobante($idComprobante);
                        $correlativoDirimencia = $valorizacion?->correlativo_dirimencia;
                    }

                    $comprobante->refresh();
                    $nuevoEstado = ContabilidadCompraService::resolver_estado_por_pagos($comprobante);
                    if ($nuevoEstado !== null) {
                        ContabilidadCompraData::actualizar_estado($idComprobante, $nuevoEstado);
                    }

                    $mensaje = $dirimenciaAsignada
                        ? "Nota de {$tipo->descripcion()} registrada. La valorización {$correlativoDirimencia} quedó en dirimencia."
                        : "Nota de {$tipo->descripcion()} registrada correctamente.";
                }
            }

            DB::commit();

            $detalle = ContabilidadCompraData::get_comprobante_by_id($idComprobante);
            $notas = ComprobanteNotaData::get_notas_by_comprobante($idComprobante);

            return ApiResponse::success([
                'nota' => collect($notas)->firstWhere('id', $idNota),
                'comprobante' => $detalle,
            ], $mensaje);
        } catch (Exception $e) {
            DB::rollBack();

            return ApiResponse::error('Error al registrar la nota: '.$e->getMessage());
        }
    }

    /**
     * Anular una nota de crédito o débito.
     *
     * La anulación recalcula el snapshot de montos ajustados. El correlativo de
     * dirimencia NO se revierte: un correlativo ya emitido es un documento.
     *
     * @param  array<string,mixed>  $payload
     */
    public static function anular_nota(int $idNota, array $payload): array
    {
        // --- VALIDACIONES (fuera de la transacción) ---
        $nota = ComprobanteNota::find($idNota);
        if (! $nota) {
            return ApiResponse::error("Nota con ID {$idNota} no encontrada.");
        }

        if ($nota->es_anulado) {
            return ApiResponse::error('La nota ya se encuentra anulada.');
        }

        $motivo = trim((string) ($payload['motivo'] ?? ''));
        if ($motivo === '') {
            return ApiResponse::error('El motivo de anulación es obligatorio.');
        }

        $idEmpleadoAnulacion = (int) ($payload['id_empleado_anulacion'] ?? 0);
        if (! $idEmpleadoAnulacion) {
            return ApiResponse::error('No se pudo identificar el empleado autenticado.');
        }

        $idComprobante = (int) $nota->id_comprobante_compra;

        // --- ESCRITURAS (dentro de la transacción) ---
        DB::beginTransaction();
        try {
            ComprobanteNotaData::anular_nota($idNota, $idEmpleadoAnulacion, $motivo);
            ComprobanteNotaData::recalcular_montos_finales($idComprobante);

            $comprobante = ComprobanteCompra::find($idComprobante);
            if ($comprobante) {
                $nuevoEstado = ContabilidadCompraService::resolver_estado_por_pagos($comprobante);
                if ($nuevoEstado !== null) {
                    ContabilidadCompraData::actualizar_estado($idComprobante, $nuevoEstado);
                }
            }

            DB::commit();

            return ApiResponse::success(
                [
                    'nota' => ComprobanteNota::find($idNota),
                    'comprobante' => ContabilidadCompraData::get_comprobante_by_id($idComprobante),
                ],
                'Nota anulada correctamente. Se recalcularon los montos ajustados del comprobante.'
            );
        } catch (Exception $e) {
            DB::rollBack();

            return ApiResponse::error('Error al anular la nota: '.$e->getMessage());
        }
    }

    /**
     * Asignar el correlativo de dirimencia a la valorización.
     *
     * Solo la primera nota del comprobante lo asigna: el UPDATE es condicional
     * (`con_dirimencia = 0`). No escribe en `log_cambios`.
     */
    private static function asignar_dirimencia(int $idValorizacion): bool
    {
        if (! $idValorizacion) {
            return false;
        }

        $correlativo = CorrelativoHelper::generar(
            tabla: 'valorizacion_compra',
            prefijo: 'DRD',
            filtros: [],
            longitudCeros: 5,
            reseteo: Periodo::Anual,
            columnaFecha: 'created_at',
            formatoFecha: 'y',
            prefijoPrimero: true,
            columnaNumero: 'numero_correlativo_dirimencia',
        );

        return ComprobanteNotaData::marcar_dirimencia_valorizacion(
            $idValorizacion,
            (string) $correlativo['correlativo'],
            (int) $correlativo['numero_correlativo']
        );
    }

    /**
     * Verificar que el motivo sea válido para el tipo de nota (nuevos motivos
     * descriptivos o códigos SUNAT legados).
     */
    private static function motivoValidoParaTipo(TipoNotaComprobante $tipo, string $codigo): bool
    {
        if ($codigo === '') {
            return false;
        }

        if ($tipo === TipoNotaComprobante::Credito) {
            return in_array($codigo, [
                self::MOTIVO_NC_MONTO,
                self::MOTIVO_NC_DATOS,
                self::MOTIVO_NC_ANULACION,
            ], true) || MotivoNotaCreditoComprobante::tryFrom($codigo) !== null;
        }

        return in_array($codigo, [
            self::MOTIVO_ND_AUMENTO,
            self::MOTIVO_ND_DESCUENTO,
        ], true) || MotivoNotaDebitoComprobante::tryFrom($codigo) !== null;
    }
}
