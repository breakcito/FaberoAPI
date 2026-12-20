<?php

namespace App\Modules\ContabilidadCompra\Services;

use App\Models\ComprobanteCompra;
use App\Models\PagoComprobanteCompra;
use App\Models\TipoCambio;
use App\Models\ValorizacionCompra;
use App\Modules\ContabilidadCompra\Data\ComprobanteNotaData;
use App\Modules\ContabilidadCompra\Data\ContabilidadCompraData;
use App\Shared\Enums\_Generic\EstadoBase;
use App\Shared\Enums\ContabilidadCompra\EstadoComprobanteCompra;
use App\Shared\Enums\ContabilidadCompra\TipoAprobacionComprobante;
use App\Shared\Enums\ContabilidadCompra\TipoNotaComprobante;
use App\Shared\Helpers\ArchivoHelper;
use App\Shared\Responses\_Generic\RES_CambiosLog;
use App\Shared\Responses\ApiResponse;
use BackedEnum;
use DateTimeInterface;
use Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

class ContabilidadCompraService
{
    /**
     * Listar comprobantes con filtros opcionales.
     */
    public static function listar_comprobantes(?int $idProveedor = null, ?string $estado = null, ?string $fechaInicio = null, ?string $fechaFin = null): array
    {
        $data = ContabilidadCompraData::get_comprobantes($idProveedor, $estado, $fechaInicio, $fechaFin);

        return ApiResponse::success($data, 'Comprobantes obtenidos correctamente.');
    }

    /**
     * Obtener un comprobante por su ID con sus pagos y lotes valorizados.
     */
    public static function obtener_comprobante(int $id): array
    {
        $data = ContabilidadCompraData::get_comprobante_by_id($id);
        if (! $data) {
            return ApiResponse::error("Comprobante con ID {$id} no encontrado.");
        }

        return ApiResponse::success($data, 'Comprobante obtenido correctamente.');
    }

