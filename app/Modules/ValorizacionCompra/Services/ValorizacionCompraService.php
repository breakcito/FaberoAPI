<?php

namespace App\Modules\ValorizacionCompra\Services;

use App\Models\CondicionComercialProveedor;
use App\Models\LoteMineral;
use App\Models\TransaccionAnticipoProveedor;
use App\Models\ValorizacionCompraDetalle;
use App\Modules\ValorizacionCompra\Data\ValorizacionCompraData;
use App\Shared\Enums\_Generic\ElementoQuimicoValorizacion;
use App\Shared\Enums\_Generic\EstadoAnticipoProveedor;
use App\Shared\Enums\_Generic\EstadoBase;
use App\Shared\Enums\_Generic\Periodo;
use App\Shared\Enums\ValorizacionCompra\EstadoTransaccionAnticipo;
use App\Shared\Enums\ValorizacionCompra\EstadoValorizacionCompra;
use App\Shared\Enums\ValorizacionCompra\TipoPagoValorizacionCompra;
use App\Shared\Helpers\ArchivoHelper;
use App\Shared\Helpers\CorrelativoHelper;
use App\Shared\Responses\_Generic\RES_CambiosLog;
use App\Shared\Responses\ApiResponse;
use Exception;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ValorizacionCompraService
{
    private const MAX_LOTES = 10;

    private const MAX_DETALLES = 20;

    private const FACTOR_DEFAULT = 1.10231;

    /**
     * Listar valorizaciones de compra
     */
    public static function listar_valorizaciones(?int $idProveedor = null): array
    {
        $data = ValorizacionCompraData::get_valorizaciones($idProveedor);

        return ApiResponse::success($data, 'Valorizaciones obtenidas correctamente.');
    }

    /**
     * Obtener una valorización por ID
     */
    public static function obtener_valorizacion(int $id): array
    {
        $data = ValorizacionCompraData::get_valorizacion_by_id($id);
        if (! $data) {
            return ApiResponse::error('Valorización no encontrada.');
        }

        return ApiResponse::success($data, 'Valorización obtenida correctamente.');
    }

    /**
     * Crear una nueva valorización en estado Propuesta
     *
     * @param  array<string,mixed>  $data
     * @param  UploadedFile[]  $archivos
     */
    public static function crear_valorizacion(array $data, array $archivos = []): array
    {
        $detalles = $data['detalles'] ?? [];

        $errorRecuperacion = self::validarRecuperacionMaxima($detalles);
        if ($errorRecuperacion !== null) {
            return $errorRecuperacion;
        }

        try {
            $idCreada = DB::transaction(function () use ($data, $detalles, $archivos): int {
                self::validarLimitesYDuplicados($detalles);

                $lotesResueltos = self::resolverLotesDetalles($detalles);
                self::validarElegibilidadLotes($detalles, $lotesResueltos, 0, null);

                // Verificar si todos los lotes incluidos carecen de valor comercial
                $todosSinValorComercial = ! empty($detalles);
                foreach ($lotesResueltos as $resLote) {
                    if (! self::loteEsSinValorComercial($resLote['lote'])) {
                        $todosSinValorComercial = false;
                        break;
                    }
                }

                if ($todosSinValorComercial) {
                    $anticiposInput = [];
                    $tipoPagoEnum = TipoPagoValorizacionCompra::Transferencia;
                } else {
                    $anticiposInput = $data['anticipos'] ?? [];
                    $tipoPagoEnum = TipoPagoValorizacionCompra::tryFrom((string) ($data['tipo_pago'] ?? ''))
                        ?? TipoPagoValorizacionCompra::Transferencia;
                }

                $correlativoRes = CorrelativoHelper::generar(
                    tabla: 'valorizacion_compra',
                    prefijo: 'VAL',
                    filtros: [],
                    longitudCeros: 5,
                    reseteo: Periodo::Anual
                );

                $correlativoStr = (string) $correlativoRes['correlativo'];
                $numeroCorrelativo = (string) $correlativoRes['numero_correlativo'];

                $evidenciasGuardadas = ! empty($archivos)
                    ? ArchivoHelper::guardarArchivos('valorizaciones', $archivos)
                    : [];

                $uuidGrupo = (string) Str::uuid();

                $valorizacion = ValorizacionCompraData::crear_cabecera([
                    'id_proveedor_minero' => $data['id_proveedor_minero'],
                    'id_contacto_proveedor' => $data['id_contacto_proveedor'] ?? null,
                    'id_concesion' => $data['id_concesion'],
                    'id_cuenta_bancaria' => $data['id_cuenta_bancaria'] ?? null,
                    'id_cuenta_detraccion' => $data['id_cuenta_detraccion'] ?? null,
                    'id_empleado_registro' => $data['id_empleado_registro'],
                    'id_empleado_aprobacion' => null,
                    'id_empleado_solicita_oc' => null,
                    'fecha_hora_solicitud_oc' => null,
                    'numero_correlativo' => $numeroCorrelativo,
                    'correlativo' => $correlativoStr,
                    'numero_version' => 1,
                    'uuid_grupo' => $uuidGrupo,
                    'tipo_pago' => $tipoPagoEnum->value,
                    'porcentaje_igv' => isset($data['porcentaje_igv']) ? (float) $data['porcentaje_igv'] : 18.00,
                    'porcentaje_detraccion' => isset($data['porcentaje_detraccion']) ? (float) $data['porcentaje_detraccion'] : 10.00,
                    'evidencias' => ! empty($evidenciasGuardadas) ? array_values($evidenciasGuardadas) : null,
                    'log_cambios' => [],
                    'fecha_hora_aprobacion' => null,
                    'fecha_hora_valorizacion' => $data['fecha_hora_valorizacion'] ?? null,
                    'created_at' => now(),
                    'estado' => EstadoValorizacionCompra::Propuesta->value,
                ]);

                // Guardar detalles de lotes
                $gruposCache = [];
                foreach ($detalles as $det) {
                    $idLote = (int) $det['id_lote_mineral'];
                    $lote = $lotesResueltos[$idLote]['lote'] ?? ValorizacionCompraData::find_lote_mineral($idLote);
                    if (! $lote) {
                        throw new Exception("El lote mineral ID {$idLote} no fue encontrado.");
                    }

                    $idGrupo = ! empty($det['id_grupo_analisis']) ? (int) $det['id_grupo_analisis'] : null;
                    if ($idGrupo !== null && ! array_key_exists($idGrupo, $gruposCache)) {
                        $gruposCache[$idGrupo] = ValorizacionCompraData::get_grupo_analisis($idGrupo);
                    }
                    $grupo = $idGrupo !== null ? $gruposCache[$idGrupo] : null;

                    $eco = self::calcularEconomiaDetalle($det, $grupo, $lote);
                    $elementoEnum = ElementoQuimicoValorizacion::tryFrom($eco['elemento']) ?? ElementoQuimicoValorizacion::Oro;

                    self::auditarAjusteLeyEnGrupo(
                        $grupo,
                        $elementoEnum,
                        $eco['ley'],
                        $eco['ley_base'],
                        (int) ($data['id_empleado_registro'] ?? 0),
                        $correlativoStr,
                        'Ajuste de Ley desde Propuesta de Valorización'
                    );

                    $esSinValor = $eco['es_sin_valor_comercial'];

                    ValorizacionCompraData::crear_detalle([
                        'id_valorizacion_compra' => $valorizacion->id,
                        'id_lote_mineral' => $idLote,
                        'id_grupo_analisis' => $idGrupo,
                        'id_condicion_comercial' => $esSinValor ? null : ($det['id_condicion_comercial'] ?? null),
                        'id_valor_elemento_quimico' => $esSinValor ? null : (isset($det['id_valor_elemento_quimico']) ? (int) $det['id_valor_elemento_quimico'] : null),
                        'elemento_quimico' => $elementoEnum->value,
                        'inter' => $eco['inter'],
                        'des_inter' => $eco['des_inter'],
                        'recuperacion' => $eco['recuperacion'],
                        'maquila' => $eco['maquila'],
                        'consumo' => $eco['consumo'],
                        'factor' => $eco['factor'],
                        'precio_por_tonelada' => $eco['ptn'],
                        'monto_penalidad' => $eco['monto_penalidad'],
                        'monto_flete' => $eco['monto_flete'],
                        'descuento' => $eco['descuento'],
                        'subtotal_sin_descuento' => $eco['subtotal_sin_descuento'],
                        'subtotal' => $eco['subtotal'],
                        'fecha_documento' => ! empty($det['fecha_documento']) ? (string) $det['fecha_documento'] : null,
                        'log_cambios' => [],
                    ]);

                    if ($idGrupo) {
                        $campoFlag = $elementoEnum === ElementoQuimicoValorizacion::Oro
                            ? 'tiene_propuesta_oro'
                            : 'tiene_propuesta_plata';
                        ValorizacionCompraData::marcar_grupo_analisis((int) $idGrupo, $campoFlag);
                    }
                }

                // Guardar transacciones de anticipo (si aplica tipo_pago anticipo o mixto)
                if (in_array($tipoPagoEnum->value, [TipoPagoValorizacionCompra::Anticipo->value, TipoPagoValorizacionCompra::Mixto->value], true) && ! empty($anticiposInput)) {
                    foreach ($anticiposInput as $antItem) {
                        $anticipo = ValorizacionCompraData::find_anticipo_proveedor((int) $antItem['id_anticipo_proveedor']);
                        if (! $anticipo) {
                            throw new Exception("Anticipo ID {$antItem['id_anticipo_proveedor']} no encontrado.");
                        }

                        $montoRetirado = (float) $antItem['monto_retirado'];
                        $saldoActualAnticipo = (float) $anticipo->saldo_actual;
                        $saldoActualFmt = '$ '.number_format($saldoActualAnticipo, 2);

                        TransaccionAnticipoProveedor::create([
                            'id_anticipo_proveedor' => $anticipo->id,
                            'id_valorizacion_compra' => $valorizacion->id,
                            'monto_retirado' => $montoRetirado,
                            'saldo_actual' => $saldoActualAnticipo,
                            'log_cambios' => [
                                RES_CambiosLog::crear(
                                    (int) $data['id_empleado_registro'],
                                    "Asociación de Anticipo a Valorización: Reserva de anticipo en Valorización {$numeroCorrelativo} - Retiro: \$ ".number_format($montoRetirado, 2),
                                    [
                                        [
                                            'campo_bd' => 'monto_retirado',
                                            'campo' => 'Monto Retirado',
                                            'valor_anterior' => '$ 0.00',
                                            'valor_nuevo' => '$ '.number_format($montoRetirado, 2),
                                        ],
                                        [
                                            'campo_bd' => 'saldo_actual',
                                            'campo' => 'Saldo Actual',
                                            'valor_anterior' => '—',
                                            'valor_nuevo' => $saldoActualFmt,
                                        ],
                                        [
                                            'campo_bd' => 'estado',
                                            'campo' => 'Estado Transacción',
                                            'valor_anterior' => '—',
                                            'valor_nuevo' => EstadoTransaccionAnticipo::Pendiente->value,
                                        ],
                                    ]
                                ),
                            ],
                            'created_at' => now(),
                            'estado' => EstadoTransaccionAnticipo::Pendiente->value,
                        ]);
                    }
                }

                return (int) $valorizacion->id;
            });

            $valDetalle = ValorizacionCompraData::get_valorizacion_by_id($idCreada);

            return ApiResponse::success($valDetalle, 'Valorización creada correctamente en estado Propuesta.');
        } catch (Exception $e) {
            return ApiResponse::error('Error al crear valorización: '.$e->getMessage());
        }
    }

    /**
     * Clonar una propuesta creando la siguiente versión dentro del mismo uuid_grupo
     */
    public static function clonar_valorizacion(int $idOrigen, int $idEmpleadoRegistro): array
    {
        try {
            $resultado = DB::transaction(function () use ($idOrigen, $idEmpleadoRegistro): array {
                $origen = ValorizacionCompraData::find_model_con_relaciones($idOrigen);
                if (! $origen) {
                    return ApiResponse::error("Propuesta con ID {$idOrigen} no encontrada.");
                }

                if ($origen->estado->value === EstadoValorizacionCompra::Anulado->value) {
                    return ApiResponse::error('No se puede clonar una propuesta en estado Anulado.');
                }

                $uuidGrupo = ! empty($origen->uuid_grupo) ? (string) $origen->uuid_grupo : (string) Str::uuid();
                if (empty($origen->uuid_grupo)) {
                    ValorizacionCompraData::actualizar_cabecera($origen, [
                        'uuid_grupo' => $uuidGrupo,
                        'numero_version' => $origen->numero_version ?? 1,
                    ]);
                }

                if (ValorizacionCompraData::existe_version_aprobada_en_grupo($uuidGrupo)) {
                    return ApiResponse::error('Este grupo de valorización ya cuenta con una versión aprobada.');
                }

                if ($origen->detalles->isEmpty()) {
                    return ApiResponse::error('La propuesta seleccionada no posee lotes asociados para clonar.');
                }

                $lotesVerificados = [];
                foreach ($origen->detalles as $detOrigen) {
                    $idLote = (int) $detOrigen->id_lote_mineral;
                    if (isset($lotesVerificados[$idLote])) {
                        continue;
                    }
                    $lote = ValorizacionCompraData::find_lote_mineral($idLote);
                    if (! $lote) {
                        throw new Exception("El lote mineral ID {$idLote} ya no existe.");
                    }
                    if (ValorizacionCompraData::lote_bloqueado_en_otro_grupo($idLote, $uuidGrupo, $origen->id)) {
                        $corrLote = $lote->correlativo ?? "#{$lote->id}";
                        throw new Exception("El lote {$corrLote} ya está siendo valorizado en otro grupo activo.");
                    }
                    $lotesVerificados[$idLote] = true;
                }

                $versionOrigen = $origen->numero_version ?? 1;
                $nuevaVersion = ValorizacionCompraData::get_siguiente_version_por_grupo($uuidGrupo);

                $logInicial = [
                    RES_CambiosLog::crear(
                        $idEmpleadoRegistro,
                        "Clonación de Propuesta: Versión {$nuevaVersion} generada a partir de la Versión {$versionOrigen}",
                        [
                            [
                                'campo_bd' => 'numero_version',
                                'campo' => 'Versión de Propuesta',
                                'valor_anterior' => "Versión {$versionOrigen}",
                                'valor_nuevo' => "Versión {$nuevaVersion}",
                            ],
                        ]
                    ),
                ];

                $evidenciasRaw = $origen->evidencias;
                $evidenciasGuardar = ! empty($evidenciasRaw)
                    ? (is_array($evidenciasRaw) ? array_values($evidenciasRaw) : (json_decode((string) $evidenciasRaw, true) ?? null))
                    : null;

                $nuevaValorizacion = ValorizacionCompraData::crear_cabecera([
                    'id_proveedor_minero' => $origen->id_proveedor_minero,
                    'id_contacto_proveedor' => $origen->id_contacto_proveedor,
                    'id_concesion' => $origen->id_concesion,
                    'id_cuenta_bancaria' => null,
                    'id_cuenta_detraccion' => null,
                    'id_empleado_registro' => $idEmpleadoRegistro,
                    'id_empleado_aprobacion' => null,
                    'id_empleado_solicita_oc' => null,
                    'fecha_hora_solicitud_oc' => null,
                    'numero_correlativo' => $origen->numero_correlativo,
                    'correlativo' => $origen->correlativo,
                    'numero_version' => $nuevaVersion,
                    'uuid_grupo' => $uuidGrupo,
                    'tipo_pago' => TipoPagoValorizacionCompra::Transferencia->value,
                    'porcentaje_igv' => $origen->porcentaje_igv ?? 18.00,
                    'porcentaje_detraccion' => $origen->porcentaje_detraccion ?? 10.00,
                    'evidencias' => $evidenciasGuardar,
                    'log_cambios' => $logInicial,
                    'fecha_hora_aprobacion' => null,
                    'fecha_hora_valorizacion' => $origen->fecha_hora_valorizacion ?? now(),
                    'created_at' => now(),
                    'estado' => EstadoValorizacionCompra::Propuesta->value,
                ]);

                foreach ($origen->detalles as $detOrigen) {
                    $elemVal = $detOrigen->elemento_quimico?->value ?? ElementoQuimicoValorizacion::Oro->value;
                    $idGrupo = $detOrigen->id_grupo_analisis ? (int) $detOrigen->id_grupo_analisis : null;

                    ValorizacionCompraData::crear_detalle([
                        'id_valorizacion_compra' => $nuevaValorizacion->id,
                        'id_lote_mineral' => $detOrigen->id_lote_mineral,
                        'id_grupo_analisis' => $idGrupo,
                        'id_condicion_comercial' => $detOrigen->id_condicion_comercial,
                        'id_valor_elemento_quimico' => $detOrigen->id_valor_elemento_quimico,
                        'elemento_quimico' => $elemVal,
                        'inter' => (float) $detOrigen->inter,
                        'des_inter' => (float) $detOrigen->des_inter,
                        'recuperacion' => (float) $detOrigen->recuperacion,
                        'maquila' => (float) $detOrigen->maquila,
                        'consumo' => (float) $detOrigen->consumo,
                        'factor' => (float) $detOrigen->factor,
                        'precio_por_tonelada' => (float) $detOrigen->precio_por_tonelada,
                        'monto_penalidad' => (float) ($detOrigen->monto_penalidad ?? 0),
                        'monto_flete' => (float) ($detOrigen->monto_flete ?? 0),
                        'descuento' => (float) ($detOrigen->descuento ?? 0),
                        'subtotal_sin_descuento' => (float) ($detOrigen->subtotal_sin_descuento ?? $detOrigen->subtotal),
                        'subtotal' => (float) $detOrigen->subtotal,
                        'fecha_documento' => $detOrigen->fecha_documento
                            ? (is_string($detOrigen->fecha_documento) ? substr($detOrigen->fecha_documento, 0, 10) : $detOrigen->fecha_documento->format('Y-m-d'))
                            : null,
                        'log_cambios' => [],
                    ]);

                    if ($idGrupo) {
                        $campoFlag = $elemVal === ElementoQuimicoValorizacion::Oro->value
                            ? 'tiene_propuesta_oro'
                            : 'tiene_propuesta_plata';
                        ValorizacionCompraData::marcar_grupo_analisis($idGrupo, $campoFlag);
                    }
                }

                $valDetalle = ValorizacionCompraData::get_valorizacion_by_id($nuevaValorizacion->id);

                return ApiResponse::success(
                    $valDetalle,
                    "Versión {$nuevaVersion} creada correctamente a partir de la Versión {$versionOrigen}."
                );
            });

            return $resultado;
        } catch (Exception $e) {
            return ApiResponse::error('Error al clonar propuesta: '.$e->getMessage());
        }
    }

    /**
     * Editar una valorización existente en estado Propuesta
     *
     * @param  array<string,mixed>  $data
     * @param  UploadedFile[]  $archivos
     */
    public static function editar_valorizacion(int $id, array $data, array $archivos = []): array
    {
        $detalles = $data['detalles'] ?? [];

        $errorRecuperacion = self::validarRecuperacionMaxima($detalles);
        if ($errorRecuperacion !== null) {
            return $errorRecuperacion;
        }

        try {
            $resultado = DB::transaction(function () use ($id, $data, $detalles, $archivos): array {
                $valorizacion = ValorizacionCompraData::find_model($id);
                if (! $valorizacion) {
                    return ApiResponse::error("Valorización con ID {$id} no encontrada.");
                }

                if ($valorizacion->estado->value !== EstadoValorizacionCompra::Propuesta->value) {
                    return ApiResponse::error('Solo se pueden editar valorizaciones en estado Propuesta. Las valorizaciones aprobadas no pueden modificarse.');
                }

                self::validarLimitesYDuplicados($detalles);

                $lotesResueltos = self::resolverLotesDetalles($detalles);

                // Auditoría de cambios en detalles (lotes)
                $resDetallesAud = self::procesarAuditoriaDetallesEdicion($id, $detalles, $lotesResueltos);
                $cambios = $resDetallesAud['cambios'];
                $oldDetMap = $resDetallesAud['old_det_map'];
                $idsLotesAnteriores = $resDetallesAud['old_lote_ids'];

                // Validar elegibilidad (los lotes ya existentes en esta propuesta no se bloquean por esta_valorizado)
                self::validarElegibilidadLotes($detalles, $lotesResueltos, $id, $valorizacion->uuid_grupo, $idsLotesAnteriores);

                // Verificar si todos los lotes incluidos carecen de valor comercial
                $todosSinValorComercial = ! empty($detalles);
                foreach ($lotesResueltos as $resLote) {
                    if (! self::loteEsSinValorComercial($resLote['lote'])) {
                        $todosSinValorComercial = false;
                        break;
                    }
                }

                if ($todosSinValorComercial) {
                    $anticiposInput = [];
                    $tipoPagoEnum = TipoPagoValorizacionCompra::Transferencia;
                } else {
                    $anticiposInput = $data['anticipos'] ?? [];
                    $tipoPagoEnum = TipoPagoValorizacionCompra::tryFrom((string) ($data['tipo_pago'] ?? ''))
                        ?? TipoPagoValorizacionCompra::Transferencia;
                }

                // 1. Auditoría de cambios en cabecera
                if ($valorizacion->id_concesion != $data['id_concesion']) {
                    $cambios[] = [
                        'campo_bd' => 'id_concesion',
                        'campo' => 'Concesión',
                        'valor_anterior' => ValorizacionCompraData::get_nombre_concesion((int) $valorizacion->id_concesion),
                        'valor_nuevo' => ValorizacionCompraData::get_nombre_concesion((int) $data['id_concesion']),
                    ];
                }

                $nuevoContactoId = $data['id_contacto_proveedor'] ?? null;
                if ($valorizacion->id_contacto_proveedor != $nuevoContactoId) {
                    $cambios[] = [
                        'campo_bd' => 'id_contacto_proveedor',
                        'campo' => 'Contacto del Proveedor',
                        'valor_anterior' => ValorizacionCompraData::get_nombre_contacto_proveedor($valorizacion->id_contacto_proveedor),
                        'valor_nuevo' => ValorizacionCompraData::get_nombre_contacto_proveedor($nuevoContactoId),
                    ];
                }

                if ($valorizacion->id_cuenta_bancaria != ($data['id_cuenta_bancaria'] ?? null)) {
                    $cambios[] = [
                        'campo_bd' => 'id_cuenta_bancaria',
                        'campo' => 'Cuenta Bancaria',
                        'valor_anterior' => ValorizacionCompraData::get_etiqueta_cuenta($valorizacion->id_cuenta_bancaria),
                        'valor_nuevo' => ValorizacionCompraData::get_etiqueta_cuenta($data['id_cuenta_bancaria'] ?? null),
                    ];
                }

                if ($valorizacion->id_cuenta_detraccion != ($data['id_cuenta_detraccion'] ?? null)) {
                    $cambios[] = [
                        'campo_bd' => 'id_cuenta_detraccion',
                        'campo' => 'Cuenta Detracción',
                        'valor_anterior' => ValorizacionCompraData::get_etiqueta_cuenta($valorizacion->id_cuenta_detraccion),
                        'valor_nuevo' => ValorizacionCompraData::get_etiqueta_cuenta($data['id_cuenta_detraccion'] ?? null),
                    ];
                }

                if ($valorizacion->tipo_pago->value !== $tipoPagoEnum->value) {
                    $cambios[] = [
                        'campo_bd' => 'tipo_pago',
                        'campo' => 'Tipo de Pago',
                        'valor_anterior' => strtoupper($valorizacion->tipo_pago->value),
                        'valor_nuevo' => strtoupper($tipoPagoEnum->value),
                    ];
                }

                // 2. Evidencias (existentes conservadas + nuevas subidas)
                $rawEvidencias = $valorizacion->evidencias;
                $vAntEvidenciasRaw = is_array($rawEvidencias)
                    ? $rawEvidencias
                    : (is_string($rawEvidencias) ? (json_decode($rawEvidencias, true) ?? []) : []);

                $rawExistentes = $data['evidencias_existentes'] ?? null;
                $evidenciasExistentesRaw = is_array($rawExistentes)
                    ? $rawExistentes
                    : (is_string($rawExistentes) ? (json_decode($rawExistentes, true) ?? []) : []);

                $evidenciasNuevas = ! empty($archivos)
                    ? ArchivoHelper::guardarArchivos('valorizaciones', $archivos)
                    : [];

                $vNueEvidencias = array_values(array_merge($evidenciasExistentesRaw, $evidenciasNuevas));

                $getNombreLimpio = static function ($item): string {
                    if (is_array($item)) {
                        $nombre = $item['nombre_original'] ?? '';
                        $ext = $item['extension'] ?? '';
                        if (! empty($nombre) && ! empty($ext)) {
                            return "{$nombre}.{$ext}";
                        }
                        $p = $item['path_relativo'] ?? $item['path'] ?? $item['url'] ?? '';

                        return ! empty($p) ? basename($p) : '—';
                    }
                    if (is_string($item) && ! empty($item)) {
                        return basename($item);
                    }

                    return '—';
                };

                $nombresAnt = array_values(array_filter(array_map($getNombreLimpio, $vAntEvidenciasRaw)));
                $nombresNue = array_values(array_filter(array_map($getNombreLimpio, $vNueEvidencias)));
                $oldCopy = $nombresAnt;
                $newCopy = $nombresNue;
                sort($oldCopy);
                sort($newCopy);

                if ($oldCopy !== $newCopy) {
                    $cambios[] = [
                        'campo_bd' => 'evidencias',
                        'campo' => 'Evidencias',
                        'valor_anterior' => ! empty($nombresAnt) ? implode(', ', $nombresAnt) : '—',
                        'valor_nuevo' => ! empty($nombresNue) ? implode(', ', $nombresNue) : '—',
                    ];
                }

                $logCambios = $valorizacion->log_cambios ?? [];
                if (! empty($cambios)) {
                    $motivoHeader = ! empty($data['motivo_edicion'])
                        ? trim((string) $data['motivo_edicion'])
                        : 'Edición de Valorización de Compra';
                    $logCambios[] = RES_CambiosLog::crear(
                        (int) $data['id_empleado_edicion'],
                        "Edición de Valorización: {$motivoHeader}",
                        $cambios
                    );
                }

                ValorizacionCompraData::actualizar_cabecera($valorizacion, [
                    'id_contacto_proveedor' => $nuevoContactoId,
                    'id_concesion' => $data['id_concesion'],
                    'id_cuenta_bancaria' => $data['id_cuenta_bancaria'] ?? null,
                    'id_cuenta_detraccion' => $data['id_cuenta_detraccion'] ?? null,
                    'tipo_pago' => $tipoPagoEnum->value,
                    'porcentaje_igv' => isset($data['porcentaje_igv']) ? (float) $data['porcentaje_igv'] : ($valorizacion->porcentaje_igv ?? 18.00),
                    'porcentaje_detraccion' => isset($data['porcentaje_detraccion']) ? (float) $data['porcentaje_detraccion'] : ($valorizacion->porcentaje_detraccion ?? 10.00),
                    'evidencias' => ! empty($vNueEvidencias) ? array_values($vNueEvidencias) : null,
                    'log_cambios' => $logCambios,
                    'fecha_hora_valorizacion' => $data['fecha_hora_valorizacion'] ?? null,
                ]);

                // Re-sincronizar detalles
                $oldDetalles = ValorizacionCompraData::get_detalles_by_valorizacion($id);
                ValorizacionCompraData::delete_detalles_by_valorizacion($id);
                self::liberarGruposAnalisis($id, $oldDetalles);

                foreach ($detalles as $det) {
                    $idLote = (int) $det['id_lote_mineral'];
                    $lote = $lotesResueltos[$idLote]['lote'] ?? ValorizacionCompraData::find_lote_mineral($idLote);
                    if (! $lote) {
                        throw new Exception("El lote mineral ID {$idLote} no fue encontrado.");
                    }

                    $idGrupo = ! empty($det['id_grupo_analisis']) ? (int) $det['id_grupo_analisis'] : null;
                    $grupo = $idGrupo ? ValorizacionCompraData::get_grupo_analisis($idGrupo) : null;

                    $eco = self::calcularEconomiaDetalle($det, $grupo, $lote);
                    $elementoEnum = ElementoQuimicoValorizacion::tryFrom($eco['elemento']) ?? ElementoQuimicoValorizacion::Oro;

                    self::auditarAjusteLeyEnGrupo(
                        $grupo,
                        $elementoEnum,
                        $eco['ley'],
                        $eco['ley_base'],
                        (int) ($data['id_empleado_edicion'] ?? 0),
                        (string) $valorizacion->correlativo,
                        'Ajuste de Ley desde Propuesta de Valorización (Edición)'
                    );

                    $esSinValor = $eco['es_sin_valor_comercial'];
                    $fechaDocumento = ! empty($det['fecha_documento']) ? (string) $det['fecha_documento'] : null;

                    $keyDet = "{$idLote}_{$elementoEnum->value}";
                    $logCambiosDetalle = self::construirLogDetalleEdicion(
                        $oldDetMap[$keyDet] ?? null,
                        $lotesResueltos[$idLote]['correlativo'] ?? "Lote #{$idLote}",
                        $elementoEnum->value,
                        $idGrupo,
                        $grupo,
                        $eco,
                        $fechaDocumento,
                        (int) $data['id_empleado_edicion']
                    );

                    ValorizacionCompraData::crear_detalle([
                        'id_valorizacion_compra' => $valorizacion->id,
                        'id_lote_mineral' => $idLote,
                        'id_grupo_analisis' => $idGrupo,
                        'id_condicion_comercial' => $esSinValor ? null : ($det['id_condicion_comercial'] ?? null),
                        'id_valor_elemento_quimico' => $esSinValor ? null : (isset($det['id_valor_elemento_quimico']) ? (int) $det['id_valor_elemento_quimico'] : null),
                        'elemento_quimico' => $elementoEnum->value,
                        'inter' => $eco['inter'],
                        'des_inter' => $eco['des_inter'],
                        'recuperacion' => $eco['recuperacion'],
                        'maquila' => $eco['maquila'],
                        'consumo' => $eco['consumo'],
                        'factor' => $eco['factor'],
                        'precio_por_tonelada' => $eco['ptn'],
                        'monto_penalidad' => $eco['monto_penalidad'],
                        'monto_flete' => $eco['monto_flete'],
                        'descuento' => $eco['descuento'],
                        'subtotal_sin_descuento' => $eco['subtotal_sin_descuento'],
                        'subtotal' => $eco['subtotal'],
                        'fecha_documento' => $fechaDocumento,
                        'log_cambios' => $logCambiosDetalle,
                    ]);

                    if ($idGrupo) {
                        $campoFlag = $elementoEnum === ElementoQuimicoValorizacion::Oro
                            ? 'tiene_propuesta_oro'
                            : 'tiene_propuesta_plata';
                        ValorizacionCompraData::marcar_grupo_analisis((int) $idGrupo, $campoFlag);
                    }
                }

                // Re-sincronizar transacciones de anticipo
                self::sincronizarAnticiposEdicion(
                    $id,
                    (string) $valorizacion->numero_correlativo,
                    $tipoPagoEnum,
                    $anticiposInput,
                    (int) $data['id_empleado_edicion']
                );

                $valDetalle = ValorizacionCompraData::get_valorizacion_by_id($id);

                return ApiResponse::success($valDetalle, 'Valorización actualizada correctamente.');
            });

            return $resultado;
        } catch (Exception $e) {
            return ApiResponse::error('Error al actualizar valorización: '.$e->getMessage());
        }
    }

    /**
     * Aprobar una valorización (convierte propuesta en valorización oficial,
     * marca lote_mineral.esta_valorizado = 1 y actualiza leyes desde grupo_analisis).
     *
     * @param  array<string,mixed>  $data
     */
    public static function aprobar_valorizacion(int $id, int $idEmpleadoAprobacion, array $data = []): array
    {
        try {
            $resultado = DB::transaction(function () use ($id, $idEmpleadoAprobacion, $data): array {
                $valorizacion = ValorizacionCompraData::find_model($id);
                if (! $valorizacion) {
                    return ApiResponse::error("Valorización con ID {$id} no encontrada.");
                }

                if ($valorizacion->estado->value !== EstadoValorizacionCompra::Propuesta->value) {
                    return ApiResponse::error('Solo se pueden aprobar valorizaciones que estén en estado Propuesta.');
                }

                $uuidGrupo = ! empty($valorizacion->uuid_grupo) ? (string) $valorizacion->uuid_grupo : (string) Str::uuid();
                if (empty($valorizacion->uuid_grupo)) {
                    ValorizacionCompraData::actualizar_cabecera($valorizacion, [
                        'uuid_grupo' => $uuidGrupo,
                        'numero_version' => $valorizacion->numero_version ?? 1,
                    ]);
                }

                if (ValorizacionCompraData::existe_version_aprobada_en_grupo($uuidGrupo, $valorizacion->id)) {
                    return ApiResponse::error('Este grupo ya cuenta con otra versión aprobada.');
                }

                $idCuentaBancaria = ! empty($data['id_cuenta_bancaria']) ? (int) $data['id_cuenta_bancaria'] : $valorizacion->id_cuenta_bancaria;
                $idCuentaDetraccion = ! empty($data['id_cuenta_detraccion']) ? (int) $data['id_cuenta_detraccion'] : $valorizacion->id_cuenta_detraccion;
                $tipoPagoStr = ! empty($data['tipo_pago']) ? (string) $data['tipo_pago'] : ($valorizacion->tipo_pago?->value ?? TipoPagoValorizacionCompra::Transferencia->value);

                if (empty($idCuentaBancaria)) {
                    throw new Exception('Debe asignar una cuenta bancaria antes de aprobar la valorización.');
                }
                if (empty($idCuentaDetraccion)) {
                    throw new Exception('Debe asignar una cuenta de detracción antes de aprobar la valorización.');
                }

                if (! empty($data['anticipos'])) {
                    ValorizacionCompraData::delete_transacciones_by_valorizacion($id);
                    foreach ($data['anticipos'] as $antItem) {
                        $anticipo = ValorizacionCompraData::find_anticipo_proveedor((int) $antItem['id_anticipo_proveedor']);
                        if (! $anticipo) {
                            throw new Exception("Anticipo ID {$antItem['id_anticipo_proveedor']} no encontrado.");
                        }
                        $montoRetirado = (float) $antItem['monto_retirado'];
                        TransaccionAnticipoProveedor::create([
                            'id_anticipo_proveedor' => $anticipo->id,
                            'id_valorizacion_compra' => $valorizacion->id,
                            'monto_retirado' => $montoRetirado,
                            'saldo_actual' => (float) $anticipo->saldo_actual,
                            'log_cambios' => [],
                            'created_at' => now(),
                            'estado' => EstadoTransaccionAnticipo::Pendiente->value,
                        ]);
                    }
                    $valorizacion->load('transaccionesAnticipo');
                }

                // Procesar cada transacción de anticipo
                foreach ($valorizacion->transaccionesAnticipo as $transaccion) {
                    $anticipo = ValorizacionCompraData::find_anticipo_proveedor((int) $transaccion->id_anticipo_proveedor);
                    if (! $anticipo) {
                        throw new Exception("El anticipo ID {$transaccion->id_anticipo_proveedor} no existe.");
                    }

                    $montoRetirado = (float) $transaccion->monto_retirado;
                    $saldoDisponible = (float) $anticipo->saldo_actual;
                    $estadoAnteriorAnticipo = $anticipo->estado;
                    $facturaStr = $anticipo->serie_factura.'-'.$anticipo->numero_factura;

                    if ($montoRetirado > $saldoDisponible + 0.0001) {
                        $saldoDispFmt = number_format($saldoDisponible, 2);
                        $montoRetFmt = number_format($montoRetirado, 2);
                        throw new Exception("El anticipo Factura {$facturaStr} solo cuenta con un saldo de \${$saldoDispFmt}, pero la valorización requiere \${$montoRetFmt}. Por favor edite la valorización para ajustar el anticipo.");
                    }

                    $nuevoSaldoAnticipo = round($saldoDisponible - $montoRetirado, 3);
                    $nuevoEstadoAnticipo = $nuevoSaldoAnticipo <= 0
                        ? EstadoAnticipoProveedor::SinSaldo->value
                        : EstadoAnticipoProveedor::ConSaldo->value;

                    $cambiosHeader = [
                        [
                            'campo_bd' => 'saldo_actual',
                            'campo' => 'Saldo Actual',
                            'valor_anterior' => '$ '.number_format($saldoDisponible, 2),
                            'valor_nuevo' => '$ '.number_format($nuevoSaldoAnticipo, 2),
                        ],
                    ];

                    if ($estadoAnteriorAnticipo !== $nuevoEstadoAnticipo) {
                        $cambiosHeader[] = [
                            'campo_bd' => 'estado',
                            'campo' => 'Estado',
                            'valor_anterior' => $estadoAnteriorAnticipo,
                            'valor_nuevo' => $nuevoEstadoAnticipo,
                        ];
                    }

                    $logHeaderAnticipo = $anticipo->log_cambios ?? [];
                    if (! is_array($logHeaderAnticipo)) {
                        $logHeaderAnticipo = json_decode((string) $logHeaderAnticipo, true) ?? [];
                    }
                    $logHeaderAnticipo[] = RES_CambiosLog::crear(
                        $idEmpleadoAprobacion,
                        "Descuento de Saldo por Valorización Aprobada: Uso de Anticipo en Valorización {$valorizacion->numero_correlativo} - Retiro: \$ ".number_format($montoRetirado, 2),
                        $cambiosHeader
                    );

                    $anticipo->update([
                        'saldo_actual' => $nuevoSaldoAnticipo,
                        'estado' => $nuevoEstadoAnticipo,
                        'log_cambios' => $logHeaderAnticipo,
                    ]);

                    $logTrans = $transaccion->log_cambios ?? [];
                    if (! is_array($logTrans)) {
                        $logTrans = json_decode((string) $logTrans, true) ?? [];
                    }
                    $logTrans[] = RES_CambiosLog::crear(
                        $idEmpleadoAprobacion,
                        "Aprobación de Transacción de Anticipo: Uso de Anticipo en Valorización {$valorizacion->numero_correlativo} - Retiro: \$ ".number_format($montoRetirado, 2),
                        [
                            [
                                'campo_bd' => 'estado',
                                'campo' => 'Estado Transacción',
                                'valor_anterior' => EstadoTransaccionAnticipo::Pendiente->value,
                                'valor_nuevo' => EstadoTransaccionAnticipo::Aprobado->value,
                            ],
                        ]
                    );

                    $transaccion->update([
                        'saldo_actual' => $saldoDisponible,
                        'estado' => EstadoTransaccionAnticipo::Aprobado->value,
                        'log_cambios' => $logTrans,
                    ]);
                }

                $logCambios = $valorizacion->log_cambios ?? [];
                $logCambios[] = RES_CambiosLog::crear(
                    $idEmpleadoAprobacion,
                    'Aprobación de Valorización: Aprobación exitosa de la valorización de compra',
                    [
                        [
                            'campo_bd' => 'estado',
                            'campo' => 'Estado',
                            'valor_anterior' => EstadoValorizacionCompra::Propuesta->value,
                            'valor_nuevo' => EstadoValorizacionCompra::Aprobado->value,
                        ],
                    ]
                );

                ValorizacionCompraData::actualizar_cabecera($valorizacion, [
                    'id_cuenta_bancaria' => $idCuentaBancaria,
                    'id_cuenta_detraccion' => $idCuentaDetraccion,
                    'tipo_pago' => $tipoPagoStr,
                    'estado' => EstadoValorizacionCompra::Aprobado->value,
                    'id_empleado_aprobacion' => $idEmpleadoAprobacion,
                    'fecha_hora_aprobacion' => now(),
                    'log_cambios' => $logCambios,
                ]);

                // Desestimar las demás versiones en estado Propuesta del mismo uuid_grupo
                $versionAprobadaNum = $valorizacion->numero_version ?? 1;
                $hermanasPropuesta = ValorizacionCompraData::get_versiones_hermanas_propuesta($uuidGrupo, $valorizacion->id);
                foreach ($hermanasPropuesta as $hermana) {
                    $codigoHermana = $hermana->correlativo ?? (string) $hermana->numero_correlativo;

                    foreach ($hermana->transaccionesAnticipo as $transHermana) {
                        if ($transHermana->estado->value === EstadoTransaccionAnticipo::Pendiente->value) {
                            ValorizacionCompraData::anular_transaccion_anticipo($transHermana, $idEmpleadoAprobacion, (string) $codigoHermana);
                        }
                    }

                    $logHermana = $hermana->log_cambios ?? [];
                    if (! is_array($logHermana)) {
                        $logHermana = json_decode((string) $logHermana, true) ?? [];
                    }
                    $logHermana[] = RES_CambiosLog::crear(
                        $idEmpleadoAprobacion,
                        "Propuesta Desestimada: Desestimada automáticamente al aprobarse la Versión {$versionAprobadaNum}",
                        [
                            [
                                'campo_bd' => 'estado',
                                'campo' => 'Estado',
                                'valor_anterior' => $hermana->estado->value,
                                'valor_nuevo' => EstadoValorizacionCompra::Desestimada->value,
                            ],
                        ]
                    );

                    ValorizacionCompraData::actualizar_cabecera($hermana, [
                        'estado' => EstadoValorizacionCompra::Desestimada->value,
                        'log_cambios' => $logHermana,
                    ]);

                    self::liberarGruposAnalisis($hermana->id, $hermana->detalles);
                }

                // Asegurar flags de grupo de análisis para la versión aprobada
                foreach ($valorizacion->detalles as $detAprobado) {
                    if ($detAprobado->id_grupo_analisis) {
                        $campoFlag = $detAprobado->elemento_quimico?->value === ElementoQuimicoValorizacion::Oro->value
                            ? 'tiene_propuesta_oro'
                            : 'tiene_propuesta_plata';
                        ValorizacionCompraData::marcar_grupo_analisis((int) $detAprobado->id_grupo_analisis, $campoFlag);
                    }
                }

                // Marcar lote_mineral.esta_valorizado = 1 y actualizar sus leyes desde grupo_analisis
                self::marcarYActualizarLeyesLotesAprobados(
                    $valorizacion->detalles,
                    $idEmpleadoAprobacion,
                    $valorizacion->correlativo ?? (string) $valorizacion->numero_correlativo
                );

                $valDetalle = ValorizacionCompraData::get_valorizacion_by_id($id);

                return ApiResponse::success($valDetalle, 'Valorización aprobada exitosamente y saldos de anticipos actualizados.');
            });

            return $resultado;
        } catch (Exception $e) {
            return ApiResponse::error($e->getMessage());
        }
    }

    /**
     * Anular o eliminar una valorización (y restituir saldos de anticipos si estaba Aprobada)
     *
     * @param  UploadedFile[]  $archivosEvidencia
     */
    public static function anular_valorizacion(
        int $id,
        int $idEmpleadoAnulacion,
        string $motivoAnulacion,
        string $tipoEliminacion = 'logica',
        array $archivosEvidencia = []
    ): array {
        try {
            $resultado = DB::transaction(function () use ($id, $idEmpleadoAnulacion, $motivoAnulacion, $tipoEliminacion, $archivosEvidencia): array {
                $valorizacion = ValorizacionCompraData::find_model($id);
                if (! $valorizacion) {
                    return ApiResponse::error("Valorización con ID {$id} no encontrada.");
                }

                $codigoDisplay = $valorizacion->correlativo ?? $valorizacion->numero_correlativo;

                foreach ($valorizacion->transaccionesAnticipo as $transaccion) {
                    if ($transaccion->estado->value === EstadoTransaccionAnticipo::Aprobado->value) {
                        $anticipo = ValorizacionCompraData::find_anticipo_proveedor((int) $transaccion->id_anticipo_proveedor);
                        if ($anticipo) {
                            $montoRestituir = (float) $transaccion->monto_retirado;
                            $saldoAnterior = (float) $anticipo->saldo_actual;
                            $nuevoSaldo = round($saldoAnterior + $montoRestituir, 3);
                            $estadoAnterior = $anticipo->estado;
                            $nuevoEstado = EstadoAnticipoProveedor::ConSaldo->value;

                            $cambiosHeader = [
                                [
                                    'campo_bd' => 'saldo_actual',
                                    'campo' => 'Saldo Actual',
                                    'valor_anterior' => '$ '.number_format($saldoAnterior, 2),
                                    'valor_nuevo' => '$ '.number_format($nuevoSaldo, 2),
                                ],
                            ];

                            if ($estadoAnterior !== $nuevoEstado) {
                                $cambiosHeader[] = [
                                    'campo_bd' => 'estado',
                                    'campo' => 'Estado',
                                    'valor_anterior' => $estadoAnterior,
                                    'valor_nuevo' => $nuevoEstado,
                                ];
                            }

                            $logHeaderAnticipo = $anticipo->log_cambios ?? [];
                            if (! is_array($logHeaderAnticipo)) {
                                $logHeaderAnticipo = json_decode((string) $logHeaderAnticipo, true) ?? [];
                            }
                            $logHeaderAnticipo[] = RES_CambiosLog::crear(
                                $idEmpleadoAnulacion,
                                "Restitución de Saldo por Anulación/Eliminación: Restitución de saldo por anulación/eliminación de Valorización {$codigoDisplay} - Monto Restituido: \$ ".number_format($montoRestituir, 2),
                                $cambiosHeader
                            );

                            $anticipo->update([
                                'saldo_actual' => $nuevoSaldo,
                                'estado' => $nuevoEstado,
                                'log_cambios' => $logHeaderAnticipo,
                            ]);
                        }
                    }

                    if ($tipoEliminacion === 'logica') {
                        ValorizacionCompraData::anular_transaccion_anticipo($transaccion, $idEmpleadoAnulacion, (string) $codigoDisplay);
                    }
                }

                if ($tipoEliminacion === 'fisica') {
                    $detallesParaLiberar = $valorizacion->detalles;

                    ValorizacionCompraData::delete_detalles_by_valorizacion($id);
                    ValorizacionCompraData::delete_transacciones_by_valorizacion($id);
                    ValorizacionCompraData::delete_model($valorizacion);

                    self::liberarGruposAnalisis($id, $detallesParaLiberar);
                    self::liberarLotesValorizados($id, $detallesParaLiberar);

                    return ApiResponse::success(null, 'Valorización eliminada físicamente de forma permanente.');
                }

                if ($valorizacion->estado->value === EstadoValorizacionCompra::Anulado->value) {
                    return ApiResponse::error('La valorización ya se encuentra en estado Anulado.');
                }

                $evidenciasAnulacionGuardadas = ! empty($archivosEvidencia)
                    ? ArchivoHelper::guardarArchivos('valorizaciones_anuladas', $archivosEvidencia)
                    : [];

                $logCambios = $valorizacion->log_cambios ?? [];
                if (! is_array($logCambios)) {
                    $logCambios = json_decode((string) $logCambios, true) ?? [];
                }
                $logCambios[] = RES_CambiosLog::crear(
                    $idEmpleadoAnulacion,
                    "Anulación Lógica de Valorización: {$motivoAnulacion}",
                    [
                        [
                            'campo_bd' => 'estado',
                            'campo' => 'Estado',
                            'valor_anterior' => $valorizacion->estado->value,
                            'valor_nuevo' => EstadoValorizacionCompra::Anulado->value,
                        ],
                        [
                            'campo_bd' => 'motivo_anulacion',
                            'campo' => 'Motivo de Anulación',
                            'valor_anterior' => null,
                            'valor_nuevo' => $motivoAnulacion,
                        ],
                    ]
                );

                ValorizacionCompraData::actualizar_cabecera($valorizacion, [
                    'estado' => EstadoValorizacionCompra::Anulado->value,
                    'id_empleado_anulacion' => $idEmpleadoAnulacion,
                    'fecha_hora_anulacion' => now(),
                    'motivo_anulacion' => $motivoAnulacion,
                    'evidencias_anulacion' => ! empty($evidenciasAnulacionGuardadas) ? array_values($evidenciasAnulacionGuardadas) : null,
                    'log_cambios' => $logCambios,
                ]);

                self::liberarGruposAnalisis($id, $valorizacion->detalles);
                self::liberarLotesValorizados($id, $valorizacion->detalles);

                $valDetalle = ValorizacionCompraData::get_valorizacion_by_id($id);

                return ApiResponse::success($valDetalle, 'Valorización anulada lógicamente correctamente.');
            });

            return $resultado;
        } catch (Exception $e) {
            return ApiResponse::error('Error al anular valorización: '.$e->getMessage());
        }
    }

    /**
     * Solicitar Orden de Compra para una valorización
     */
    public static function solicitar_oc(int $id, int $idEmpleado): array
    {
        $valorizacion = ValorizacionCompraData::find_model($id);
        if (! $valorizacion) {
            return ApiResponse::error("Valorización con ID {$id} no encontrada.");
        }

        if (in_array($valorizacion->estado->value, [EstadoValorizacionCompra::Anulado->value, EstadoValorizacionCompra::Desestimada->value], true)) {
            return ApiResponse::error("No se puede solicitar Orden de Compra sobre una valorización en estado {$valorizacion->estado->value}.");
        }

        $empleado = ValorizacionCompraData::get_empleado($idEmpleado);
        $nombreEmpleado = $empleado ? trim($empleado->nombre.' '.$empleado->apellido) : "Empleado #{$idEmpleado}";

        $logCambios = $valorizacion->log_cambios ?? [];
        $logCambios[] = RES_CambiosLog::crear(
            $idEmpleado,
            "Solicitud de Orden de Compra: Solicitud de OC generada por {$nombreEmpleado}",
            [
                [
                    'campo_bd' => 'fecha_hora_solicitud_oc',
                    'campo' => 'Fecha de Solicitud OC',
                    'valor_anterior' => $valorizacion->fecha_hora_solicitud_oc ? $valorizacion->fecha_hora_solicitud_oc->toDateTimeString() : '—',
                    'valor_nuevo' => now()->toDateTimeString(),
                ],
                [
                    'campo_bd' => 'id_empleado_solicita_oc',
                    'campo' => 'Solicitado Por',
                    'valor_anterior' => $valorizacion->empleadoSolicitaOc ? trim($valorizacion->empleadoSolicitaOc->nombre.' '.$valorizacion->empleadoSolicitaOc->apellido) : '—',
                    'valor_nuevo' => $nombreEmpleado,
                ],
            ]
        );

        ValorizacionCompraData::actualizar_cabecera($valorizacion, [
            'id_empleado_solicita_oc' => $idEmpleado,
            'fecha_hora_solicitud_oc' => now(),
            'log_cambios' => $logCambios,
        ]);

        $valDetalle = ValorizacionCompraData::get_valorizacion_by_id($id);

        return ApiResponse::success($valDetalle, 'Orden de Compra solicitada correctamente.');
    }

    /**
     * Fórmula comercial oficial (única fuente de verdad):
     * - rec_fraccion = recuperacion / 100
     * - factor por defecto = 1.10231
     * - precio_por_tonelada = (((inter - des_inter) * ley * rec_fraccion) - maquila - consumo - monto_penalidad - monto_flete) * factor
     * - TMS = (peso_neto_kg / 1000) * (1 - ley_humedad / 100)
     * - subtotal = precio_por_tonelada * TMS
     * - descuento = 0
     * - subtotal_sin_descuento = subtotal
     * - Si con_valor_comercial = 0: precio_por_tonelada = 0, subtotal = 0.
     *
     * @param  array<string,mixed>  $det
     * @return array{
     *     es_sin_valor_comercial: bool,
     *     elemento: string,
     *     ley: float,
     *     ley_base: float,
     *     ley_humedad: float,
     *     tms_ton: float,
     *     inter: float,
     *     des_inter: float,
     *     recuperacion: float,
     *     maquila: float,
     *     consumo: float,
     *     factor: float,
     *     ptn: float,
     *     monto_penalidad: float,
     *     monto_flete: float,
     *     descuento: float,
     *     subtotal_sin_descuento: float,
     *     subtotal: float
     * }
     */
    private static function calcularEconomiaDetalle(array $det, ?object $grupo, LoteMineral $lote): array
    {
        $elementoEnum = ElementoQuimicoValorizacion::tryFrom((string) ($det['elemento_quimico'] ?? ''))
            ?? ElementoQuimicoValorizacion::Oro;
        $esSinValor = self::loteEsSinValorComercial($lote);

        // Ley de humedad: ajuste manual > grupo > promedio análisis > lote
        $leyHumedadManual = (float) ($det['ley_humedad_manual'] ?? 0);
        if ($leyHumedadManual > 0) {
            $leyHumedad = $leyHumedadManual;
        } elseif ($grupo && (float) ($grupo->ley_humedad_cierre ?? 0) > 0) {
            $leyHumedad = (float) $grupo->ley_humedad_cierre;
        } elseif ($grupo) {
            $leyHumedad = ValorizacionCompraData::promedio_ley_analisis_grupo(
                (int) $grupo->id,
                'ley_humedad'
            );
            if ($leyHumedad <= 0) {
                $leyHumedad = isset($det['ley_humedad']) && (float) $det['ley_humedad'] > 0
                    ? (float) $det['ley_humedad']
                    : (float) ($lote->ley_humedad ?? 0);
            }
        } elseif (isset($det['ley_humedad']) && (float) $det['ley_humedad'] > 0) {
            $leyHumedad = (float) $det['ley_humedad'];
        } else {
            $leyHumedad = (float) ($lote->ley_humedad ?? 0);
        }

        $pesoNetoKg = (float) ($lote->peso_neto ?? 0);
        $tmsTon = ($pesoNetoKg / 1000.0) * (1.0 - ($leyHumedad / 100.0));

        // Ley del elemento: ajuste manual > campo `ley` > grupo > lote
        $leyBase = $elementoEnum === ElementoQuimicoValorizacion::Oro
            ? ($grupo ? (float) ($grupo->ley_oro_cierre ?? 0) : (float) ($lote->ley_oro ?? 0))
            : ($grupo ? (float) ($grupo->ley_plata_cierre ?? 0) : (float) ($lote->ley_plata ?? 0));

        $leyManual = $elementoEnum === ElementoQuimicoValorizacion::Oro
            ? (float) ($det['ley_oro_manual'] ?? 0)
            : (float) ($det['ley_plata_manual'] ?? 0);

        if ($leyManual > 0) {
            $ley = $leyManual;
        } elseif (isset($det['ley'])) {
            $ley = (float) $det['ley'];
        } else {
            $ley = $leyBase;
        }

        $factor = (isset($det['factor']) && $det['factor'] !== '' && $det['factor'] !== null)
            ? (float) $det['factor']
            : self::FACTOR_DEFAULT;

        if ($esSinValor) {
            return [
                'es_sin_valor_comercial' => true,
                'elemento' => $elementoEnum->value,
                'ley' => $ley,
                'ley_base' => $leyBase,
                'ley_humedad' => $leyHumedad,
                'tms_ton' => $tmsTon,
                'inter' => 0.0,
                'des_inter' => 0.0,
                'recuperacion' => 0.0,
                'maquila' => 0.0,
                'consumo' => 0.0,
                'factor' => $factor,
                'ptn' => 0.0,
                'monto_penalidad' => 0.0,
                'monto_flete' => 0.0,
                'descuento' => 0.0,
                'subtotal_sin_descuento' => 0.0,
                'subtotal' => 0.0,
            ];
        }

        $inter = (float) ($det['inter'] ?? 0);
        $desInter = (float) ($det['des_inter'] ?? 0);
        $recuperacion = (float) ($det['recuperacion'] ?? 0);
        $recFraccion = $recuperacion / 100.0;
        $maquila = (float) ($det['maquila'] ?? 0);
        $consumo = (float) ($det['consumo'] ?? 0);
        $montoPenalidad = (float) ($det['monto_penalidad'] ?? 0);
        $montoFlete = (float) ($det['monto_flete'] ?? 0);

        $ptn = ((($inter - $desInter) * $ley * $recFraccion) - $maquila - $consumo - $montoPenalidad - $montoFlete) * $factor;
        $subtotal = $ptn * $tmsTon;

        return [
            'es_sin_valor_comercial' => false,
            'elemento' => $elementoEnum->value,
            'ley' => $ley,
            'ley_base' => $leyBase,
            'ley_humedad' => $leyHumedad,
            'tms_ton' => $tmsTon,
            'inter' => $inter,
            'des_inter' => $desInter,
            'recuperacion' => $recuperacion,
            'maquila' => $maquila,
            'consumo' => $consumo,
            'factor' => $factor,
            'ptn' => $ptn,
            'monto_penalidad' => $montoPenalidad,
            'monto_flete' => $montoFlete,
            'descuento' => 0.0,
            'subtotal_sin_descuento' => $subtotal,
            'subtotal' => $subtotal,
        ];
    }

    /**
     * Validar límites máximos (10 lotes distintos / 20 detalles) y duplicados por (lote, elemento).
     *
     * @param  array<int, array<string,mixed>>  $detalles
     *
     * @throws Exception
     */
    private static function validarLimitesYDuplicados(array $detalles): void
    {
        if (empty($detalles)) {
            throw new Exception('Debe incluir al menos un lote en la valorización.');
        }

        if (count($detalles) > self::MAX_DETALLES) {
            throw new Exception(
                'Solo se permite un máximo de '.self::MAX_DETALLES.' ítems (elementos Oro/Plata) por valorización.'
            );
        }

        $lotesUnicos = [];
        $combinaciones = [];
        foreach ($detalles as $det) {
            $idLote = (int) ($det['id_lote_mineral'] ?? 0);
            $elemento = (string) ($det['elemento_quimico'] ?? '');
            if ($idLote <= 0) {
                throw new Exception('Cada detalle debe referenciar un lote mineral válido.');
            }
            $lotesUnicos[$idLote] = true;
            $clave = "{$idLote}_{$elemento}";
            if (isset($combinaciones[$clave])) {
                throw new Exception("El lote #{$idLote} tiene el elemento {$elemento} duplicado en la misma valorización.");
            }
            $combinaciones[$clave] = true;
        }

        if (count($lotesUnicos) > self::MAX_LOTES) {
            throw new Exception(
                'Solo se puede valorizar un máximo de '.self::MAX_LOTES.' lotes distintos por valorización (hasta '.self::MAX_DETALLES.' ítems entre Oro y Plata).'
            );
        }
    }

    /**
     * Resolver los modelos LoteMineral de los detalles indexados por id_lote_mineral.
     *
     * @param  array<int, array<string,mixed>>  $detalles
     * @return array<int, array{lote: LoteMineral|null, correlativo: string}>
     */
    private static function resolverLotesDetalles(array $detalles): array
    {
        $resueltos = [];
        foreach ($detalles as $det) {
            $idLote = (int) ($det['id_lote_mineral'] ?? 0);
            if ($idLote <= 0 || array_key_exists($idLote, $resueltos)) {
                continue;
            }
            $lote = ValorizacionCompraData::find_lote_mineral($idLote);
            $correlativo = "Lote #{$idLote}";
            if ($lote) {
                if (! empty($lote->correlativo)) {
                    $correlativo = (string) $lote->correlativo;
                } elseif (! empty($lote->numero_correlativo)) {
                    $correlativo = (string) $lote->numero_correlativo;
                }
            }
            $resueltos[$idLote] = ['lote' => $lote, 'correlativo' => $correlativo];
        }

        return $resueltos;
    }

    /**
     * Validar elegibilidad de todos los lotes de la propuesta:
     * - no eliminados, validados, con_valor_comercial definido, peso_neto > 0
     * - guías completas según tenga_particion
     * - no valorizados ni incluidos en otra valorización viva (distinto uuid_grupo)
     *
     * @param  array<int, array<string,mixed>>  $detalles
     * @param  array<int, array{lote: LoteMineral|null, correlativo: string}>  $lotesResueltos
     * @param  int[]  $idsLotesYaEnPropuesta
     *
     * @throws Exception
     */
    private static function validarElegibilidadLotes(
        array $detalles,
        array $lotesResueltos,
        int $idValorizacionActual,
        ?string $uuidGrupoActual,
        array $idsLotesYaEnPropuesta = []
    ): void {
        $validados = [];
        foreach ($detalles as $det) {
            $idLote = (int) ($det['id_lote_mineral'] ?? 0);
            if ($idLote <= 0 || isset($validados[$idLote])) {
                continue;
            }
            $validados[$idLote] = true;

            $res = $lotesResueltos[$idLote] ?? null;
            $lote = $res['lote'] ?? null;
            $correlativo = $res['correlativo'] ?? "Lote #{$idLote}";

            if (! $lote) {
                throw new Exception("El lote mineral ID {$idLote} no fue encontrado.");
            }

            if ($lote->estado === EstadoBase::Eliminado->value) {
                throw new Exception("El lote {$correlativo} se encuentra eliminado y no puede valorizarse.");
            }

            if (! (bool) $lote->esta_validado) {
                throw new Exception("El lote {$correlativo} aún no está validado.");
            }

            if ($lote->con_valor_comercial === null) {
                throw new Exception(
                    "El lote {$correlativo} no tiene definido si tiene o no valor comercial. "
                    .'Defínelo en el módulo de Cierre de Leyes antes de valorizar.'
                );
            }

            if ((float) ($lote->peso_neto ?? 0) <= 0) {
                throw new Exception("El lote {$correlativo} no cuenta con peso neto registrado.");
            }

            $esExistente = in_array($idLote, $idsLotesYaEnPropuesta, true);
            if (! $esExistente && (bool) $lote->esta_valorizado) {
                throw new Exception("El lote {$correlativo} ya se encuentra valorizado.");
            }

            if (! ValorizacionCompraData::lote_tiene_guias_completas($lote)) {
                throw new Exception(
                    (bool) $lote->tiene_particion
                        ? "El lote {$correlativo} tiene particiones sin finalizar o sin guía activa asociada."
                        : "El lote {$correlativo} no cuenta con una guía activa asociada."
                );
            }

            $conflictos = ValorizacionCompraData::elementos_valorizados_en_otra_valorizacion(
                $idLote,
                $idValorizacionActual,
                $uuidGrupoActual
            );
            if (! empty($conflictos)) {
                throw new Exception(
                    "El lote {$correlativo} ya tiene ".implode(' / ', $conflictos).' en otra valorización. '
                    .'Un lote debe valorizarse completo en una sola valorización.'
                );
            }
        }
    }

    /**
     * Auditar ajuste de ley sobre grupo_analisis cuando difiere de la ley de cierre guardada.
     */
    private static function auditarAjusteLeyEnGrupo(
        ?object $grupo,
        ElementoQuimicoValorizacion $elementoEnum,
        float $ley,
        float $leyBase,
        int $idEmpleado,
        string $correlativoStr,
        string $prefijoMotivo
    ): void {
        if (! $grupo || abs($ley - $leyBase) <= 0.0001 || $idEmpleado <= 0) {
            return;
        }
        $campoLey = $elementoEnum === ElementoQuimicoValorizacion::Oro ? 'ley_oro_cierre' : 'ley_plata_cierre';
        $logGrupo = isset($grupo->log_cambios)
            ? (is_array($grupo->log_cambios) ? $grupo->log_cambios : (json_decode((string) $grupo->log_cambios, true) ?? []))
            : [];
        $logGrupo[] = RES_CambiosLog::crear(
            $idEmpleado,
            "{$prefijoMotivo}: Ley {$elementoEnum->value} ajustada para propuesta {$correlativoStr}: {$leyBase} -> {$ley}",
            [
                [
                    'campo_bd' => $campoLey,
                    'campo' => "Ley {$elementoEnum->value}",
                    'valor_anterior' => (string) $leyBase,
                    'valor_nuevo' => (string) $ley,
                ],
            ]
        );
        ValorizacionCompraData::actualizar_grupo_analisis((int) $grupo->id, [
            $campoLey => $ley,
            'log_cambios' => json_encode($logGrupo),
        ]);
    }

    /**
     * Auditar cambios entre detalles anteriores y nuevos en edición.
     *
     * @param  array<int, array<string,mixed>>  $detalles
     * @param  array<int, array{lote: LoteMineral|null, correlativo: string}>  $lotesResueltos
     * @return array{cambios: array<int, array<string,mixed>>, new_total_subtotal: float, old_det_map: array<string, array<string,mixed>>, old_lote_ids: int[]}
     */
    private static function procesarAuditoriaDetallesEdicion(int $idValorizacion, array $detalles, array $lotesResueltos): array
    {
        $oldDetalles = ValorizacionCompraData::get_detalles_by_valorizacion($idValorizacion);
        $oldDetMap = [];
        $oldLoteIds = [];

        foreach ($oldDetalles as $od) {
            $idLote = (int) $od->id_lote_mineral;
            $oldLoteIds[$idLote] = $idLote;
            $lote = $lotesResueltos[$idLote]['lote'] ?? ValorizacionCompraData::find_lote_mineral($idLote);
            $corr = $lote && ! empty($lote->correlativo) ? (string) $lote->correlativo : "Lote #{$idLote}";
            $grupo = $od->id_grupo_analisis
                ? ValorizacionCompraData::get_grupo_analisis((int) $od->id_grupo_analisis)
                : null;
            $key = "{$idLote}_{$od->elemento_quimico->value}";
            $fechaDoc = $od->fecha_documento
                ? (is_string($od->fecha_documento) ? substr($od->fecha_documento, 0, 10) : $od->fecha_documento->format('Y-m-d'))
                : null;

            $oldDetMap[$key] = [
                'correlativo' => $corr,
                'elemento' => $od->elemento_quimico->value,
                'id_grupo_analisis' => $od->id_grupo_analisis ? (int) $od->id_grupo_analisis : null,
                'grupo_nombre' => $grupo->nombre ?? null,
                'inter' => (float) $od->inter,
                'des_inter' => (float) $od->des_inter,
                'recuperacion' => (float) $od->recuperacion,
                'maquila' => (float) $od->maquila,
                'consumo' => (float) $od->consumo,
                'factor' => (float) $od->factor,
                'precio_por_tonelada' => (float) $od->precio_por_tonelada,
                'monto_penalidad' => (float) ($od->monto_penalidad ?? 0),
                'monto_flete' => (float) ($od->monto_flete ?? 0),
                'fecha_documento' => $fechaDoc,
                'subtotal' => (float) $od->subtotal,
                'log_cambios' => $od->log_cambios ?? [],
            ];
        }

        $newDetMap = [];
        $newTotalSubtotal = 0.0;
        foreach ($detalles as $det) {
            $idLote = (int) $det['id_lote_mineral'];
            $lote = $lotesResueltos[$idLote]['lote'] ?? null;
            $corr = $lotesResueltos[$idLote]['correlativo'] ?? "Lote #{$idLote}";
            $elem = (string) $det['elemento_quimico'];
            $key = "{$idLote}_{$elem}";
            $grupo = ! empty($det['id_grupo_analisis'])
                ? ValorizacionCompraData::get_grupo_analisis((int) $det['id_grupo_analisis'])
                : null;

            $newDetMap[$key] = [
                'correlativo' => $corr,
                'elemento' => $elem,
            ];

            if ($lote) {
                $eco = self::calcularEconomiaDetalle($det, $grupo, $lote);
                $newTotalSubtotal += $eco['subtotal'];
            }
        }

        $cambios = [];
        $oldTotalSubtotal = round((float) $oldDetalles->sum('subtotal'), 2);
        if (abs($oldTotalSubtotal - $newTotalSubtotal) > 0.01) {
            $cambios[] = [
                'campo_bd' => 'total_subtotal',
                'campo' => 'Total Valorización',
                'valor_anterior' => '$ '.number_format($oldTotalSubtotal, 2),
                'valor_nuevo' => '$ '.number_format($newTotalSubtotal, 2),
            ];
        }

        foreach ($oldDetMap as $key => $oldInfo) {
            if (! isset($newDetMap[$key])) {
                $cambios[] = [
                    'campo_bd' => 'lote_removido',
                    'campo' => 'Lote en valorización removido',
                    'valor_anterior' => "{$oldInfo['correlativo']} ({$oldInfo['elemento']})",
                    'valor_nuevo' => '—',
                ];
            }
        }

        foreach (array_diff_key($newDetMap, $oldDetMap) as $newInfo) {
            $cambios[] = [
                'campo_bd' => 'lote_agregado',
                'campo' => 'Lote en valorización agregado',
                'valor_anterior' => '—',
                'valor_nuevo' => "{$newInfo['correlativo']} ({$newInfo['elemento']})",
            ];
        }

        return [
            'cambios' => $cambios,
            'new_total_subtotal' => $newTotalSubtotal,
            'old_det_map' => $oldDetMap,
            'old_lote_ids' => array_values($oldLoteIds),
        ];
    }

    /**
     * Construir log_cambios para un detalle durante edición.
     *
     * @param  array<string,mixed>|null  $oldInfo
     * @param  array<string,mixed>  $eco
     * @return array<int, array<string,mixed>>
     */
    private static function construirLogDetalleEdicion(
        ?array $oldInfo,
        string $correlativo,
        string $elemento,
        ?int $idGrupo,
        ?object $grupo,
        array $eco,
        ?string $fechaDocumento,
        int $idEmpleado
    ): array {
        if ($oldInfo === null) {
            return [
                RES_CambiosLog::crear(
                    $idEmpleado,
                    "Lote agregado a la Valorización: {$correlativo} ({$elemento})",
                    [
                        [
                            'campo_bd' => 'lote_agregado',
                            'campo' => 'Lote en valorización agregado',
                            'valor_anterior' => '—',
                            'valor_nuevo' => "{$correlativo} ({$elemento})",
                        ],
                        [
                            'campo_bd' => 'id_grupo_analisis',
                            'campo' => 'Grupo de Análisis',
                            'valor_anterior' => '—',
                            'valor_nuevo' => $grupo->nombre ?? '—',
                        ],
                        [
                            'campo_bd' => 'precio_por_tonelada',
                            'campo' => 'Precio por Tonelada (PTN)',
                            'valor_anterior' => '—',
                            'valor_nuevo' => '$ '.number_format(round((float) $eco['ptn'], 2), 2),
                        ],
                        [
                            'campo_bd' => 'subtotal',
                            'campo' => 'Subtotal de Lote',
                            'valor_anterior' => '—',
                            'valor_nuevo' => '$ '.number_format((float) $eco['subtotal'], 2),
                        ],
                    ]
                ),
            ];
        }

        $cambiosDet = [];
        if (($oldInfo['id_grupo_analisis'] ?? null) !== $idGrupo) {
            $cambiosDet[] = [
                'campo_bd' => 'id_grupo_analisis',
                'campo' => 'Grupo de Análisis',
                'valor_anterior' => $oldInfo['grupo_nombre'] ?? '—',
                'valor_nuevo' => $grupo->nombre ?? '—',
            ];
        }

        if (($oldInfo['fecha_documento'] ?? null) !== $fechaDocumento) {
            $cambiosDet[] = [
                'campo_bd' => 'fecha_documento',
                'campo' => 'Fecha Documento',
                'valor_anterior' => $oldInfo['fecha_documento'] ?? '—',
                'valor_nuevo' => $fechaDocumento ?? '—',
            ];
        }

        $camposMoneda = [
            'inter' => 'Internacional ($/Oz)',
            'des_inter' => 'Descuento Internacional ($/Oz)',
            'maquila' => 'Maquila ($/TMS)',
            'consumo' => 'Consumo ($/TMS)',
            'monto_penalidad' => 'Penalidad ($/TMS)',
            'monto_flete' => 'Flete ($/TMS)',
        ];
        foreach ($camposMoneda as $campo => $label) {
            $oldVal = round((float) ($oldInfo[$campo] ?? 0), 4);
            $newVal = round((float) ($eco[$campo] ?? 0), 4);
            if (abs($oldVal - $newVal) > 0.0001) {
                $cambiosDet[] = [
                    'campo_bd' => $campo,
                    'campo' => $label,
                    'valor_anterior' => '$ '.number_format($oldVal, 2),
                    'valor_nuevo' => '$ '.number_format($newVal, 2),
                ];
            }
        }

        $oldRec = round((float) ($oldInfo['recuperacion'] ?? 0), 4);
        $newRec = round((float) ($eco['recuperacion'] ?? 0), 4);
        if (abs($oldRec - $newRec) > 0.0001) {
            $cambiosDet[] = [
                'campo_bd' => 'recuperacion',
                'campo' => 'Recuperación (%)',
                'valor_anterior' => number_format($oldRec, 2).' %',
                'valor_nuevo' => number_format($newRec, 2).' %',
            ];
        }

        $oldFac = round((float) ($oldInfo['factor'] ?? self::FACTOR_DEFAULT), 5);
        $newFac = round((float) ($eco['factor'] ?? self::FACTOR_DEFAULT), 5);
        if (abs($oldFac - $newFac) > 0.00001) {
            $cambiosDet[] = [
                'campo_bd' => 'factor',
                'campo' => 'Factor de Conversión',
                'valor_anterior' => number_format($oldFac, 5),
                'valor_nuevo' => number_format($newFac, 5),
            ];
        }

        $oldSub = round((float) ($oldInfo['subtotal'] ?? 0), 2);
        $newSub = round((float) ($eco['subtotal'] ?? 0), 2);
        if (abs($oldSub - $newSub) > 0.01) {
            $cambiosDet[] = [
                'campo_bd' => 'subtotal',
                'campo' => 'Subtotal de Lote',
                'valor_anterior' => '$ '.number_format($oldSub, 2),
                'valor_nuevo' => '$ '.number_format($newSub, 2),
            ];
        }

        $logCambiosDetalle = $oldInfo['log_cambios'] ?? [];
        if (! empty($cambiosDet)) {
            $logCambiosDetalle[] = RES_CambiosLog::crear(
                $idEmpleado,
                "Edición de Parámetros de Lote: Lote {$oldInfo['correlativo']} ({$oldInfo['elemento']}): Modificación de parámetros",
                $cambiosDet
            );
        }

        return $logCambiosDetalle;
    }

    /**
     * Sincronizar transacciones de anticipo en edición de valorización.
     *
     * @param  array<int, array<string,mixed>>  $anticiposInput
     *
     * @throws Exception
     */
    private static function sincronizarAnticiposEdicion(
        int $idValorizacion,
        string $numeroCorrelativo,
        TipoPagoValorizacionCompra $tipoPagoEnum,
        array $anticiposInput,
        int $idEmpleadoEdicion
    ): void {
        $transaccionesExistentes = ValorizacionCompraData::get_transacciones_by_valorizacion($idValorizacion);
        $transaccionesPorIdAnticipo = [];
        foreach ($transaccionesExistentes as $t) {
            $transaccionesPorIdAnticipo[$t->id_anticipo_proveedor] = $t;
        }

        $usaAnticipos = in_array($tipoPagoEnum->value, [TipoPagoValorizacionCompra::Anticipo->value, TipoPagoValorizacionCompra::Mixto->value], true)
            && ! empty($anticiposInput);

        if (! $usaAnticipos) {
            foreach ($transaccionesExistentes as $transaccionExistente) {
                $logExistente = $transaccionExistente->log_cambios ?? [];
                if (! is_array($logExistente)) {
                    $logExistente = json_decode((string) $logExistente, true) ?? [];
                }
                $logExistente[] = RES_CambiosLog::crear(
                    $idEmpleadoEdicion,
                    "Eliminación de Asociación: Anticipo removido: tipo de pago cambiado en Valorización {$numeroCorrelativo}",
                    [
                        [
                            'campo_bd' => 'id_valorizacion_compra',
                            'campo' => 'Asociación con Valorización',
                            'valor_anterior' => $numeroCorrelativo,
                            'valor_nuevo' => '—',
                        ],
                    ]
                );
                $transaccionExistente->update(['log_cambios' => $logExistente]);
                $transaccionExistente->delete();
            }

            return;
        }

        $idsAnticiposRecibidos = [];
        foreach ($anticiposInput as $antItem) {
            $anticipo = ValorizacionCompraData::find_anticipo_proveedor((int) $antItem['id_anticipo_proveedor']);
            if (! $anticipo) {
                throw new Exception("Anticipo ID {$antItem['id_anticipo_proveedor']} no encontrado.");
            }
            $idsAnticiposRecibidos[$anticipo->id] = (float) $antItem['monto_retirado'];
        }

        $now = now();

        foreach ($transaccionesExistentes as $transaccionExistente) {
            if (! array_key_exists($transaccionExistente->id_anticipo_proveedor, $idsAnticiposRecibidos)) {
                $logExistente = $transaccionExistente->log_cambios ?? [];
                if (! is_array($logExistente)) {
                    $logExistente = json_decode((string) $logExistente, true) ?? [];
                }
                $logExistente[] = RES_CambiosLog::crear(
                    $idEmpleadoEdicion,
                    "Eliminación de Asociación: Anticipo removido de la Valorización {$numeroCorrelativo}",
                    [
                        [
                            'campo_bd' => 'id_valorizacion_compra',
                            'campo' => 'Asociación con Valorización',
                            'valor_anterior' => $numeroCorrelativo,
                            'valor_nuevo' => '—',
                        ],
                    ]
                );
                $transaccionExistente->update(['log_cambios' => $logExistente]);
                $transaccionExistente->delete();
            }
        }

        foreach ($idsAnticiposRecibidos as $idAnticipoRecibido => $montoRetiradoNuevo) {
            $anticipo = ValorizacionCompraData::find_anticipo_proveedor((int) $idAnticipoRecibido);
            $transaccionPrevia = $transaccionesPorIdAnticipo[$idAnticipoRecibido] ?? null;

            if ($transaccionPrevia) {
                $logExistente = $transaccionPrevia->log_cambios ?? [];
                if (! is_array($logExistente)) {
                    $logExistente = json_decode((string) $logExistente, true) ?? [];
                }

                $cambiosEdicion = [];
                $montoAnterior = (float) $transaccionPrevia->monto_retirado;
                if (abs($montoAnterior - $montoRetiradoNuevo) > 0.0001) {
                    $cambiosEdicion[] = [
                        'campo_bd' => 'monto_retirado',
                        'campo' => 'Monto Retirado',
                        'valor_anterior' => '$ '.number_format($montoAnterior, 2),
                        'valor_nuevo' => '$ '.number_format($montoRetiradoNuevo, 2),
                    ];
                }

                $saldoActualAnticipo = (float) $anticipo->saldo_actual;
                if (abs($montoAnterior - $montoRetiradoNuevo) > 0.0001 && abs((float) $transaccionPrevia->saldo_actual - $saldoActualAnticipo) > 0.0001) {
                    $cambiosEdicion[] = [
                        'campo_bd' => 'saldo_actual',
                        'campo' => 'Saldo Actual',
                        'valor_anterior' => '$ '.number_format((float) $transaccionPrevia->saldo_actual, 2),
                        'valor_nuevo' => '$ '.number_format($saldoActualAnticipo, 2),
                    ];
                }

                if (! empty($cambiosEdicion)) {
                    $logExistente[] = RES_CambiosLog::crear(
                        $idEmpleadoEdicion,
                        "Edición de Transacción de Anticipo: Edición de monto en Valorización {$numeroCorrelativo}",
                        $cambiosEdicion
                    );
                }

                $transaccionPrevia->update([
                    'monto_retirado' => $montoRetiradoNuevo,
                    'saldo_actual' => $saldoActualAnticipo,
                    'log_cambios' => $logExistente,
                ]);
            } else {
                $saldoActualAnticipo = (float) $anticipo->saldo_actual;
                TransaccionAnticipoProveedor::create([
                    'id_anticipo_proveedor' => $anticipo->id,
                    'id_valorizacion_compra' => $idValorizacion,
                    'monto_retirado' => $montoRetiradoNuevo,
                    'saldo_actual' => $saldoActualAnticipo,
                    'log_cambios' => [
                        RES_CambiosLog::crear(
                            $idEmpleadoEdicion,
                            "Asociación de Anticipo a Valorización: Asociación agregada en edición de Valorización {$numeroCorrelativo} - Retiro: \$ ".number_format($montoRetiradoNuevo, 2),
                            [
                                [
                                    'campo_bd' => 'monto_retirado',
                                    'campo' => 'Monto Retirado',
                                    'valor_anterior' => '$ 0.00',
                                    'valor_nuevo' => '$ '.number_format($montoRetiradoNuevo, 2),
                                ],
                                [
                                    'campo_bd' => 'saldo_actual',
                                    'campo' => 'Saldo Actual',
                                    'valor_anterior' => '—',
                                    'valor_nuevo' => '$ '.number_format($saldoActualAnticipo, 2),
                                ],
                                [
                                    'campo_bd' => 'estado',
                                    'campo' => 'Estado Transacción',
                                    'valor_anterior' => '—',
                                    'valor_nuevo' => EstadoTransaccionAnticipo::Pendiente->value,
                                ],
                            ]
                        ),
                    ],
                    'created_at' => $now,
                    'estado' => EstadoTransaccionAnticipo::Pendiente->value,
                ]);
            }
        }
    }

    /**
     * Al aprobar una propuesta de valorización, marca lote_mineral.esta_valorizado = 1
     * y actualiza las leyes (oro, plata, humedad, recuperación) desde el grupo de análisis elegido.
     *
     * @param  iterable<ValorizacionCompraDetalle>  $detalles
     */
    private static function marcarYActualizarLeyesLotesAprobados(iterable $detalles, int $idEmpleado, string $correlativoVal): void
    {
        $lotesDetalles = [];
        foreach ($detalles as $det) {
            $idLote = (int) $det->id_lote_mineral;
            if ($idLote <= 0) {
                continue;
            }
            $lote = ValorizacionCompraData::find_lote_mineral($idLote);
            if (! $lote) {
                continue;
            }
            $lotesDetalles[$idLote][] = [
                'lote' => $lote,
                'detalle' => $det,
            ];
        }

        foreach ($lotesDetalles as $items) {
            $lote = $items[0]['lote'];
            $updateData = ['esta_valorizado' => 1];
            $cambiosLote = [];
            $nombresGrupos = [];

            if (! (bool) $lote->esta_valorizado) {
                $cambiosLote[] = [
                    'campo_bd' => 'esta_valorizado',
                    'campo' => 'Estado Valorización',
                    'valor_anterior' => '0',
                    'valor_nuevo' => '1',
                ];
            }

            foreach ($items as $item) {
                $det = $item['detalle'];
                if (empty($det->id_grupo_analisis)) {
                    continue;
                }
                $grupo = ValorizacionCompraData::get_grupo_analisis((int) $det->id_grupo_analisis);
                if (! $grupo) {
                    continue;
                }
                $nombresGrupos[] = $grupo->nombre ?? "Grupo {$grupo->numero_correlativo}";
                $elemento = $det->elemento_quimico?->value;

                if ($elemento === ElementoQuimicoValorizacion::Oro->value) {
                    $leyOroVal = round((float) $grupo->ley_oro_cierre, 3);
                    if (abs((float) ($lote->ley_oro ?? 0) - $leyOroVal) > 0.0001) {
                        $cambiosLote[] = [
                            'campo_bd' => 'ley_oro',
                            'campo' => 'Ley Oro',
                            'valor_anterior' => (string) ($lote->ley_oro ?? 0),
                            'valor_nuevo' => (string) $leyOroVal,
                        ];
                    }
                    $updateData['ley_oro'] = $leyOroVal;
                } elseif ($elemento === ElementoQuimicoValorizacion::Plata->value) {
                    $leyPlataVal = round((float) $grupo->ley_plata_cierre, 3);
                    if (abs((float) ($lote->ley_plata ?? 0) - $leyPlataVal) > 0.0001) {
                        $cambiosLote[] = [
                            'campo_bd' => 'ley_plata',
                            'campo' => 'Ley Plata',
                            'valor_anterior' => (string) ($lote->ley_plata ?? 0),
                            'valor_nuevo' => (string) $leyPlataVal,
                        ];
                    }
                    $updateData['ley_plata'] = $leyPlataVal;
                }

                $leyHumedadCierre = (float) $grupo->ley_humedad_cierre;
                if ($leyHumedadCierre <= 0) {
                    $leyHumedadCierre = ValorizacionCompraData::promedio_ley_analisis_grupo(
                        (int) $det->id_grupo_analisis,
                        'ley_humedad'
                    );
                }
                if ($leyHumedadCierre > 0 && ! isset($updateData['ley_humedad'])) {
                    $leyHumVal = round($leyHumedadCierre, 3);
                    if (abs((float) ($lote->ley_humedad ?? 0) - $leyHumVal) > 0.0001) {
                        $cambiosLote[] = [
                            'campo_bd' => 'ley_humedad',
                            'campo' => 'Ley Humedad',
                            'valor_anterior' => (string) ($lote->ley_humedad ?? 0),
                            'valor_nuevo' => (string) $leyHumVal,
                        ];
                    }
                    $updateData['ley_humedad'] = $leyHumVal;
                }

                $leyRecuperacionCierre = (float) $grupo->ley_recuperacion_cierre;
                if ($leyRecuperacionCierre <= 0) {
                    $leyRecuperacionCierre = ValorizacionCompraData::promedio_ley_analisis_grupo(
                        (int) $det->id_grupo_analisis,
                        'ley_recuperacion'
                    );
                }
                if ($leyRecuperacionCierre > 0 && ! isset($updateData['ley_recuperacion'])) {
                    $leyRecVal = round($leyRecuperacionCierre, 3);
                    if (abs((float) ($lote->ley_recuperacion ?? 0) - $leyRecVal) > 0.0001) {
                        $cambiosLote[] = [
                            'campo_bd' => 'ley_recuperacion',
                            'campo' => 'Ley Recuperación',
                            'valor_anterior' => (string) ($lote->ley_recuperacion ?? 0),
                            'valor_nuevo' => (string) $leyRecVal,
                        ];
                    }
                    $updateData['ley_recuperacion'] = $leyRecVal;
                }
            }

            if (! empty($cambiosLote)) {
                $logLote = $lote->log_cambios ?? [];
                if (! is_array($logLote)) {
                    $logLote = json_decode((string) $logLote, true) ?? [];
                }
                $strGrupos = ! empty($nombresGrupos) ? implode(', ', array_unique($nombresGrupos)) : 'Propuesta aprobada';
                $logLote[] = RES_CambiosLog::crear(
                    $idEmpleado,
                    "Actualización de Leyes por Valorización Aprobada: Lote valorizado y leyes actualizadas desde {$strGrupos} al aprobar valorización {$correlativoVal}",
                    $cambiosLote
                );
                $updateData['log_cambios'] = json_encode($logLote);
            }

            $lote->update($updateData);
        }
    }

    /**
     * Resetea el flag esta_valorizado de los lotes de una valorización anulada/eliminada
     * si ninguna otra valorización viva (Propuesta o Aprobado) utiliza ese lote.
     *
     * @param  iterable<ValorizacionCompraDetalle>  $detalles
     */
    private static function liberarLotesValorizados(int $idValorizacionActual, iterable $detalles): void
    {
        $lotesVistos = [];
        foreach ($detalles as $det) {
            $idLote = (int) $det->id_lote_mineral;
            if ($idLote <= 0 || isset($lotesVistos[$idLote])) {
                continue;
            }
            $lotesVistos[$idLote] = true;

            if (! ValorizacionCompraData::existe_otra_valorizacion_viva_con_lote($idLote, $idValorizacionActual)) {
                ValorizacionCompraData::desmarcar_lote_mineral_valorizado($idLote);
            }
        }
    }

    /**
     * Desmarca tiene_propuesta_oro / tiene_propuesta_plata de los grupos de análisis
     * únicamente si ninguna otra valorización viva utiliza ese grupo+elemento.
     *
     * @param  iterable<ValorizacionCompraDetalle>  $detalles
     */
    private static function liberarGruposAnalisis(int $idValorizacionActual, iterable $detalles): void
    {
        foreach ($detalles as $det) {
            if (! $det->id_grupo_analisis) {
                continue;
            }
            $elemento = $det->elemento_quimico?->value;
            if (! in_array($elemento, [ElementoQuimicoValorizacion::Oro->value, ElementoQuimicoValorizacion::Plata->value], true)) {
                continue;
            }
            $existeOtra = ValorizacionCompraData::existe_otra_valorizacion_viva_con_grupo_analisis(
                (int) $det->id_grupo_analisis,
                $elemento,
                $idValorizacionActual
            );
            if (! $existeOtra) {
                $flag = $elemento === ElementoQuimicoValorizacion::Oro->value
                    ? 'tiene_propuesta_oro'
                    : 'tiene_propuesta_plata';
                ValorizacionCompraData::desmarcar_grupo_analisis((int) $det->id_grupo_analisis, $flag);
            }
        }
    }

    /**
     * Determinar si un lote de mineral fue cerrado sin valor comercial
     */
    private static function loteEsSinValorComercial(?LoteMineral $lote): bool
    {
        if (! $lote) {
            return false;
        }
        if ($lote->con_valor_comercial === null) {
            return true;
        }

        return $lote->con_valor_comercial === 0 || $lote->con_valor_comercial === false || $lote->con_valor_comercial === '0';
    }

    /**
     * Verifica que la recuperación de cada detalle no supere el máximo permitido
     * por la condición comercial aplicada.
     *
     * @param  array<int, array<string,mixed>>  $detalles
     * @return array<string,mixed>|null
     */
    private static function validarRecuperacionMaxima(array $detalles): ?array
    {
        $idsCondicion = [];
        foreach ($detalles as $det) {
            $idCondicion = $det['id_condicion_comercial'] ?? null;
            if ($idCondicion !== null && $idCondicion !== '') {
                $idsCondicion[(int) $idCondicion] = true;
            }
        }

        if (empty($idsCondicion)) {
            return null;
        }

        $condiciones = CondicionComercialProveedor::query()
            ->whereIn('id', array_keys($idsCondicion))
            ->get()
            ->keyBy('id');

        foreach ($detalles as $det) {
            $idCondicion = $det['id_condicion_comercial'] ?? null;
            if ($idCondicion === null || $idCondicion === '') {
                continue;
            }

            $condicion = $condiciones->get((int) $idCondicion);
            if (! $condicion) {
                continue;
            }

            $maximo = (float) $condicion->recuperacion;
            $recuperacion = (float) ($det['recuperacion'] ?? 0);

            if ($maximo > 0 && $recuperacion > $maximo) {
                return ApiResponse::error(
                    sprintf(
                        'La recuperación (%s) supera el máximo de la condición comercial (%s).',
                        number_format($recuperacion, 3, '.', ''),
                        number_format($maximo, 3, '.', '')
                    ),
                    422
                );
            }
        }

        return null;
    }
}
