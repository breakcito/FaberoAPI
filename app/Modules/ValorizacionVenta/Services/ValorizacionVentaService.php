<?php

namespace App\Modules\ValorizacionVenta\Services;

use App\Models\Cliente;
use App\Models\CondicionComercialCliente;
use App\Models\Empresa;
use App\Models\ValorizacionVenta;
use App\Models\ValorizacionVentaDetalle;
use App\Modules\ValorizacionVenta\Data\ValorizacionVentaData;
use App\Shared\Enums\_Generic\ElementoQuimicoValorizacion;
use App\Shared\Enums\_Generic\Periodo;
use App\Shared\Enums\ValorizacionVenta\EstadoValorizacionVenta;
use App\Shared\Helpers\ArchivoHelper;
use App\Shared\Helpers\CorrelativoHelper;
use App\Shared\Responses\ApiResponse;
use Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class ValorizacionVentaService
{
    private const FACTOR_DEFAULT = 1.10231;

    /**
     * Listar valorizaciones de venta
     */
    public static function listar_valorizaciones(?int $idPlanta = null): array
    {
        $data = ValorizacionVentaData::get_valorizaciones($idPlanta);

        return ApiResponse::success($data, 'Valorizaciones obtenidas correctamente.');
    }

    /**
     * Obtener una valorización por ID
     */
    public static function obtener_valorizacion(int $id): array
    {
        $data = ValorizacionVentaData::get_valorizacion_by_id($id);
        if (! $data) {
            return ApiResponse::error('Valorización no encontrada.');
        }

        return ApiResponse::success($data, 'Valorización obtenida correctamente.');
    }

    /**
     * Crear una nueva valorización en estado Pendiente
     *
     * @param  array<string,mixed>  $data
     * @param  \Illuminate\Http\UploadedFile[]  $archivos
     */
    public static function crear_valorizacion(array $data, array $archivos = []): array
    {
        $errorRecuperacion = self::validarRecuperacionMaxima($data['detalles'] ?? []);
        if ($errorRecuperacion !== null) {
            return $errorRecuperacion;
        }

        try {
            return DB::transaction(function () use ($data, $archivos) {
                $correlativoRes = CorrelativoHelper::generar(
                    tabla: 'valorizacion_venta',
                    prefijo: 'VV',
                    filtros: [],
                    longitudCeros: 5,
                    reseteo: Periodo::Anual
                );

                $correlativoStr = (string) $correlativoRes['correlativo'];
                $numeroCorrelativo = (string) $correlativoRes['numero_correlativo'];

                $evidenciasGuardadas = ! empty($archivos)
                    ? ArchivoHelper::guardarArchivos('valorizaciones_venta', $archivos)
                    : [];

                $idEmpresa = ! empty($data['id_empresa']) ? (int) $data['id_empresa'] : null;
                if (! $idEmpresa) {
                    $fabero = Empresa::where('razon_social', 'like', '%Fabero%')->first() ?? Empresa::first();
                    $idEmpresa = $fabero ? (int) $fabero->id : null;
                }

                $valorizacion = ValorizacionVenta::create([
                    'id_planta' => (int) $data['id_planta'],
                    'id_empresa' => $idEmpresa,
                    'id_empleado_registro' => (int) $data['id_empleado_registro'],
                    'numero_correlativo' => $numeroCorrelativo,
                    'correlativo' => $correlativoStr,
                    'fecha_hora_valorizacion' => $data['fecha_hora_valorizacion'] ?? null,
                    'codigo' => $data['codigo'] ?? null,
                    'evidencias' => ! empty($evidenciasGuardadas) ? array_values($evidenciasGuardadas) : null,
                    'monto_penalidad' => 0,
                    'monto_flete' => 0,
                    'created_at' => now(),
                    'estado' => EstadoValorizacionVenta::Pendiente->value,
                ]);

                // Guardar Detalles de despacho_detalle
                $detallesCreados = [];
                foreach ($data['detalles'] as $det) {
                    $idDespachoDetalle = (int) ($det['id_despacho_detalle'] ?? $det['id_distribucion_detalle'] ?? 0);
                    $dd = ValorizacionVentaData::find_despacho_detalle_con_planta($idDespachoDetalle);
                    if (! $dd) {
                        throw new Exception("El item de despacho ID {$idDespachoDetalle} no fue encontrado.");
                    }

                    $codPreliminar = $dd['codigo_interno'] ?? $dd['codigo_preliminar'] ?? "ID #{$idDespachoDetalle}";

                    // Validaciones para poder valorizar:
                    $totalDist = (int) ($dd['total_distribuciones'] ?? 0);
                    $totalValidas = (int) ($dd['total_distribuciones_validas'] ?? 0);
                    if ($totalDist === 0 || $totalDist !== $totalValidas) {
                        throw new Exception("El item {$codPreliminar} no puede valorizarse: no todas sus distribuciones han llegado al cliente o no tienen peso neto.");
                    }

                    $pesoTomado = (float) $dd['peso_tomado'];
                    $pesoDistribuidoTotal = (float) ($dd['peso_distribuido_total'] ?? 0);
                    if (abs($pesoDistribuidoTotal - $pesoTomado) > 0.01) {
                        throw new Exception("El item {$codPreliminar} no puede valorizarse: no ha sido distribuido en su totalidad (peso distribuido: {$pesoDistribuidoTotal} kg vs peso tomado: {$pesoTomado} kg).");
                    }

                    $elementoEnum = ElementoQuimicoValorizacion::tryFrom($det['elemento_quimico']) ?? ElementoQuimicoValorizacion::Oro;
                    $esOro = $elementoEnum === ElementoQuimicoValorizacion::Oro;

                    if ($esOro) {
                        if (empty($dd['ley_oro_final_confirmada'])) {
                            throw new Exception("La ley final de Oro no está confirmada para el item {$codPreliminar}.");
                        }
                        if (! empty($dd['esta_valorizado_oro'])) {
                            throw new Exception("El item {$codPreliminar} ya se encuentra valorizado para Oro.");
                        }
                        $ley = (float) $dd['ley_oro_final'];
                    } else {
                        if (empty($dd['ley_plata_final_confirmada'])) {
                            throw new Exception("La ley final de Plata no está confirmada para el item {$codPreliminar}.");
                        }
                        if (! empty($dd['esta_valorizado_plata'])) {
                            throw new Exception("El item {$codPreliminar} ya se encuentra valorizado para Plata.");
                        }
                        $ley = (float) $dd['ley_plata_final'];
                    }

                    $calc = self::calcularDetalleVenta($det, $dd, $ley);

                    $nuevoDetalle = ValorizacionVentaDetalle::create([
                        'id_valorizacion_venta' => $valorizacion->id,
                        'id_despacho_detalle' => $idDespachoDetalle,
                        'id_condicion_comercial' => ! empty($det['id_condicion_comercial']) ? (int) $det['id_condicion_comercial'] : null,
                        'id_valor_elemento_quimico' => ! empty($det['id_valor_elemento_quimico']) ? (int) $det['id_valor_elemento_quimico'] : null,
                        'elemento_quimico' => $elementoEnum->value,
                        'inter' => $calc['inter'],
                        'des_inter' => $calc['des_inter'],
                        'recuperacion' => $calc['recuperacion'],
                        'maquila' => $calc['maquila'],
                        'consumo' => $calc['consumo'],
                        'factor' => $calc['factor'],
                        'precio_por_tonelada' => $calc['precio_por_tonelada'],
                        'subtotal' => $calc['subtotal'],
                        'log_cambios' => [],
                    ]);

                    ValorizacionVentaData::actualizar_cargos_detalle(
                        (int) $nuevoDetalle->id,
                        $calc['monto_flete'],
                        $calc['monto_penalidad']
                    );

                    $detallesCreados[] = $nuevoDetalle;
                }

                // Prender flags esta_valorizado_X de despacho_detalle para los detalles recién creados
                self::marcarDespachoDetallesValorizados($detallesCreados);

                $valDetalle = ValorizacionVentaData::get_valorizacion_by_id($valorizacion->id);

                return ApiResponse::success($valDetalle, 'Valorización de venta creada correctamente en estado Pendiente.');
            });
        } catch (Exception $e) {
            return ApiResponse::error('Error al crear valorización: '.$e->getMessage());
        }
    }

    /**
     * Editar una valorización existente en estado Pendiente
     *
     * @param  array<string,mixed>  $data
     * @param  \Illuminate\Http\UploadedFile[]  $archivos
     */
    public static function editar_valorizacion(int $id, array $data, array $archivos = []): array
    {
        $errorRecuperacion = self::validarRecuperacionMaxima($data['detalles'] ?? []);
        if ($errorRecuperacion !== null) {
            return $errorRecuperacion;
        }

        try {
            return DB::transaction(function () use ($id, $data, $archivos) {
                $valorizacion = ValorizacionVentaData::find_model($id);
                if (! $valorizacion) {
                    return ApiResponse::error("Valorización con ID {$id} no encontrada.");
                }

                if ($valorizacion->estado->value !== EstadoValorizacionVenta::Pendiente->value) {
                    return ApiResponse::error('Solo se pueden editar valorizaciones en estado Pendiente.');
                }

                $hasMontoFlete = ValorizacionVentaData::tiene_columna_monto_flete();
                $hasMontoPenalidad = ValorizacionVentaData::tiene_columna_monto_penalidad();

                // 1. Procesar evidencias
                $rawExistentes = $data['evidencias_existentes'] ?? null;
                $evidenciasExistentesRaw = is_array($rawExistentes)
                    ? $rawExistentes
                    : (is_string($rawExistentes) ? (json_decode($rawExistentes, true) ?? []) : []);

                $evidenciasNuevas = ! empty($archivos)
                    ? ArchivoHelper::guardarArchivos('valorizaciones_venta', $archivos)
                    : [];

                $vNueEvidencias = array_values(array_merge($evidenciasExistentesRaw, $evidenciasNuevas));

                $valorizacion->update([
                    'id_planta' => (int) ($data['id_planta'] ?? $valorizacion->id_planta),
                    'id_empresa' => ! empty($data['id_empresa']) ? (int) $data['id_empresa'] : $valorizacion->id_empresa,
                    'codigo' => $data['codigo'] ?? $valorizacion->codigo,
                    'evidencias' => ! empty($vNueEvidencias) ? array_values($vNueEvidencias) : null,
                    'fecha_hora_valorizacion' => $data['fecha_hora_valorizacion'] ?? null,
                    'monto_penalidad' => 0,
                    'monto_flete' => 0,
                ]);

                // Auditoría de cambios a nivel cabecera
                $cambiosCabecera = [];
                $oldIdPlanta = (int) $valorizacion->getOriginal('id_planta');
                $newIdPlanta = (int) ($data['id_planta'] ?? $oldIdPlanta);
                if ($oldIdPlanta !== $newIdPlanta) {
                    $cambiosCabecera[] = [
                        'campo_bd' => 'id_planta',
                        'campo' => 'Planta Destino',
                        'valor_anterior' => self::get_nombre_planta($oldIdPlanta),
                        'valor_nuevo' => self::get_nombre_planta($newIdPlanta),
                    ];
                }

                $oldCodigo = (string) ($valorizacion->getOriginal('codigo') ?? '');
                $newCodigo = (string) ($data['codigo'] ?? $oldCodigo);
                if ($oldCodigo !== $newCodigo) {
                    $cambiosCabecera[] = [
                        'campo_bd' => 'codigo',
                        'campo' => 'Código',
                        'valor_anterior' => $oldCodigo !== '' ? $oldCodigo : '—',
                        'valor_nuevo' => $newCodigo !== '' ? $newCodigo : '—',
                    ];
                }

                // Re-sincronizar detalles
                $oldDetalles = ValorizacionVentaData::get_detalles_models_by_valorizacion($id);
                $oldDetMap = [];
                foreach ($oldDetalles as $od) {
                    $idDespachoDetalle = (int) $od->id_despacho_detalle;
                    $dd = ValorizacionVentaData::find_despacho_detalle_con_planta($idDespachoDetalle);
                    $identificador = self::identificadorDetalleVenta($dd ?? [], $idDespachoDetalle);
                    $key = "{$idDespachoDetalle}_{$od->elemento_quimico->value}";
                    $oldDetMap[$key] = [
                        'identificador' => $identificador,
                        'elemento' => $od->elemento_quimico->value,
                        'inter' => (float) $od->inter,
                        'des_inter' => (float) $od->des_inter,
                        'recuperacion' => (float) $od->recuperacion,
                        'maquila' => (float) $od->maquila,
                        'consumo' => (float) $od->consumo,
                        'monto_flete' => $hasMontoFlete ? (float) ($od->getAttribute('monto_flete') ?? 0) : 0.0,
                        'monto_penalidad' => $hasMontoPenalidad ? (float) ($od->getAttribute('monto_penalidad') ?? 0) : 0.0,
                        'factor' => (float) $od->factor,
                        'precio_por_tonelada' => (float) $od->precio_por_tonelada,
                        'subtotal' => (float) $od->subtotal,
                        'log_cambios' => $od->log_cambios ?? [],
                    ];
                }

                ValorizacionVentaData::delete_detalles_by_valorizacion($id);
                self::liberarDespachoDetallesValorizados($id, $oldDetalles);

                $detallesCreados = [];
                $newDetMap = [];
                foreach ($data['detalles'] as $det) {
                    $idDespachoDetalle = (int) ($det['id_despacho_detalle'] ?? $det['id_distribucion_detalle'] ?? 0);
                    $dd = ValorizacionVentaData::find_despacho_detalle_con_planta($idDespachoDetalle);
                    if (! $dd) {
                        throw new Exception("El item de despacho ID {$idDespachoDetalle} no fue encontrado.");
                    }

                    $codPreliminar = $dd['codigo_interno'] ?? $dd['codigo_preliminar'] ?? "ID #{$idDespachoDetalle}";

                    $totalDist = (int) ($dd['total_distribuciones'] ?? 0);
                    $totalValidas = (int) ($dd['total_distribuciones_validas'] ?? 0);
                    if ($totalDist === 0 || $totalDist !== $totalValidas) {
                        throw new Exception("El item {$codPreliminar} no puede valorizarse: no todas sus distribuciones han llegado al cliente o no tienen peso neto.");
                    }

                    $pesoTomado = (float) $dd['peso_tomado'];
                    $pesoDistribuidoTotal = (float) ($dd['peso_distribuido_total'] ?? 0);
                    if (abs($pesoDistribuidoTotal - $pesoTomado) > 0.01) {
                        throw new Exception("El item {$codPreliminar} no puede valorizarse: no ha sido distribuido en su totalidad (peso distribuido: {$pesoDistribuidoTotal} kg vs peso tomado: {$pesoTomado} kg).");
                    }

                    $elementoEnum = ElementoQuimicoValorizacion::tryFrom($det['elemento_quimico']) ?? ElementoQuimicoValorizacion::Oro;
                    $esOro = $elementoEnum === ElementoQuimicoValorizacion::Oro;

                    if ($esOro) {
                        if (empty($dd['ley_oro_final_confirmada'])) {
                            throw new Exception("La ley final de Oro no está confirmada para el item {$codPreliminar}.");
                        }
                        $ley = (float) $dd['ley_oro_final'];
                    } else {
                        if (empty($dd['ley_plata_final_confirmada'])) {
                            throw new Exception("La ley final de Plata no está confirmada para el item {$codPreliminar}.");
                        }
                        $ley = (float) $dd['ley_plata_final'];
                    }

                    $calc = self::calcularDetalleVenta($det, $dd, $ley);

                    // Auditoría independiente para el detalle
                    $keyDet = "{$idDespachoDetalle}_{$elementoEnum->value}";
                    $identificador = self::identificadorDetalleVenta($dd, $idDespachoDetalle);
                    $newDetMap[$keyDet] = [
                        'identificador' => $identificador,
                        'elemento' => $elementoEnum->value,
                    ];
                    $logCambiosDetalle = [];
                    if (isset($oldDetMap[$keyDet])) {
                        $oldInfo = $oldDetMap[$keyDet];
                        $cambiosDet = [];

                        $fields = [
                            'inter' => ['label' => 'Internacional ($/Oz)', 'fmt' => fn ($v) => '$ '.number_format((float) $v, 2), 'new' => $calc['inter']],
                            'des_inter' => ['label' => 'Descuento Internacional ($/Oz)', 'fmt' => fn ($v) => '$ '.number_format((float) $v, 2), 'new' => $calc['des_inter']],
                            'recuperacion' => ['label' => 'Recuperación (%)', 'fmt' => fn ($v) => number_format((float) $v, 2).' %', 'new' => $calc['recuperacion']],
                            'maquila' => ['label' => 'Maquila ($/TMS)', 'fmt' => fn ($v) => '$ '.number_format((float) $v, 2), 'new' => $calc['maquila']],
                            'consumo' => ['label' => 'Consumo ($/TMS)', 'fmt' => fn ($v) => '$ '.number_format((float) $v, 2), 'new' => $calc['consumo']],
                            'monto_flete' => ['label' => 'Flete ($/TMS)', 'fmt' => fn ($v) => '$ '.number_format((float) $v, 2), 'new' => $calc['monto_flete']],
                            'monto_penalidad' => ['label' => 'Penalidad ($/TMS)', 'fmt' => fn ($v) => '$ '.number_format((float) $v, 2), 'new' => $calc['monto_penalidad']],
                            'factor' => ['label' => 'Factor de Conversión', 'fmt' => fn ($v) => number_format((float) $v, 5), 'new' => $calc['factor']],
                        ];

                        foreach ($fields as $fieldKey => $cfg) {
                            $oldVal = (float) ($oldInfo[$fieldKey] ?? 0);
                            $newRaw = (float) $cfg['new'];
                            $diff = abs($oldVal - $newRaw);
                            if ($diff > 0.0001) {
                                $cambiosDet[] = [
                                    'campo_bd' => $fieldKey,
                                    'campo' => $cfg['label'],
                                    'valor_anterior' => ($cfg['fmt'])($oldVal),
                                    'valor_nuevo' => ($cfg['fmt'])($newRaw),
                                ];
                            }
                        }

                        $oldPtnRound = round((float) ($oldInfo['precio_por_tonelada'] ?? 0), 2);
                        $newPtnRound = round((float) $calc['precio_por_tonelada'], 2);
                        if (abs($oldPtnRound - $newPtnRound) > 0.01) {
                            $cambiosDet[] = [
                                'campo_bd' => 'precio_por_tonelada',
                                'campo' => 'Precio por Tonelada (PTN)',
                                'valor_anterior' => '$ '.number_format($oldPtnRound, 2),
                                'valor_nuevo' => '$ '.number_format($newPtnRound, 2),
                            ];
                        }

                        $oldSubRound = round((float) ($oldInfo['subtotal'] ?? 0), 2);
                        $newSubRound = round((float) $calc['subtotal'], 2);
                        if (abs($oldSubRound - $newSubRound) > 0.01) {
                            $cambiosDet[] = [
                                'campo_bd' => 'subtotal',
                                'campo' => 'Subtotal de Detalle',
                                'valor_anterior' => '$ '.number_format($oldSubRound, 2),
                                'valor_nuevo' => '$ '.number_format($newSubRound, 2),
                            ];
                        }

                        $logCambiosDetalle = $oldInfo['log_cambios'] ?? [];
                        if (! empty($cambiosDet)) {
                            $logCambiosDetalle[] = [
                                'fecha_hora' => now()->toDateTimeString(),
                                'update_at' => now()->toIso8601String(),
                                'id_empleado' => (int) $data['id_empleado_edicion'],
                                'accion' => 'Edición de Parámetros de Detalle',
                                'motivo' => "Detalle {$oldInfo['identificador']} ({$oldInfo['elemento']}): Modificación de parámetros",
                                'cambios' => $cambiosDet,
                            ];
                        }
                    } else {
                        $logCambiosDetalle[] = [
                            'fecha_hora' => now()->toDateTimeString(),
                            'update_at' => now()->toIso8601String(),
                            'id_empleado' => (int) $data['id_empleado_edicion'],
                            'accion' => 'Alta de Detalle',
                            'motivo' => "Detalle {$identificador} ({$elementoEnum->value}) agregado a la Valorización",
                            'cambios' => [
                                [
                                    'campo_bd' => 'detalle_agregado',
                                    'campo' => 'Detalle de valorización agregado',
                                    'valor_anterior' => '—',
                                    'valor_nuevo' => "{$identificador} ({$elementoEnum->value})",
                                ],
                                [
                                    'campo_bd' => 'precio_por_tonelada',
                                    'campo' => 'Precio por Tonelada (PTN)',
                                    'valor_anterior' => '—',
                                    'valor_nuevo' => '$ '.number_format($calc['precio_por_tonelada'], 2),
                                ],
                                [
                                    'campo_bd' => 'subtotal',
                                    'campo' => 'Subtotal de Detalle',
                                    'valor_anterior' => '—',
                                    'valor_nuevo' => '$ '.number_format($calc['subtotal'], 2),
                                ],
                            ],
                        ];
                    }

                    $nuevoDetalle = ValorizacionVentaDetalle::create([
                        'id_valorizacion_venta' => $valorizacion->id,
                        'id_despacho_detalle' => $idDespachoDetalle,
                        'id_condicion_comercial' => ! empty($det['id_condicion_comercial']) ? (int) $det['id_condicion_comercial'] : null,
                        'id_valor_elemento_quimico' => ! empty($det['id_valor_elemento_quimico']) ? (int) $det['id_valor_elemento_quimico'] : null,
                        'elemento_quimico' => $elementoEnum->value,
                        'inter' => $calc['inter'],
                        'des_inter' => $calc['des_inter'],
                        'recuperacion' => $calc['recuperacion'],
                        'maquila' => $calc['maquila'],
                        'consumo' => $calc['consumo'],
                        'factor' => $calc['factor'],
                        'precio_por_tonelada' => $calc['precio_por_tonelada'],
                        'subtotal' => $calc['subtotal'],
                        'log_cambios' => $logCambiosDetalle,
                    ]);

                    ValorizacionVentaData::actualizar_cargos_detalle(
                        (int) $nuevoDetalle->id,
                        $calc['monto_flete'],
                        $calc['monto_penalidad']
                    );

                    $detallesCreados[] = $nuevoDetalle;
                }

                // Prender flags esta_valorizado_X de despacho_detalle para los detalles recién creados
                self::marcarDespachoDetallesValorizados($detallesCreados);

                // Auditoría de cabecera: total de la valorización y altas/bajas de ítems.
                $oldTotalSubtotal = round((float) $oldDetalles->sum('subtotal'), 2);
                $newTotalSubtotal = round(
                    (float) array_sum(array_map(fn ($d) => (float) $d->subtotal, $detallesCreados)),
                    2
                );
                if (abs($oldTotalSubtotal - $newTotalSubtotal) > 0.01) {
                    $cambiosCabecera[] = [
                        'campo_bd' => 'total_subtotal',
                        'campo' => 'Total Valorización',
                        'valor_anterior' => '$ '.number_format($oldTotalSubtotal, 2),
                        'valor_nuevo' => '$ '.number_format($newTotalSubtotal, 2),
                    ];
                }

                foreach ($oldDetMap as $key => $oldInfo) {
                    if (! isset($newDetMap[$key])) {
                        $cambiosCabecera[] = [
                            'campo_bd' => 'detalle_removido',
                            'campo' => 'Detalle de valorización removido',
                            'valor_anterior' => "{$oldInfo['identificador']} ({$oldInfo['elemento']})",
                            'valor_nuevo' => '—',
                        ];
                    }
                }

                foreach ($newDetMap as $key => $newInfo) {
                    if (! isset($oldDetMap[$key])) {
                        $cambiosCabecera[] = [
                            'campo_bd' => 'detalle_agregado',
                            'campo' => 'Detalle de valorización agregado',
                            'valor_anterior' => '—',
                            'valor_nuevo' => "{$newInfo['identificador']} ({$newInfo['elemento']})",
                        ];
                    }
                }

                if (! empty($cambiosCabecera)) {
                    $logCabecera = $valorizacion->log_cambios ?? [];
                    if (! is_array($logCabecera)) {
                        $logCabecera = json_decode((string) $logCabecera, true) ?? [];
                    }
                    $logCabecera[] = [
                        'fecha_hora' => now()->toDateTimeString(),
                        'update_at' => now()->toIso8601String(),
                        'id_empleado' => (int) $data['id_empleado_edicion'],
                        'accion' => 'Edición de Cabecera',
                        'motivo' => ! empty($data['motivo_edicion']) ? trim($data['motivo_edicion']) : 'Edición de Valorización',
                        'cambios' => $cambiosCabecera,
                    ];
                    $valorizacion->update(['log_cambios' => $logCabecera]);
                }

                $valDetalle = ValorizacionVentaData::get_valorizacion_by_id($id);

                return ApiResponse::success($valDetalle, 'Valorización actualizada correctamente.');
            });
        } catch (Exception $e) {
            return ApiResponse::error('Error al actualizar valorización: '.$e->getMessage());
        }
    }

    /**
     * Aprobar una valorización (enciende flags esta_valorizado_X por elemento)
     * y registra el evento en el log_cambios de la cabecera.
     */
    public static function aprobar_valorizacion(int $id, int $idEmpleadoAprobacion): array
    {
        try {
            return DB::transaction(function () use ($id, $idEmpleadoAprobacion) {
                $valorizacion = ValorizacionVentaData::find_model($id);
                if (! $valorizacion) {
                    return ApiResponse::error("Valorización con ID {$id} no encontrada.");
                }

                if ($valorizacion->estado->value !== EstadoValorizacionVenta::Pendiente->value) {
                    return ApiResponse::error('Solo se pueden aprobar valorizaciones que estén en estado Pendiente.');
                }

                self::marcarDespachoDetallesValorizados($valorizacion->detalles);

                $logCambios = $valorizacion->log_cambios ?? [];
                if (! is_array($logCambios)) {
                    $logCambios = json_decode((string) $logCambios, true) ?? [];
                }
                $logCambios[] = [
                    'fecha_hora' => now()->toDateTimeString(),
                    'update_at' => now()->toIso8601String(),
                    'id_empleado' => $idEmpleadoAprobacion,
                    'accion' => 'Aprobación de Valorización',
                    'motivo' => 'Aprobación exitosa de la valorización de venta',
                    'cambios' => [
                        [
                            'campo_bd' => 'estado',
                            'campo' => 'Estado',
                            'valor_anterior' => EstadoValorizacionVenta::Pendiente->value,
                            'valor_nuevo' => EstadoValorizacionVenta::Aprobado->value,
                        ],
                    ],
                ];

                $valorizacion->update([
                    'estado' => EstadoValorizacionVenta::Aprobado->value,
                    'id_empleado_aprobacion' => $idEmpleadoAprobacion,
                    'fecha_hora_aprobacion' => now(),
                    'log_cambios' => $logCambios,
                ]);

                $valDetalle = ValorizacionVentaData::get_valorizacion_by_id($id);

                return ApiResponse::success($valDetalle, 'Valorización aprobada exitosamente.');
            });
        } catch (Exception $e) {
            return ApiResponse::error($e->getMessage());
        }
    }

    /**
     * Anular o eliminar una valorización.
     *
     * Anulación lógica:
     *  - Cambia estado a Anulado.
     *  - Libera flags esta_valorizado_oro/plata en despacho_detalle.
     *  - Registra el evento en log_cambios de la cabecera con motivo, empleado y
     *    timestamp.
     *
     * Eliminación física: borra cabecera y detalles en cascada, libera flags.
     *
     * @param  array<int,\Illuminate\Http\UploadedFile>|\Illuminate\Http\UploadedFile[]  $archivosEvidencia
     */
    public static function anular_valorizacion(
        int $id,
        int $idEmpleadoAnulacion,
        string $motivoAnulacion,
        string $tipoEliminacion = 'logica',
        array $archivosEvidencia = []
    ): array {
        try {
            return DB::transaction(function () use ($id, $idEmpleadoAnulacion, $motivoAnulacion, $tipoEliminacion, $archivosEvidencia) {
                $valorizacion = ValorizacionVentaData::find_model($id);
                if (! $valorizacion) {
                    return ApiResponse::error("Valorización con ID {$id} no encontrada.");
                }

                $detallesIds = $valorizacion->detalles->pluck('id')->all();

                // 1. Validar que ningún detalle esté asociado a un Comprobante de Venta activo
                if (! empty($detallesIds)) {
                    $comprobantesActivos = ValorizacionVentaData::get_comprobantes_activos_por_detalles($detallesIds);

                    if (! empty($comprobantesActivos)) {
                        $codigos = implode(', ', $comprobantesActivos);

                        return ApiResponse::error("No se puede anular ni eliminar la valorización: está vinculada a comprobantes de venta activos ({$codigos}). Debe anular primero los comprobantes en Contabilidad de Venta.");
                    }
                }

                if ($tipoEliminacion === 'fisica') {
                    // 2. En eliminación física, validar que no tenga registros históricos en detalle_comprobante_venta
                    if (! empty($detallesIds) && ValorizacionVentaData::tiene_comprobantes_historicos($detallesIds)) {
                        return ApiResponse::error('No se puede eliminar físicamente la valorización porque tiene comprobantes de venta vinculados en su historial contable. Utilice la anulación lógica.');
                    }

                    // Limpiar evidencias del almacenamiento físico
                    $archivosAEliminar = array_merge(
                        is_array($valorizacion->evidencias) ? $valorizacion->evidencias : [],
                        is_array($valorizacion->evidencias_anulacion) ? $valorizacion->evidencias_anulacion : []
                    );
                    foreach ($archivosAEliminar as $arc) {
                        $pathRelativo = is_array($arc) ? ($arc['path_relativo'] ?? null) : null;
                        if ($pathRelativo) {
                            Storage::disk('public')->delete((string) $pathRelativo);
                        }
                    }

                    $detallesParaLiberar = $valorizacion->detalles;
                    ValorizacionVentaData::delete_detalles_by_valorizacion($id);
                    ValorizacionVentaData::delete_model($valorizacion);

                    self::liberarDespachoDetallesValorizados($id, $detallesParaLiberar);

                    return ApiResponse::success(null, 'Valorización eliminada físicamente de forma permanente.');
                }

                // Eliminación Lógica
                if ($valorizacion->estado->value === EstadoValorizacionVenta::Anulado->value) {
                    return ApiResponse::error('La valorización ya se encuentra en estado Anulado.');
                }

                $estadoAnterior = $valorizacion->estado->value;

                $evidenciasAnulacionGuardadas = ! empty($archivosEvidencia)
                    ? ArchivoHelper::guardarArchivos('valorizaciones_venta/anulaciones', $archivosEvidencia)
                    : [];

                $logCambios = $valorizacion->log_cambios ?? [];
                if (! is_array($logCambios)) {
                    $logCambios = json_decode((string) $logCambios, true) ?? [];
                }
                $logCambios[] = [
                    'fecha_hora' => now()->toDateTimeString(),
                    'update_at' => now()->toIso8601String(),
                    'id_empleado' => $idEmpleadoAnulacion,
                    'accion' => 'Anulación Lógica de Valorización',
                    'motivo' => $motivoAnulacion,
                    'cambios' => [
                        [
                            'campo_bd' => 'estado',
                            'campo' => 'Estado',
                            'valor_anterior' => $estadoAnterior,
                            'valor_nuevo' => EstadoValorizacionVenta::Anulado->value,
                        ],
                        [
                            'campo_bd' => 'motivo_anulacion',
                            'campo' => 'Motivo de Anulación',
                            'valor_anterior' => null,
                            'valor_nuevo' => $motivoAnulacion,
                        ],
                    ],
                ];

                $valorizacion->update([
                    'estado' => EstadoValorizacionVenta::Anulado->value,
                    'id_empleado_anulacion' => $idEmpleadoAnulacion,
                    'fecha_hora_anulacion' => now(),
                    'motivo_anulacion' => $motivoAnulacion,
                    'evidencias_anulacion' => ! empty($evidenciasAnulacionGuardadas) ? array_values($evidenciasAnulacionGuardadas) : null,
                    'log_cambios' => $logCambios,
                ]);

                self::liberarDespachoDetallesValorizados($id, $valorizacion->detalles);

                $valDetalle = ValorizacionVentaData::get_valorizacion_by_id($id);

                return ApiResponse::success($valDetalle, 'Valorización anulada lógicamente correctamente.');
            });
        } catch (Exception $e) {
            return ApiResponse::error('Error al anular valorización: '.$e->getMessage());
        }
    }

    /**
     * Verifica que la recuperación de cada detalle no supere el máximo permitido
     * por la condición comercial aplicada (tabla condicion_comercial_cliente).
     *
     * La recuperación registrada en la condición comercial es el MÁXIMO: en la
     * valorización el operador puede usar un valor menor, nunca mayor. Una
     * condición con recuperación en 0 se interpreta como "sin máximo
     * configurado" y no restringe el valor.
     *
     * @param  array<int, array<string,mixed>>  $detalles
     * @return array<string,mixed>|null Respuesta de error, o null si todo es válido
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

        $condiciones = CondicionComercialCliente::query()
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
                $mensaje = sprintf(
                    'La recuperación (%s) supera el máximo de la condición comercial (%s).',
                    number_format($recuperacion, 3, '.', ''),
                    number_format($maximo, 3, '.', '')
                );

                return ApiResponse::error($mensaje, ['recuperacion' => [$mensaje]]);
            }
        }

        return null;
    }

    /**
     * Marca despacho_detalle como valorizados por su elemento químico (flag independiente).
     *
     * @param  iterable<ValorizacionVentaDetalle>  $detalles
     */
    private static function marcarDespachoDetallesValorizados(iterable $detalles): void
    {
        $porElemento = [];
        foreach ($detalles as $det) {
            $elemento = $det->elemento_quimico?->value ?? (string) $det->elemento_quimico;
            if (! in_array($elemento, ['Oro', 'Plata'], true)) {
                continue;
            }
            $idDespachoDetalle = (int) ($det->id_despacho_detalle ?? 0);
            if ($idDespachoDetalle > 0) {
                $porElemento[$elemento][] = $idDespachoDetalle;
            }
        }

        foreach ($porElemento as $elemento => $idsDetalles) {
            $idsDetalles = array_values(array_unique($idsDetalles));
            $columna = $elemento === 'Oro' ? 'esta_valorizado_oro' : 'esta_valorizado_plata';
            ValorizacionVentaData::actualizar_flag_valorizado_despacho_detalle($columna, $idsDetalles, 1);
        }
    }

    /**
     * Resetea flags esta_valorizado_X de los despacho_detalle de una valorización,
     * siempre que no exista OTRA valorización viva (no anulada) valorizando el mismo
     * par (id_despacho_detalle, elemento).
     *
     * @param  iterable<ValorizacionVentaDetalle>  $detalles
     */
    private static function liberarDespachoDetallesValorizados(int $idValorizacionActual, iterable $detalles): void
    {
        foreach ($detalles as $det) {
            $elemento = $det->elemento_quimico?->value ?? (string) $det->elemento_quimico;
            if (! in_array($elemento, ['Oro', 'Plata'], true)) {
                continue;
            }
            $idDespachoDetalle = (int) ($det->id_despacho_detalle ?? 0);
            if ($idDespachoDetalle <= 0) {
                continue;
            }

            $columna = $elemento === 'Oro' ? 'esta_valorizado_oro' : 'esta_valorizado_plata';

            if (! ValorizacionVentaData::existe_otra_valorizacion_activa_para_detalle($idDespachoDetalle, $elemento, $idValorizacionActual)) {
                ValorizacionVentaData::actualizar_flag_valorizado_despacho_detalle($columna, [$idDespachoDetalle], 0);
            }
        }
    }

    /**
     * Fórmula comercial oficial Oro y Plata (alineada con Valorización Compra):
     * - factor por defecto = 1.10231
     * - TMS = (peso_tomado_kg / 1000) * (1 - ley_humedad / 100)
     * - precio_por_tonelada = (((inter - des_inter) * ley * (recuperacion / 100)) - maquila - consumo - monto_penalidad - monto_flete) * factor
     * - subtotal = round(precio_por_tonelada * TMS, 2)
     *
     * @param  array<string,mixed>  $det
     * @param  array<string,mixed>  $dd
     * @return array{
     *     tms_ton: float,
     *     inter: float,
     *     des_inter: float,
     *     recuperacion: float,
     *     maquila: float,
     *     consumo: float,
     *     monto_penalidad: float,
     *     monto_flete: float,
     *     factor: float,
     *     precio_por_tonelada: float,
     *     subtotal: float
     * }
     */
    private static function calcularDetalleVenta(array $det, array $dd, float $ley): array
    {
        $pesoTomadoKg = (float) ($dd['peso_tomado'] ?? 0);
        $leyHumedad = (float) ($dd['ley_humedad_cliente'] ?? 0);
        $tmsTon = ($pesoTomadoKg / 1000.0) * (1.0 - ($leyHumedad / 100.0));

        $inter = (float) ($det['inter'] ?? 0);
        $desInter = (float) ($det['des_inter'] ?? 0);
        $recuperacion = (float) ($det['recuperacion'] ?? 0);
        $maquila = (float) ($det['maquila'] ?? 0);
        $consumo = (float) ($det['consumo'] ?? 0);
        $montoPenalidad = (float) ($det['monto_penalidad'] ?? 0);
        $montoFlete = (float) ($det['monto_flete'] ?? 0);
        $factor = (isset($det['factor']) && $det['factor'] !== '' && $det['factor'] !== null)
            ? (float) $det['factor']
            : self::FACTOR_DEFAULT;

        $ptn = ((($inter - $desInter) * $ley * ($recuperacion / 100.0)) - $maquila - $consumo - $montoPenalidad - $montoFlete) * $factor;
        $subtotal = round($ptn * $tmsTon, 2);

        return [
            'tms_ton' => $tmsTon,
            'inter' => $inter,
            'des_inter' => $desInter,
            'recuperacion' => $recuperacion,
            'maquila' => $maquila,
            'consumo' => $consumo,
            'monto_penalidad' => $montoPenalidad,
            'monto_flete' => $montoFlete,
            'factor' => $factor,
            'precio_por_tonelada' => round($ptn, 2),
            'subtotal' => $subtotal,
        ];
    }

    private static function get_nombre_planta(int $idPlanta): string
    {
        $p = Cliente::find($idPlanta);

        return $p ? $p->razon_social : "ID #{$idPlanta}";
    }

    /**
     * Identificador legible de un detalle de despacho (código, despacho y
     * lote/blend) para los logs de auditoría.
     *
     * @param  array<string,mixed>  $dd
     */
    private static function identificadorDetalleVenta(array $dd, int $idDespachoDetalle): string
    {
        $partes = [];
        if (! empty($dd['codigo_interno'])) {
            $partes[] = "Int:{$dd['codigo_interno']}";
        }
        if (! empty($dd['codigo_cliente'])) {
            $partes[] = "Cli:{$dd['codigo_cliente']}";
        }
        if (! empty($dd['despacho_correlativo'])) {
            $partes[] = "Despacho:{$dd['despacho_correlativo']}";
        }

        return ! empty($partes) ? implode(' · ', $partes) : "Item Despacho #{$idDespachoDetalle}";
    }
}