    /**
     * Crear un comprobante calculando todos los importes derivados a partir de la valorización
     * y del tipo de cambio de la fecha_emision.
     *
     * @param  array<string,mixed>  $payload
     * @param  array<int,\Illuminate\Http\UploadedFile>  $archivosEvidencia
     */
    public static function crear_comprobante(array $payload, array $archivosEvidencia = []): array
    {
        DB::beginTransaction();
        try {
            $idValorizacion = (int) $payload['id_valorizacion_compra'];

            // 1. Validar que la valorización existe y está aprobada
            $valorizacion = ValorizacionCompra::find($idValorizacion);
            if (! $valorizacion) {
                DB::rollBack();

                return ApiResponse::error("La valorización con ID {$idValorizacion} no existe.");
            }
            if (self::estado_valor($valorizacion->estado) !== \App\Shared\Enums\ValorizacionCompra\EstadoValorizacionCompra::Aprobado->value) {
                DB::rollBack();

                return ApiResponse::error('Solo se pueden registrar comprobantes de valorizaciones aprobadas.');
            }

            // 2. Validar que no exista ya un comprobante para esta valorización
            if (ContabilidadCompraData::existe_comprobante_para_valorizacion($idValorizacion)) {
                DB::rollBack();

                return ApiResponse::error('Ya existe un comprobante activo para esta valorización.');
            }

            // 3. Resolver Tipo de Cambio por la fecha_emision.
            //    El tipo de cambio REGISTRADO es la referencia de trazabilidad
            //    (se guarda en id_tipo_cambio). El valor APLICADO al comprobante
            //    puede ser ajustado por el operador: si viene 'tipo_cambio_venta'
            //    se usa ese, si no, el valor de venta del TC registrado.
            $fechaEmision = (string) $payload['fecha_emision'];
            $tipoCambio = TipoCambio::where('fecha', $fechaEmision)
                ->where('estado', EstadoBase::Activo->value)
                ->first();

            $tipoCambioOperador = isset($payload['tipo_cambio_venta']) && $payload['tipo_cambio_venta'] !== null
                ? (float) $payload['tipo_cambio_venta']
                : null;

            if (! $tipoCambio) {
                if ($tipoCambioOperador === null || $tipoCambioOperador <= 0) {
                    DB::rollBack();

                    return ApiResponse::error(
                        "No existe un tipo de cambio registrado para la fecha {$fechaEmision}. ".
                        'Registre primero el tipo de cambio de esa jornada.'
                    );
                }

                // Sin TC registrado solo se acepta el valor ingresado a mano por el operador.
                $idTipoCambio = null;
                $valorVenta = $tipoCambioOperador;
            } else {
                $idTipoCambio = (int) $tipoCambio->id;
                $valorVenta = $tipoCambioOperador !== null
                    ? $tipoCambioOperador
                    : (float) $tipoCambio->valor_venta;
            }

            if ($valorVenta <= 0) {
                DB::rollBack();

                return ApiResponse::error('El tipo de cambio de venta debe ser mayor a 0.');
            }

            // 4. Calcular importes derivados
            $rawIgv = isset($payload['porcentaje_igv']) && $payload['porcentaje_igv'] !== null
                ? (float) $payload['porcentaje_igv']
                : (float) ($valorizacion->porcentaje_igv ?? 18);
            $porcentajeIgv = $rawIgv > 1.0 ? ($rawIgv / 100.0) : $rawIgv;

            $rawDetraccion = isset($payload['porcentaje_detraccion']) && $payload['porcentaje_detraccion'] !== null
                ? (float) $payload['porcentaje_detraccion']
                : (float) ($valorizacion->porcentaje_detraccion ?? 10);
            $porcentajeDetraccion = $rawDetraccion > 1.0 ? ($rawDetraccion / 100.0) : $rawDetraccion;

            $importes = ContabilidadCompraData::calcular_importes(
                $idValorizacion,
                $valorVenta,
                $porcentajeIgv,
                $porcentajeDetraccion
            );

            // 5. Persistir evidencias (si las hay)
            $evidenciasGuardadas = ! empty($archivosEvidencia)
                ? ArchivoHelper::guardarArchivos('comprobantes', $archivosEvidencia)
                : [];

            // 6. Insertar comprobante
            $aprobacionesIniciales = ContabilidadCompraData::build_aprobaciones_iniciales();

            $idEmpleadoRegistro = (int) $payload['id_empleado_registro'];

            $campos = [
                'id_valorizacion_compra' => $idValorizacion,
                'id_tipo_cambio' => $idTipoCambio,
                'id_empleado_registro' => $idEmpleadoRegistro,
                'serie' => strtoupper(trim((string) $payload['serie'])),
                'numero' => trim((string) $payload['numero']),
                'fecha_emision' => $fechaEmision,
                'evidencias' => ! empty($evidenciasGuardadas) ? json_encode(array_values($evidenciasGuardadas)) : null,
                'tipo_cambio_venta' => $valorVenta,
                'porcentaje_igv' => $porcentajeIgv,
                'porcentaje_detraccion' => $porcentajeDetraccion,
                'es_al_contado' => ! empty($payload['es_al_contado']),
                'es_al_credito' => ! empty($payload['es_al_credito']),
                'plazo_credito' => $payload['plazo_credito'] ?? null,
                'plazo_credito_periodo' => $payload['plazo_credito_periodo'] ?? null,
                'total_cuotas' => $payload['total_cuotas'] ?? null,
                'metodo_pago' => $payload['metodo_pago'] ?? 'Transferencia',
            ] + $importes;

            $esSinValorComercial = ($importes['total'] <= 0.0001);
            $estadoInicial = $esSinValorComercial
                ? EstadoComprobanteCompra::Pagado
                : EstadoComprobanteCompra::EnEspera;

            $idComprobante = ContabilidadCompraData::crear_comprobante($campos, $aprobacionesIniciales, $estadoInicial);

            DB::commit();

            $detalle = ContabilidadCompraData::get_comprobante_by_id($idComprobante);

            $mensajeExito = $esSinValorComercial
                ? 'Comprobante creado correctamente en estado Pagado (sin valor comercial).'
                : 'Comprobante creado correctamente en estado En Espera.';

            return ApiResponse::success($detalle, $mensajeExito);
        } catch (Exception $e) {
            DB::rollBack();

            return ApiResponse::error('Error al crear comprobante: '.$e->getMessage());
        }
    }

    /**
     * Editar datos básicos de un comprobante de compra (serie, número, fecha_emision,
     * tipo_cambio_venta) mientras no esté Anulado.
     *
     * Regla clave de TC: si cambia `tipo_cambio_venta`, SOLO se recalculan
     * `monto_detraccion_soles` y `monto_detraccion_soles_final`. No se alteran
     * `valor_venta`, `monto_igv`, `total`, `monto_detraccion` ni `monto_neto` (USD).
     *
     * @param  array<string,mixed>  $payload
     */
    public static function editar_comprobante(int $id, array $payload): array
    {
        $comprobante = ComprobanteCompra::find($id);
        if (! $comprobante) {
            return ApiResponse::error("Comprobante con ID {$id} no encontrado.");
        }

        if (self::estado_valor($comprobante->estado) === EstadoComprobanteCompra::Anulado->value) {
            return ApiResponse::error('No se puede editar un comprobante anulado.');
        }

        $idEmpleado = (int) ($payload['id_empleado'] ?? 0);
        if (! $idEmpleado) {
            return ApiResponse::error('No se pudo identificar el empleado autenticado.');
        }

        $motivo = isset($payload['motivo']) && trim((string) $payload['motivo']) !== ''
            ? trim((string) $payload['motivo'])
            : 'Edición de comprobante de compra';

        $resultado = self::preparar_actualizacion_comprobante($comprobante, $payload);
        $campos = $resultado['campos'];
        $cambios = $resultado['cambios'];

        if (empty($cambios)) {
            return ApiResponse::error('No se detectaron cambios para actualizar.');
        }

        DB::beginTransaction();
        try {
            $logActual = ContabilidadCompraData::parse_json_array($comprobante->cambios_log ?? null);
            $logActual[] = RES_CambiosLog::crear($idEmpleado, $motivo, $cambios);
            $campos['cambios_log'] = json_encode(array_values($logActual));

            ContabilidadCompraData::actualizar_comprobante($id, $campos);

            $comprobante->refresh();
            $nuevoEstado = self::resolver_estado_por_pagos($comprobante);
            if ($nuevoEstado !== null) {
                ContabilidadCompraData::actualizar_estado($id, $nuevoEstado);
            }

            DB::commit();

            return ApiResponse::success(
                ContabilidadCompraData::get_comprobante_by_id($id),
                'Comprobante actualizado correctamente.'
            );
        } catch (Exception $e) {
            DB::rollBack();

            return ApiResponse::error('Error al editar comprobante: '.$e->getMessage());
        }
    }

    /**
     * Construye el diff de campos editables de un comprobante aplicando la regla
     * de TC (solo recalcula detracción en soles; nunca modifica montos en USD).
     * Reutilizado por `editar_comprobante` y refacturación por Nota de Crédito.
     *
     * @param  array<string,mixed>  $payload
     * @return array{campos: array<string,mixed>, cambios: array<int, array{campo_bd: string, campo: string, valor_anterior: mixed, valor_nuevo: mixed}>}
     */
    public static function preparar_actualizacion_comprobante(ComprobanteCompra $comprobante, array $payload): array
    {
        $campos = [];
        $cambios = [];

        if (array_key_exists('serie', $payload) && $payload['serie'] !== null && trim((string) $payload['serie']) !== '') {
            $nuevaSerie = strtoupper(trim((string) $payload['serie']));
            $serieActual = (string) $comprobante->serie;
            if ($nuevaSerie !== $serieActual) {
                $campos['serie'] = $nuevaSerie;
                $cambios[] = [
                    'campo_bd' => 'serie',
                    'campo' => 'Serie',
                    'valor_anterior' => $serieActual,
                    'valor_nuevo' => $nuevaSerie,
                ];
            }
        }

        if (array_key_exists('numero', $payload) && $payload['numero'] !== null && trim((string) $payload['numero']) !== '') {
            $nuevoNumero = trim((string) $payload['numero']);
            $numeroActual = (string) $comprobante->numero;
            if ($nuevoNumero !== $numeroActual) {
                $campos['numero'] = $nuevoNumero;
                $cambios[] = [
                    'campo_bd' => 'numero',
                    'campo' => 'Número',
                    'valor_anterior' => $numeroActual,
                    'valor_nuevo' => $nuevoNumero,
                ];
            }
        }

        if (array_key_exists('fecha_emision', $payload) && $payload['fecha_emision'] !== null && trim((string) $payload['fecha_emision']) !== '') {
            $nuevaFecha = substr(trim((string) $payload['fecha_emision']), 0, 10);
            $fechaActual = $comprobante->fecha_emision instanceof DateTimeInterface
                ? $comprobante->fecha_emision->format('Y-m-d')
                : substr((string) $comprobante->fecha_emision, 0, 10);
            if ($nuevaFecha !== $fechaActual) {
                $campos['fecha_emision'] = $nuevaFecha;
                $cambios[] = [
                    'campo_bd' => 'fecha_emision',
                    'campo' => 'Fecha de emisión',
                    'valor_anterior' => $fechaActual,
                    'valor_nuevo' => $nuevaFecha,
                ];
            }
        }

        if (array_key_exists('tipo_cambio_venta', $payload) && $payload['tipo_cambio_venta'] !== null && $payload['tipo_cambio_venta'] !== '') {
            $nuevoTc = round((float) $payload['tipo_cambio_venta'], 6);
            $tcActual = round((float) $comprobante->tipo_cambio_venta, 6);
            if ($nuevoTc > 0 && abs($nuevoTc - $tcActual) > 0.000001) {
                $montoDetraccionUsd = (float) $comprobante->monto_detraccion;
                $detraccionSolesActual = (float) $comprobante->monto_detraccion_soles;
                $nuevaDetraccionSoles = round($montoDetraccionUsd * $nuevoTc, 2);

                $montoNeto = (float) $comprobante->monto_neto;
                $montoNetoFinal = (float) $comprobante->monto_neto_final;
                $detraccionSolesFinalActual = (float) $comprobante->monto_detraccion_soles_final;
                $nuevaDetraccionSolesFinal = $montoNeto > 0
                    ? max(0.0, round($nuevaDetraccionSoles * ($montoNetoFinal / $montoNeto), 2))
                    : 0.0;

                $campos['tipo_cambio_venta'] = $nuevoTc;
                $campos['monto_detraccion_soles'] = $nuevaDetraccionSoles;
                $campos['monto_detraccion_soles_final'] = $nuevaDetraccionSolesFinal;

                $cambios[] = [
                    'campo_bd' => 'tipo_cambio_venta',
                    'campo' => 'Tipo de cambio venta',
                    'valor_anterior' => $tcActual,
                    'valor_nuevo' => $nuevoTc,
                ];

                if (abs($nuevaDetraccionSoles - $detraccionSolesActual) > 0.001) {
                    $cambios[] = [
                        'campo_bd' => 'monto_detraccion_soles',
                        'campo' => 'Detracción (S/)',
                        'valor_anterior' => round($detraccionSolesActual, 2),
                        'valor_nuevo' => $nuevaDetraccionSoles,
                    ];
                }

                if (abs($nuevaDetraccionSolesFinal - $detraccionSolesFinalActual) > 0.001) {
                    $cambios[] = [
                        'campo_bd' => 'monto_detraccion_soles_final',
                        'campo' => 'Detracción final (S/)',
                        'valor_anterior' => round($detraccionSolesFinalActual, 2),
                        'valor_nuevo' => $nuevaDetraccionSolesFinal,
                    ];
                }
            }
        }

        return [
            'campos' => $campos,
            'cambios' => $cambios,
        ];
    }

    /**
     * Gestionar las evidencias de un comprobante de compra: agregar archivos
     * nuevos y/o eliminar los que ya estaban adjuntos.
     *
     * Solo se borra del disco lo que efectivamente estaba en la lista de
     * evidencias del comprobante: nunca se aceptan rutas arbitrarias.
     *
     * @param  array<int,\Illuminate\Http\UploadedFile>  $archivosNuevos
     * @param  array<int,string>  $pathsEliminar  path_relativo de las evidencias a quitar
     */
    public static function gestionar_evidencias(int $id, array $archivosNuevos = [], array $pathsEliminar = []): array
    {
        $comprobante = ComprobanteCompra::find($id);
        if (! $comprobante) {
            return ApiResponse::error("Comprobante con ID {$id} no encontrado.");
        }

        $evidenciasActuales = ContabilidadCompraData::parse_json_array($comprobante->evidencias ?? null);

        $pathsEliminar = array_values(array_unique(array_filter(
            array_map(static fn ($path): string => is_string($path) ? trim($path) : '', $pathsEliminar),
            static fn (string $path): bool => $path !== ''
        )));

        $nuevosGuardados = [];
        if (! empty($archivosNuevos)) {
            $nuevosGuardados = ArchivoHelper::guardarArchivos('comprobantes', $archivosNuevos);
        }

        $pathsEliminados = [];

        DB::beginTransaction();
        try {
            $restantes = [];

            foreach ($evidenciasActuales as $evidencia) {
                $pathRelativo = is_array($evidencia) ? (string) ($evidencia['path_relativo'] ?? '') : '';

                if ($pathRelativo !== '' && in_array($pathRelativo, $pathsEliminar, true)) {
                    $pathsEliminados[] = $pathRelativo;

                    continue;
                }

                $restantes[] = $evidencia;
            }

            $comprobante->evidencias = json_encode(array_values(array_merge($restantes, $nuevosGuardados)));
            $comprobante->save();

            DB::commit();
        } catch (Exception $e) {
            DB::rollBack();

            // Los archivos nuevos quedaron huérfanos en el disco: se limpian.
            foreach ($nuevosGuardados as $evidencia) {
                $pathRelativo = (string) ($evidencia['path_relativo'] ?? '');
                if ($pathRelativo === '') {
                    continue;
                }
                try {
                    Storage::disk('public')->delete($pathRelativo);
                } catch (Throwable) {
                    // El archivo huérfano ya no está en el disco: nada que limpiar.
                }
            }

            return ApiResponse::error('Error al actualizar las evidencias del comprobante: '.$e->getMessage());
        }

        // El borrado físico se hace tras el commit: si la transacción falló, el
        // comprobante sigue apuntando a los archivos originales.
        foreach ($pathsEliminados as $pathRelativo) {
            try {
                Storage::disk('public')->delete($pathRelativo);
            } catch (Throwable) {
                // El archivo puede haber sido borrado antes: se ignora.
            }
        }

        return ApiResponse::success(
            ContabilidadCompraData::get_comprobante_by_id($id),
            'Evidencias actualizadas correctamente.'
        );
    }

    /**
     * Otorgar una aprobación (idempotente). Recalcula el estado del comprobante.
     *
     * @param  array<string,mixed>  $payload  Contiene: 'tipo' (Contabilidad|Comercial|Gerencia)
     */
    public static function aprobar_comprobante(int $id, array $payload): array
    {
        DB::beginTransaction();
        try {
            $comprobante = ComprobanteCompra::find($id);
            if (! $comprobante) {
                return ApiResponse::error("Comprobante con ID {$id} no encontrado.");
            }

            if (self::estado_valor($comprobante->estado) === EstadoComprobanteCompra::Anulado->value) {
                return ApiResponse::error('El comprobante está anulado.');
            }

            $tipoStr = (string) ($payload['tipo'] ?? '');
            $tipoEnum = TipoAprobacionComprobante::tryFrom($tipoStr);
            if (! $tipoEnum) {
                return ApiResponse::error('Tipo de aprobación inválido. Use Comercial, Contabilidad o Gerencia.');
            }

            $idEmpleado = (int) ($payload['id_empleado'] ?? 0);
            if (! $idEmpleado) {
                return ApiResponse::error('No se pudo identificar el empleado autenticado.');
            }

            $targetTipos = ($tipoEnum === TipoAprobacionComprobante::Gerencia || $tipoEnum === TipoAprobacionComprobante::Documentaria)
                ? [TipoAprobacionComprobante::Gerencia->value, TipoAprobacionComprobante::Documentaria->value]
                : [$tipoEnum->value];

            $aprobaciones = ContabilidadCompraData::parse_json_array($comprobante->aprobaciones ?? null);
            $encontrado = false;
            foreach ($aprobaciones as $idx => $ap) {
                if (in_array($ap['tipo'] ?? '', $targetTipos, true)) {
                    if (($ap['esta_aprobado'] ?? false) === true) {
                        DB::commit();

                        return ApiResponse::success(
                            ContabilidadCompraData::get_comprobante_by_id($id),
                            'La aprobación ya estaba registrada.'
                        );
                    }
                    $aprobaciones[$idx]['esta_aprobado'] = true;
                    $aprobaciones[$idx]['id_empleado'] = $idEmpleado;
                    $aprobaciones[$idx]['created_at'] = now()->toDateTimeString();
                    $encontrado = true;
                    break;
                }
            }

            if (! $encontrado) {
                return ApiResponse::error('No se encontró la aprobación solicitada en el comprobante.');
            }

            // Recalcular estado del comprobante en función de las aprobaciones
            $nuevoEstado = self::resolver_estado_por_aprobaciones($comprobante, $aprobaciones);

            ContabilidadCompraData::actualizar_aprobaciones($id, $aprobaciones, $nuevoEstado);

            DB::commit();

            return ApiResponse::success(
                ContabilidadCompraData::get_comprobante_by_id($id),
                "Aprobación de {$tipoEnum->value} registrada correctamente."
            );
        } catch (Exception $e) {
            DB::rollBack();

            return ApiResponse::error('Error al aprobar comprobante: '.$e->getMessage());
        }
    }

    /**
     * Anular un comprobante (cascada: anula también sus pagos y notas vigentes).
     * Opcionalmente registra la Nota de Crédito de anulación en `comprobante_nota`
     * dentro de la misma transacción.
     *
     * @param  array<string,mixed>  $payload  Contiene: 'motivo', 'id_empleado_anulacion' y opcionales 'codigo_nota', 'fecha_emision_nota'
     * @param  array<int,\Illuminate\Http\UploadedFile>  $archivosNota
     */
    public static function anular_comprobante(int $id, array $payload, array $archivosNota = []): array
    {
        $comprobante = ComprobanteCompra::find($id);
        if (! $comprobante) {
            return ApiResponse::error("Comprobante con ID {$id} no encontrado.");
        }

        $estadoActual = self::estado_valor($comprobante->estado);
        if ($estadoActual === EstadoComprobanteCompra::Anulado->value) {
            return ApiResponse::error('El comprobante ya se encuentra anulado.');
        }

        $motivo = trim((string) ($payload['motivo'] ?? ''));
        if ($motivo === '') {
            return ApiResponse::error('El motivo de anulación es obligatorio.');
        }

        $idEmpleadoAnulacion = (int) ($payload['id_empleado_anulacion'] ?? 0);
        if (! $idEmpleadoAnulacion) {
            return ApiResponse::error('No se pudo identificar el empleado autenticado.');
        }

        $codigoNota = trim((string) ($payload['codigo_nota'] ?? ''));
        $fechaEmisionNota = trim((string) ($payload['fecha_emision_nota'] ?? ''));
        $registrarNotaAnulacion = $codigoNota !== '' || $fechaEmisionNota !== '' || ! empty($archivosNota);

        if ($codigoNota !== '' && ComprobanteNotaData::existe_codigo_nota($id, $codigoNota)) {
            return ApiResponse::error("Ya existe una nota con el código '{$codigoNota}' en este comprobante.");
        }

        DB::beginTransaction();
        try {
            $pagosAnulados = ContabilidadCompraData::anular_pagos_del_comprobante($id, $idEmpleadoAnulacion, $motivo);

            // Cascada: las notas de crédito/débito vigentes previas del comprobante también se anulan
            $notasAnuladas = ComprobanteNotaData::anular_notas_del_comprobante($id, $idEmpleadoAnulacion, $motivo);

            $notaAnulacionId = null;
            if ($registrarNotaAnulacion) {
                $docsGuardados = ! empty($archivosNota)
                    ? ArchivoHelper::guardarArchivos('notas-comprobantes', $archivosNota)
                    : [];

                $notaAnulacionId = ComprobanteNotaData::insertar_nota([
                    'id_comprobante_compra' => $id,
                    'id_empleado_registro' => $idEmpleadoAnulacion,
                    'tipo' => TipoNotaComprobante::Credito->value,
                    'fecha_emision' => $fechaEmisionNota !== '' ? $fechaEmisionNota : now()->format('Y-m-d'),
                    'codigo_nota' => $codigoNota !== '' ? $codigoNota : null,
                    'motivo' => 'Anulación de la operación',
                    'monto' => 0,
                    'documentos' => ! empty($docsGuardados) ? json_encode(array_values($docsGuardados)) : null,
                ]);
            }

            $logActual = ContabilidadCompraData::parse_json_array($comprobante->cambios_log ?? null);
            $logActual[] = RES_CambiosLog::crear($idEmpleadoAnulacion, $motivo, [
                [
                    'campo_bd' => 'estado',
                    'campo' => 'Estado',
                    'valor_anterior' => $estadoActual,
                    'valor_nuevo' => EstadoComprobanteCompra::Anulado->value,
                ],
            ]);

            ContabilidadCompraData::anular_comprobante(
                $id,
                $idEmpleadoAnulacion,
                $motivo,
                EstadoComprobanteCompra::Anulado,
                $logActual
            );

            DB::commit();

            $detalle = ContabilidadCompraData::get_comprobante_by_id($id);
            $detalle->pagos_anulados_en_cascada = $pagosAnulados;
            $detalle->notas_anuladas_en_cascada = $notasAnuladas;
            $detalle->nota_anulacion_id = $notaAnulacionId;

            $mensaje = $notaAnulacionId !== null
                ? "Comprobante anulado con nota de crédito de anulación registrada. {$pagosAnulados} pago(s) y {$notasAnuladas} nota(s) previa(s) anulados."
                : "Comprobante anulado. {$pagosAnulados} pago(s) y {$notasAnuladas} nota(s) asociado(s) también fueron anulados.";

            return ApiResponse::success($detalle, $mensaje);
        } catch (Exception $e) {
            DB::rollBack();

            return ApiResponse::error('Error al anular comprobante: '.$e->getMessage());
        }
    }

    /**
     * Registrar un pago sobre un comprobante. Valida que las 3 aprobaciones estén dadas.
     *
     * @param  array<string,mixed>  $payload
     * @param  array<int,\Illuminate\Http\UploadedFile>  $archivosEvidencia
     */
    public static function registrar_pago(int $idComprobante, array $payload, array $archivosEvidencia = []): array
    {
        DB::beginTransaction();
        try {
            $comprobante = ComprobanteCompra::find($idComprobante);
            if (! $comprobante) {
                return ApiResponse::error("Comprobante con ID {$idComprobante} no encontrado.");
            }

            if (self::estado_valor($comprobante->estado) === EstadoComprobanteCompra::Anulado->value) {
                return ApiResponse::error('No se pueden registrar pagos sobre un comprobante anulado.');
            }

            $todasAprobadas = collect(ContabilidadCompraData::parse_json_array($comprobante->aprobaciones ?? null))->every(fn ($a) => ($a['esta_aprobado'] ?? false) === true);
            if (! $todasAprobadas) {
                return ApiResponse::error('Debe completar las 3 aprobaciones antes de registrar pagos.');
            }

            $esParaDetraccion = (bool) ($payload['es_para_detraccion'] ?? false);
            $montoPagado = (float) ($payload['monto_pagado'] ?? 0);

            // Validar saldo pendiente (monto efectivo: con notas de crédito/débito
            // vigentes rige el snapshot ajustado, no el monto real del comprobante)
            $saldo = $esParaDetraccion
                ? round(ContabilidadCompraData::monto_detraccion_soles_efectivo($comprobante) - (float) $comprobante->avance_pago_detraccion, 2)
                : round(ContabilidadCompraData::monto_neto_efectivo($comprobante) - (float) $comprobante->avance_pago_neto, 2);

            if ($montoPagado <= 0) {
                return ApiResponse::error('El monto pagado debe ser mayor a 0.');
            }

            if ($montoPagado > $saldo + 0.0001) {
                return ApiResponse::error("El monto del pago ({$montoPagado}) excede el saldo pendiente ({$saldo}).");
            }

            $evidenciasGuardadas = ! empty($archivosEvidencia)
                ? ArchivoHelper::guardarArchivos('pagos-comprobantes', $archivosEvidencia)
                : [];

            $medioPago = ContabilidadCompraData::parse_medio_pago((string) ($payload['medio_pago'] ?? 'Transferencia'))
                ?? \App\Shared\Enums\ContabilidadCompra\MedioPagoComprobante::Transferencia;

            $idEmpleadoRegistro = (int) ($payload['id_empleado_registro'] ?? 0);
            $fechaHoraPago = $payload['fecha_hora_pago'] ?? now()->toDateTimeString();

            $idPago = PagoComprobanteCompra::insertGetId([
                'id_comprobante_compra' => $idComprobante,
                'id_cuenta_bancaria_empresa' => isset($payload['id_cuenta_bancaria_empresa']) ? (int) $payload['id_cuenta_bancaria_empresa'] : null,
                'id_cuenta_bancaria_proveedor' => isset($payload['id_cuenta_bancaria_proveedor']) ? (int) $payload['id_cuenta_bancaria_proveedor'] : null,
                'id_empleado_registro' => $idEmpleadoRegistro,
                'id_empleado_anulacion' => null,
                'es_para_detraccion' => $esParaDetraccion,
                'medio_pago' => $medioPago->value,
                'monto_pagado' => round($montoPagado, 2),
                'fecha_hora_pago' => $fechaHoraPago,
                'numero_operacion' => $payload['numero_operacion'] ?? null,
                'observacion' => $payload['observacion'] ?? null,
                'evidencias' => ! empty($evidenciasGuardadas) ? json_encode(array_values($evidenciasGuardadas)) : null,
                'fecha_hora_anulacion' => null,
                'motivo_anulacion' => null,
                'evidencias_anulacion' => null,
                'es_anulado' => false,
                'created_at' => now(),
            ]);

            // Actualizar avance_pago_*
            if ($esParaDetraccion) {
                $comprobante->avance_pago_detraccion = round((float) $comprobante->avance_pago_detraccion + $montoPagado, 2);
            } else {
                $comprobante->avance_pago_neto = round((float) $comprobante->avance_pago_neto + $montoPagado, 2);
            }

            // Verificar si ya quedó completamente pagado (transición a Pagado)
            $nuevoEstado = self::resolver_estado_por_pagos($comprobante);
            if ($nuevoEstado !== null) {
                $comprobante->estado = $nuevoEstado->value;
            }
            $comprobante->save();

            DB::commit();

            $detallePago = ContabilidadCompraData::get_pago_by_id($idPago);

            return ApiResponse::success($detallePago, 'Pago registrado correctamente.');
        } catch (Exception $e) {
            DB::rollBack();

            return ApiResponse::error('Error al registrar pago: '.$e->getMessage());
        }
    }

    /**
     * Anular un pago (revierte el avance_pago_ y posiblemente el estado del comprobante).
     *
     * @param  array<string,mixed>  $payload  Contiene: 'motivo', 'evidencias_anulacion' opcional
     * @param  array<int,\Illuminate\Http\UploadedFile>  $archivosEvidencia
     */
    public static function anular_pago(int $idPago, array $payload, array $archivosEvidencia = []): array
    {
        DB::beginTransaction();
        try {
            $pago = PagoComprobanteCompra::find($idPago);
            if (! $pago) {
                return ApiResponse::error("Pago con ID {$idPago} no encontrado.");
            }
            if ($pago->es_anulado) {
                return ApiResponse::error('El pago ya se encuentra anulado.');
            }

            $motivo = trim((string) ($payload['motivo'] ?? ''));
            if ($motivo === '') {
                return ApiResponse::error('El motivo de anulación es obligatorio.');
            }

            $idEmpleadoAnulacion = (int) ($payload['id_empleado_anulacion'] ?? 0);
            if (! $idEmpleadoAnulacion) {
                return ApiResponse::error('No se pudo identificar el empleado autenticado.');
            }

            $evidenciasAnulacionGuardadas = ! empty($archivosEvidencia)
                ? ArchivoHelper::guardarArchivos('pagos-comprobantes/anulaciones', $archivosEvidencia)
                : [];

            $pago->update([
                'es_anulado' => true,
                'id_empleado_anulacion' => $idEmpleadoAnulacion,
                'fecha_hora_anulacion' => now(),
                'motivo_anulacion' => $motivo,
                'evidencias_anulacion' => ! empty($evidenciasAnulacionGuardadas) ? array_values($evidenciasAnulacionGuardadas) : null,
            ]);

            // Devolver el monto al comprobante
            $comprobante = ComprobanteCompra::find($pago->id_comprobante_compra);
            if ($comprobante) {
                $monto = (float) $pago->monto_pagado;
                if ($pago->es_para_detraccion) {
                    $comprobante->avance_pago_detraccion = max(0, round((float) $comprobante->avance_pago_detraccion - $monto, 2));
                } else {
                    $comprobante->avance_pago_neto = max(0, round((float) $comprobante->avance_pago_neto - $monto, 2));
                }
                // Si estaba en Pagado y al revertir queda incompleto, volver a En Proceso
                if (self::estado_valor($comprobante->estado) === EstadoComprobanteCompra::Pagado->value) {
                    $comprobante->estado = EstadoComprobanteCompra::EnProceso->value;
                }
                $comprobante->save();
            }

            DB::commit();

            return ApiResponse::success(
                PagoComprobanteCompra::find($idPago),
                'Pago anulado correctamente. El monto ha sido devuelto al comprobante.'
            );
        } catch (Exception $e) {
            DB::rollBack();

            return ApiResponse::error('Error al anular pago: '.$e->getMessage());
        }
    }

    /**
     * Listar los pagos de un comprobante.
     */
    public static function listar_pagos(int $idComprobante): array
    {
        $rows = ContabilidadCompraData::get_pagos_by_comprobante($idComprobante);

        return ApiResponse::success($rows, 'Pagos obtenidos correctamente.');
    }

    /**
     * Obtiene el string de un estado sin asumir si el modelo tiene `$casts` enum.
     */
    public static function estado_valor(mixed $estado): string
    {
        if ($estado instanceof BackedEnum) {
            return (string) $estado->value;
        }

        return (string) ($estado ?? '');
    }

    /**
     * Calcular el estado del comprobante en función de sus aprobaciones.
     * Devuelve null si debe quedarse en el estado actual.
     */
    private static function resolver_estado_por_aprobaciones(ComprobanteCompra $comprobante, array $aprobaciones): ?EstadoComprobanteCompra
    {
        $todas = collect($aprobaciones)->every(fn ($a) => ($a['esta_aprobado'] ?? false) === true);
        $alguna = collect($aprobaciones)->contains(fn ($a) => ($a['esta_aprobado'] ?? false) === true);

        $actual = self::estado_valor($comprobante->estado);

        if ($todas) {
            if ($actual === EstadoComprobanteCompra::Pagado->value) {
                return null;
            }

            return EstadoComprobanteCompra::EnProceso;
        }

        if ($alguna) {
            if ($actual !== EstadoComprobanteCompra::EnEspera->value) {
                return null;
            }

            return EstadoComprobanteCompra::EnProceso;
        }

        return null;
    }

    /**
     * Resolver el estado del comprobante en función de las aprobaciones y los pagos.
     *
     * - Si las 3 aprobaciones están dadas y los pagos cubren el neto + la detracción
     *   (montos efectivos: con notas de crédito/débito rige el snapshot ajustado)
     *   → Pagado.
     * - Si estaba Pagado y el saldo ya no está cubierto (p.ej. una nota de débito
     *   aumentó el monto a pagar) → En Proceso.
     *
     * Devuelve null si no hay cambio.
     */
    public static function resolver_estado_por_pagos(ComprobanteCompra $comprobante): ?EstadoComprobanteCompra
    {
        $estadoActual = self::estado_valor($comprobante->estado);
        if ($estadoActual === EstadoComprobanteCompra::Anulado->value) {
            return null;
        }

        $aprobaciones = ContabilidadCompraData::parse_json_array($comprobante->aprobaciones ?? null);
        $todasAprobadas = ! empty($aprobaciones) && collect($aprobaciones)->every(fn ($a) => ($a['esta_aprobado'] ?? false) === true);
        if (! $todasAprobadas) {
            return null;
        }

        $netoCompleto = round(ContabilidadCompraData::monto_neto_efectivo($comprobante) - (float) $comprobante->avance_pago_neto, 2) <= 0.01;
        $detraccionCompleta = round(ContabilidadCompraData::monto_detraccion_soles_efectivo($comprobante) - (float) $comprobante->avance_pago_detraccion, 2) <= 0.01;

        if ($netoCompleto && $detraccionCompleta) {
            return $estadoActual === EstadoComprobanteCompra::Pagado->value
                ? null
                : EstadoComprobanteCompra::Pagado;
        }

        // El saldo ya no está cubierto (una nota de débito elevó el monto a pagar):
        // el comprobante deja de estar Pagado.
        if ($estadoActual === EstadoComprobanteCompra::Pagado->value) {
            return EstadoComprobanteCompra::EnProceso;
        }

        return null;
    }
}
