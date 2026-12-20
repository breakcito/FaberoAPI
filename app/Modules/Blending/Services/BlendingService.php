<?php

namespace App\Modules\Blending\Services;

use App\Models\Blending;
use App\Models\BlendingDetalle;
use App\Models\LoteMineral;
use App\Modules\Blending\Data\BlendingData;
use App\Shared\Enums\_Generic\Periodo;
use App\Shared\Helpers\ArchivoHelper;
use App\Shared\Helpers\CorrelativoHelper;
use App\Shared\Responses\_Generic\RES_CambiosLog;
use Exception;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class BlendingService
{
    /**
     * Validar que todos los ítems de detalle pertenezcan a la misma empresa.
     * Si no se puede resolver la empresa de un ítem, se omite defensivamente.
     *
     * @param  array<int, array<string, mixed>>  $items
     */
    private static function validar_misma_empresa(array $items): void
    {
        $empresas = [];
        foreach ($items as $item) {
            $idLote = ! empty($item['id_lote_mineral']) ? (int) $item['id_lote_mineral'] : null;
            $idRebl = ! empty($item['id_reblending']) ? (int) $item['id_reblending'] : null;
            $empresa = BlendingData::resolver_empresa_item($idLote, $idRebl);
            if ($empresa !== null) {
                $empresas[$empresa] = true;
            }
        }
        if (count($empresas) > 1) {
            throw new Exception(
                'Todos los lotes y blendings seleccionados deben pertenecer a la misma empresa. '
                .'Se detectaron '.count($empresas).' empresas distintas en la selección.'
            );
        }
    }

    /**
     * Resolver `numero_particion` para una fila nueva de `blending_detalle`.
     */
    private static function resolver_numero_particion(
        ?int $idLoteMineral,
        ?int $idReblending,
        float $pesoTomado,
        float $pesoActualOrigen,
    ): ?int {
        $max = BlendingData::get_max_numero_particion($idLoteMineral, $idReblending);
        if ($max !== null) {
            return $max + 1;
        }

        if (abs($pesoTomado - $pesoActualOrigen) < 0.0001) {
            return null;
        }

        return 1;
    }

    /**
     * Clave única para identificar el origen de un detalle (`lote:ID` o `reblending:ID`).
     */
    private static function clave_origen(?int $idLoteMineral, ?int $idReblending): string
    {
        if ($idLoteMineral !== null && $idLoteMineral > 0) {
            return "lote:{$idLoteMineral}";
        }

        return "reblending:{$idReblending}";
    }

    /**
     * Ajustar atómicamente `peso_actual` de un lote o reblending.
     * Un `$delta` positivo descuenta stock; negativo devuelve stock.
     *
     * @return float Peso actual previo al ajuste.
     */
    private static function ajustar_stock_origen(
        ?int $idLoteMineral,
        ?int $idReblending,
        float $delta,
    ): float {
        if ($idLoteMineral !== null) {
            $lm = LoteMineral::where('id', $idLoteMineral)->lockForUpdate()->first();
            if (! $lm) {
                throw new Exception("El lote con ID {$idLoteMineral} no fue encontrado.");
            }
            $disp = (float) ($lm->peso_actual ?? $lm->peso_neto);
            if ($delta > 0 && $delta > $disp + 0.0001) {
                throw new Exception("El peso solicitado ({$delta} kg) supera el disponible del lote {$lm->correlativo} ({$disp} kg).");
            }
            $lm->peso_actual = round(max(0, $disp - $delta), 2);
            $lm->save();

            return $disp;
        }

        $reb = Blending::where('id', $idReblending)->lockForUpdate()->first();
        if (! $reb) {
            throw new Exception("El blending con ID {$idReblending} no fue encontrado.");
        }
        $disp = (float) $reb->peso_actual;
        if ($delta > 0 && $delta > $disp + 0.0001) {
            throw new Exception("El peso solicitado ({$delta} kg) supera el disponible del blending {$reb->correlativo} ({$disp} kg).");
        }
        $reb->peso_actual = round(max(0, $disp - $delta), 2);
        $reb->save();

        return $disp;
    }

    /**
     * Calcular totales y leyes ponderadas por TMS a partir de los detalles actuales.
     *
     * @param  array<int, object>  $detalles
     * @return array{total_tmh: float, total_tms: float, ley_oro: float, ley_plata: float, ley_humedad: float, ley_recuperacion: float}
     */
    private static function calcular_leyes_desde_detalles(array $detalles): array
    {
        $totalTMH = 0.0;
        $totalTMS = 0.0;
        $sumAuTMS = 0.0;
        $sumAgTMS = 0.0;
        $sumRecTMS = 0.0;
        $humedades = [];

        foreach ($detalles as $d) {
            $pesoTomado = (float) $d->peso_tomado;
            $leyHumedad = (float) $d->ley_humedad;
            $leyOro = (float) $d->ley_oro;
            $leyPlata = (float) $d->ley_plata;
            $leyRec = (float) ($d->ley_recuperacion ?? 0);

            $tms = $pesoTomado * (1 - $leyHumedad / 100);
            $totalTMH += $pesoTomado;
            $totalTMS += $tms;
            $sumAuTMS += ($tms * $leyOro);
            $sumAgTMS += ($tms * $leyPlata);
            $sumRecTMS += ($tms * $leyRec);
            $humedades[] = $leyHumedad;
        }

        return [
            'total_tmh' => $totalTMH,
            'total_tms' => $totalTMS,
            'ley_oro' => $totalTMS > 0 ? ($sumAuTMS / $totalTMS) : 0.0,
            'ley_plata' => $totalTMS > 0 ? ($sumAgTMS / $totalTMS) : 0.0,
            'ley_humedad' => ! empty($humedades) ? (array_sum($humedades) / count($humedades)) : 0.0,
            'ley_recuperacion' => $totalTMS > 0 ? ($sumRecTMS / $totalTMS) : 0.0,
        ];
    }

    /**
     * Obtener los lotes y blendings disponibles para mezclas.
     *
     * @return array<int, object>
     */
    public function get_disponibles(?int $idProveedor = null, ?int $idEmpresa = null): array
    {
        return BlendingData::get_disponibles($idProveedor, $idEmpresa);
    }

    /**
     * Listar todos los blendings.
     *
     * @return array<int, array<string, mixed>>
     */
    public function get_blendings(?string $fechaInicio = null, ?string $fechaFin = null): array
    {
        return BlendingData::get_blendings($fechaInicio, $fechaFin);
    }

    /**
     * Obtener un blending por ID.
     */
    public function get_blending(int $id): ?object
    {
        return BlendingData::get_blending_by_id($id);
    }

    /**
     * Crear un nuevo blending con sus detalles y descontar pesos de origen.
     *
     * @param  array<string, mixed>  $data
     * @param  array<int, mixed>  $archivos
     */
    public function crear_blending(array $data, int $idEmpleadoRegistro, array $archivos = []): object
    {
        return DB::transaction(function () use ($data, $idEmpleadoRegistro, $archivos) {
            $detalles = $data['detalles'] ?? [];
            if (empty($detalles) || ! is_array($detalles)) {
                throw new Exception('Debe incluir al menos un lote o blending para la mezcla.');
            }

            self::validar_misma_empresa($detalles);

            $evidenciasGuardadas = [];
            if (! empty($archivos)) {
                $evidenciasGuardadas = ArchivoHelper::guardarArchivos('blending', $archivos);
            }

            $correlativoInfo = CorrelativoHelper::generar(
                tabla: 'blending',
                prefijo: 'BL',
                filtros: [],
                longitudCeros: 3,
                reseteo: Periodo::Anual,
                columnaFecha: 'created_at'
            );

            $hasLeyRecuperacion = BlendingData::tiene_columna_ley_recuperacion();
            $vistos = [];

            $totalTMH = 0.0;
            $totalTMS = 0.0;
            $sumAuTMS = 0.0;
            $sumAgTMS = 0.0;
            $sumRecTMS = 0.0;
            $humedades = [];
            $detallesProcesados = [];

            foreach ($detalles as $item) {
                $idLoteMineral = ! empty($item['id_lote_mineral']) ? (int) $item['id_lote_mineral'] : null;
                $idReblending = ! empty($item['id_reblending']) ? (int) $item['id_reblending'] : null;
                $pesoTomado = (float) ($item['peso_tomado'] ?? 0);

                if ($pesoTomado <= 0) {
                    throw new Exception('El peso a tomar debe ser mayor a 0.');
                }

                if ($idLoteMineral === null && $idReblending === null) {
                    throw new Exception('Cada ítem debe especificar un lote o blending de origen.');
                }

                $clave = self::clave_origen($idLoteMineral, $idReblending);
                if (isset($vistos[$clave])) {
                    throw new Exception('No se permiten lotes o blendings duplicados en la mezcla.');
                }
                $vistos[$clave] = true;

                $pesoActualOrigen = 0.0;
                $leyOro = 0.0;
                $leyPlata = 0.0;
                $leyHumedad = 0.0;
                $leyRecuperacion = 0.0;

                if ($idLoteMineral !== null) {
                    $loteMineral = LoteMineral::where('id', $idLoteMineral)->lockForUpdate()->first();
                    if (! $loteMineral) {
                        throw new Exception("El lote con ID {$idLoteMineral} no fue encontrado.");
                    }

                    $pesoActualOrigen = (float) ($loteMineral->peso_actual ?? $loteMineral->peso_neto);
                    if ($pesoTomado > $pesoActualOrigen + 0.0001) {
                        throw new Exception("El peso a tomar ({$pesoTomado} kg) supera el peso disponible del lote ({$pesoActualOrigen} kg).");
                    }

                    $leyOro = (float) $loteMineral->ley_oro;
                    $leyPlata = (float) $loteMineral->ley_plata;
                    $leyHumedad = (float) $loteMineral->ley_humedad;
                    $leyRecuperacion = (float) ($loteMineral->ley_recuperacion ?? 0);

                    $loteMineral->peso_actual = round(max(0, $pesoActualOrigen - $pesoTomado), 2);
                    $loteMineral->save();
                } else {
                    $origBlending = Blending::where('id', $idReblending)->lockForUpdate()->first();
                    if (! $origBlending) {
                        throw new Exception("El blending con ID {$idReblending} no fue encontrado.");
                    }

                    $pesoActualOrigen = (float) $origBlending->peso_actual;
                    if ($pesoTomado > $pesoActualOrigen + 0.0001) {
                        throw new Exception("El peso a tomar ({$pesoTomado} kg) supera el peso disponible del blending ({$pesoActualOrigen} kg).");
                    }

                    $leyOro = (float) $origBlending->ley_oro;
                    $leyPlata = (float) $origBlending->ley_plata;
                    $leyHumedad = (float) $origBlending->ley_humedad;
                    $leyRecuperacion = $hasLeyRecuperacion && $origBlending->ley_recuperacion !== null
                        ? (float) $origBlending->ley_recuperacion
                        : BlendingData::calcular_ley_recuperacion_blending($idReblending, $hasLeyRecuperacion);

                    $origBlending->peso_actual = round(max(0, $pesoActualOrigen - $pesoTomado), 2);
                    $origBlending->save();
                }

                $tmsTomado = round($pesoTomado * (1 - $leyHumedad / 100), 4);

                $totalTMH += $pesoTomado;
                $totalTMS += $tmsTomado;
                $sumAuTMS += ($tmsTomado * $leyOro);
                $sumAgTMS += ($tmsTomado * $leyPlata);
                $sumRecTMS += ($tmsTomado * $leyRecuperacion);
                $humedades[] = $leyHumedad;

                $detallesProcesados[] = [
                    'id_lote_mineral' => $idLoteMineral,
                    'id_reblending' => $idReblending,
                    'peso_actual' => $pesoActualOrigen,
                    'peso_tomado' => $pesoTomado,
                    'numero_particion' => self::resolver_numero_particion(
                        $idLoteMineral,
                        $idReblending,
                        $pesoTomado,
                        $pesoActualOrigen,
                    ),
                    'created_at' => now(),
                ];
            }

            $promedioHumedad = ! empty($humedades) ? (array_sum($humedades) / count($humedades)) : 0.0;
            $leyOroFinal = ($totalTMS > 0) ? ($sumAuTMS / $totalTMS) : 0.0;
            $leyPlataFinal = ($totalTMS > 0) ? ($sumAgTMS / $totalTMS) : 0.0;
            $leyRecuperacionFinal = ($totalTMS > 0) ? ($sumRecTMS / $totalTMS) : 0.0;

            // Empresa por defecto Fabero si no llega id_empresa.
            $idEmpresaFinal = ! empty($data['id_empresa'])
                ? (int) $data['id_empresa']
                : BlendingData::obtener_id_empresa_fabero();

            $insertData = [
                'id_empleado_registro' => $idEmpleadoRegistro,
                'id_empresa' => $idEmpresaFinal,
                'correlativo' => $correlativoInfo['correlativo'],
                'numero_correlativo' => $correlativoInfo['numero_correlativo'],
                'fecha_hora_blending' => $data['fecha_hora_blending'] ?? now(),
                'evidencias' => ! empty($evidenciasGuardadas) ? json_encode($evidenciasGuardadas) : null,
                'observacion' => $data['observacion'] ?? null,
                'notas' => $data['notas'] ?? null,
                'esta_confirmado' => 0,
                'peso_neto' => round($totalTMH, 2),
                'peso_actual' => round($totalTMH, 2),
                'ley_oro' => round($leyOroFinal, 3),
                'ley_plata' => round($leyPlataFinal, 3),
                'ley_humedad' => round($promedioHumedad, 3),
                'log_cambios' => null,
                'created_at' => now(),
            ];

            if ($hasLeyRecuperacion) {
                $insertData['ley_recuperacion'] = round($leyRecuperacionFinal, 3);
            }

            $idBlending = Blending::insertGetId($insertData);

            foreach ($detallesProcesados as &$dp) {
                $dp['id_blending'] = $idBlending;
            }
            unset($dp);

            BlendingDetalle::insert($detallesProcesados);

            return BlendingData::get_blending_by_id($idBlending);
        });
    }

    /**
     * Confirmar un blending para bloquear ediciones posteriores.
     */
    public function confirmar_blending(int $idBlending, int $idEmpleado): object
    {
        return DB::transaction(function () use ($idBlending, $idEmpleado) {
            $blending = Blending::where('id', $idBlending)->lockForUpdate()->first();
            if (! $blending) {
                throw new Exception('El blending no existe.');
            }

            if ((bool) $blending->esta_confirmado) {
                throw new Exception('El blending ya se encuentra confirmado.');
            }

            $fechaConfirmacion = now();
            $blending->esta_confirmado = 1;
            $blending->id_empleado_confirma = $idEmpleado;
            $blending->fecha_hora_confirmacion = $fechaConfirmacion;

            $logCambios = is_string($blending->log_cambios)
                ? json_decode($blending->log_cambios, true)
                : ($blending->log_cambios ?? []);
            if (! is_array($logCambios)) {
                $logCambios = [];
            }

            $logCambios[] = RES_CambiosLog::crear($idEmpleado, 'Confirmación de Blending', [
                [
                    'campo_bd' => 'esta_confirmado',
                    'campo' => 'Estado',
                    'valor_anterior' => 'Borrador',
                    'valor_nuevo' => 'Confirmado',
                ],
                [
                    'campo_bd' => 'fecha_hora_confirmacion',
                    'campo' => 'Fecha de Confirmación',
                    'valor_anterior' => null,
                    'valor_nuevo' => $fechaConfirmacion->format('Y-m-d H:i:s'),
                ],
            ]);

            $blending->log_cambios = $logCambios;
            $blending->save();

            return BlendingData::get_blending_by_id($idBlending);
        });
    }

    /**
     * Editar metadata y detalles de un blending (solo si no está confirmado
     * ni usado en ningún despacho no anulado).
     *
     * Soporta reconciliación completa vía `detalles` (modificar pesos, agregar y
     * quitar lotes/reblendings) y mantiene compatibilidad con `adiciones`.
     *
     * @param  array<string, mixed>  $data
     * @param  array<int, mixed>  $archivos
     */
    public function editar_blending(int $idBlending, array $data, int $idEmpleado, array $archivos = []): object
    {
        return DB::transaction(function () use ($idBlending, $data, $idEmpleado, $archivos) {
            $blending = Blending::where('id', $idBlending)->lockForUpdate()->first();
            if (! $blending) {
                throw new Exception('El blending no existe.');
            }

            if ((bool) $blending->esta_confirmado) {
                throw new Exception('No se puede editar un blending confirmado.');
            }

            if (BlendingData::esta_usado_en_despacho($idBlending)) {
                throw new Exception('No se puede editar un blending que ya está siendo utilizado en un despacho activo.');
            }

            $hasLeyRecuperacion = BlendingData::tiene_columna_ley_recuperacion();
            $logCambios = is_string($blending->log_cambios)
                ? json_decode($blending->log_cambios, true)
                : ($blending->log_cambios ?? []);
            if (! is_array($logCambios)) {
                $logCambios = [];
            }

            $cambios = [];
            $recalcularLeyes = false;
            $leyRecuperacionAnterior = $hasLeyRecuperacion && $blending->ley_recuperacion !== null
                ? (float) $blending->ley_recuperacion
                : BlendingData::calcular_ley_recuperacion_blending($idBlending, $hasLeyRecuperacion);

            // 1. Metadata: fecha, observación, notas, evidencias
            if (! empty($data['fecha_hora_blending'])) {
                $fechaAnteriorStr = $blending->fecha_hora_blending
                    ? Carbon::parse($blending->fecha_hora_blending)->format('Y-m-d H:i:s')
                    : '';
                $fechaNuevaStr = Carbon::parse($data['fecha_hora_blending'])->format('Y-m-d H:i:s');

                if ($fechaAnteriorStr !== $fechaNuevaStr) {
                    $cambios[] = [
                        'campo_bd' => 'fecha_hora_blending',
                        'campo' => 'Fecha y Hora',
                        'valor_anterior' => $fechaAnteriorStr,
                        'valor_nuevo' => $fechaNuevaStr,
                    ];
                    $blending->fecha_hora_blending = $data['fecha_hora_blending'];
                }
            }

            if (array_key_exists('observacion', $data) && $data['observacion'] !== $blending->observacion) {
                $cambios[] = [
                    'campo_bd' => 'observacion',
                    'campo' => 'Observación',
                    'valor_anterior' => $blending->observacion,
                    'valor_nuevo' => $data['observacion'],
                ];
                $blending->observacion = $data['observacion'];
            }

            if (array_key_exists('notas', $data) && $data['notas'] !== $blending->notas) {
                $cambios[] = [
                    'campo_bd' => 'notas',
                    'campo' => 'Notas',
                    'valor_anterior' => $blending->notas,
                    'valor_nuevo' => $data['notas'],
                ];
                $blending->notas = $data['notas'];
            }

            if (array_key_exists('evidencias_existentes', $data)) {
                $evidenciasGuardadas = is_array($data['evidencias_existentes'])
                    ? $data['evidencias_existentes']
                    : (json_decode((string) $data['evidencias_existentes'], true) ?? []);
            } else {
                $evidenciasGuardadas = isset($blending->evidencias)
                    ? (is_array($blending->evidencias) ? $blending->evidencias : (json_decode((string) $blending->evidencias, true) ?? []))
                    : [];
            }

            $nombresNuevos = $data['nombres_evidencias_nuevas'] ?? [];
            if (! empty($archivos)) {
                $nuevasEvidencias = ArchivoHelper::guardarArchivos('blending', $archivos);
                $evidenciasGuardadas = array_merge($evidenciasGuardadas, $nuevasEvidencias);
                if (empty($nombresNuevos)) {
                    $nombresNuevos = array_column($nuevasEvidencias, 'nombre_original');
                }
            }

            $blending->evidencias = $evidenciasGuardadas;

            $nombresEliminados = $data['nombres_evidencias_eliminadas'] ?? [];
            if (! empty($nombresNuevos) || ! empty($nombresEliminados)) {
                $cambios[] = [
                    'campo_bd' => 'evidencias',
                    'campo' => 'Evidencias Adjuntas',
                    'valor_anterior' => ! empty($nombresEliminados) ? ('Eliminado(s): '.implode(', ', $nombresEliminados)) : 'Sin cambios',
                    'valor_nuevo' => ! empty($nombresNuevos) ? ('Agregado(s): '.implode(', ', $nombresNuevos)) : 'Sin cambios',
                ];
            }

            // 2. Reconciliación completa de detalles (agregar, quitar, modificar peso)
            if (array_key_exists('detalles', $data) && is_array($data['detalles'])) {
                $nuevosDetalles = $data['detalles'];
                if (empty($nuevosDetalles)) {
                    throw new Exception('El blending debe mantener al menos un lote o reblending.');
                }

                self::validar_misma_empresa($nuevosDetalles);

                $actuales = BlendingDetalle::where('id_blending', $idBlending)->lockForUpdate()->get();
                $actualesMap = [];
                foreach ($actuales as $detActual) {
                    $key = self::clave_origen(
                        $detActual->id_lote_mineral !== null ? (int) $detActual->id_lote_mineral : null,
                        $detActual->id_reblending !== null ? (int) $detActual->id_reblending : null,
                    );
                    $actualesMap[$key] = $detActual;
                }

                $nuevosMap = [];
                foreach ($nuevosDetalles as $item) {
                    $idLote = ! empty($item['id_lote_mineral']) ? (int) $item['id_lote_mineral'] : null;
                    $idRebl = ! empty($item['id_reblending']) ? (int) $item['id_reblending'] : null;
                    $pesoTomado = (float) ($item['peso_tomado'] ?? 0);

                    if ($idLote === null && $idRebl === null) {
                        throw new Exception('Cada ítem debe especificar un lote o blending de origen.');
                    }
                    if ($idRebl !== null && $idRebl === $idBlending) {
                        throw new Exception('Un blending no puede contenerse a sí mismo.');
                    }
                    if ($pesoTomado <= 0) {
                        throw new Exception('El peso a tomar debe ser mayor a 0.');
                    }

                    $key = self::clave_origen($idLote, $idRebl);
                    if (isset($nuevosMap[$key])) {
                        throw new Exception('No se permiten lotes o blendings duplicados en la mezcla.');
                    }

                    $nuevosMap[$key] = [
                        'id_lote_mineral' => $idLote,
                        'id_reblending' => $idRebl,
                        'peso_tomado' => $pesoTomado,
                    ];
                }

                $huboCambiosDetalle = false;
                $agregados = 0;
                $eliminados = 0;
                $modificados = 0;

                // 2a. Eliminar quitados y devolver su peso al origen
                foreach ($actualesMap as $key => $detActual) {
                    if (! isset($nuevosMap[$key])) {
                        self::ajustar_stock_origen(
                            $detActual->id_lote_mineral !== null ? (int) $detActual->id_lote_mineral : null,
                            $detActual->id_reblending !== null ? (int) $detActual->id_reblending : null,
                            -(float) $detActual->peso_tomado,
                        );
                        $detActual->delete();
                        $eliminados++;
                        $huboCambiosDetalle = true;
                    }
                }

                // 2b. Modificar existentes y agregar nuevos
                foreach ($nuevosMap as $key => $nuevoItem) {
                    if (isset($actualesMap[$key])) {
                        $detActual = $actualesMap[$key];
                        $pesoAnterior = (float) $detActual->peso_tomado;
                        $delta = $nuevoItem['peso_tomado'] - $pesoAnterior;
                        if (abs($delta) > 0.0001) {
                            self::ajustar_stock_origen(
                                $nuevoItem['id_lote_mineral'],
                                $nuevoItem['id_reblending'],
                                $delta,
                            );
                            $detActual->peso_tomado = $nuevoItem['peso_tomado'];
                            $detActual->save();
                            $modificados++;
                            $huboCambiosDetalle = true;
                        }
                    } else {
                        $pesoActualOrigen = self::ajustar_stock_origen(
                            $nuevoItem['id_lote_mineral'],
                            $nuevoItem['id_reblending'],
                            $nuevoItem['peso_tomado'],
                        );
                        BlendingDetalle::create([
                            'id_blending' => $idBlending,
                            'id_lote_mineral' => $nuevoItem['id_lote_mineral'],
                            'id_reblending' => $nuevoItem['id_reblending'],
                            'peso_actual' => $pesoActualOrigen,
                            'peso_tomado' => $nuevoItem['peso_tomado'],
                            'numero_particion' => self::resolver_numero_particion(
                                $nuevoItem['id_lote_mineral'],
                                $nuevoItem['id_reblending'],
                                $nuevoItem['peso_tomado'],
                                $pesoActualOrigen,
                            ),
                            'created_at' => now(),
                        ]);
                        $agregados++;
                        $huboCambiosDetalle = true;
                    }
                }

                if ($huboCambiosDetalle) {
                    $resumen = [];
                    if ($agregados > 0) {
                        $resumen[] = "{$agregados} agregado(s)";
                    }
                    if ($modificados > 0) {
                        $resumen[] = "{$modificados} modificado(s)";
                    }
                    if ($eliminados > 0) {
                        $resumen[] = "{$eliminados} quitado(s)";
                    }
                    $cambios[] = [
                        'campo_bd' => 'detalles',
                        'campo' => 'Composición de Lotes',
                        'valor_anterior' => count($actualesMap).' ítem(s)',
                        'valor_nuevo' => count($nuevosMap).' ítem(s) ('.implode(', ', $resumen).')',
                    ];
                    $recalcularLeyes = true;
                }
            } elseif (! empty($data['adiciones']) && is_array($data['adiciones'])) {
                // 3. Compatibilidad con adiciones incrementales
                $detallesExistentes = BlendingData::get_origenes_detalle_blending($idBlending);
                self::validar_misma_empresa([...$detallesExistentes, ...$data['adiciones']]);

                foreach ($data['adiciones'] as $item) {
                    $idDetalle = ! empty($item['id_detalle']) ? (int) $item['id_detalle'] : null;
                    $idLoteMineral = ! empty($item['id_lote_mineral']) ? (int) $item['id_lote_mineral'] : null;
                    $idReblending = ! empty($item['id_reblending']) ? (int) $item['id_reblending'] : null;
                    $pesoAdicional = (float) ($item['peso_adicional'] ?? 0);

                    if ($pesoAdicional <= 0.0001) {
                        continue;
                    }
                    if ($idReblending !== null && $idReblending === $idBlending) {
                        throw new Exception('Un blending no puede contenerse a sí mismo.');
                    }

                    if ($idDetalle !== null) {
                        $detalle = BlendingDetalle::where('id', $idDetalle)->where('id_blending', $idBlending)->lockForUpdate()->first();
                        if (! $detalle) {
                            throw new Exception("El detalle de blending {$idDetalle} no fue encontrado.");
                        }
                        self::ajustar_stock_origen(
                            $detalle->id_lote_mineral !== null ? (int) $detalle->id_lote_mineral : null,
                            $detalle->id_reblending !== null ? (int) $detalle->id_reblending : null,
                            $pesoAdicional,
                        );
                        $detalle->peso_tomado = (float) $detalle->peso_tomado + $pesoAdicional;
                        $detalle->save();
                    } else {
                        if ($idLoteMineral === null && $idReblending === null) {
                            throw new Exception('Debe especificar un lote o blending para la adición.');
                        }
                        $pesoActualOrigen = self::ajustar_stock_origen($idLoteMineral, $idReblending, $pesoAdicional);
                        BlendingDetalle::create([
                            'id_blending' => $idBlending,
                            'id_lote_mineral' => $idLoteMineral,
                            'id_reblending' => $idReblending,
                            'peso_actual' => $pesoActualOrigen,
                            'peso_tomado' => $pesoAdicional,
                            'numero_particion' => self::resolver_numero_particion(
                                $idLoteMineral,
                                $idReblending,
                                $pesoAdicional,
                                $pesoActualOrigen,
                            ),
                            'created_at' => now(),
                        ]);
                    }
                    $recalcularLeyes = true;
                }
            }

            // Backfill de empresa si era null (legacy)
            if ($blending->id_empresa === null) {
                $blending->id_empresa = BlendingData::obtener_id_empresa_fabero();
            }

            // 4. Recalcular peso y leyes ponderadas si cambió la composición
            if ($recalcularLeyes) {
                $todosDetalles = BlendingData::get_detalles_by_blending_id($idBlending);
                $calculados = self::calcular_leyes_desde_detalles($todosDetalles);

                $pesoNetoAnterior = (float) $blending->peso_neto;
                $pesoActualAnterior = (float) $blending->peso_actual;
                $pesoConsumido = max(0.0, $pesoNetoAnterior - $pesoActualAnterior);

                $nuevoPesoNeto = round($calculados['total_tmh'], 2);
                if ($nuevoPesoNeto < $pesoConsumido - 0.0001) {
                    throw new Exception(
                        "El peso total ({$nuevoPesoNeto} kg) no puede ser menor al peso ya consumido en otros blendings ({$pesoConsumido} kg)."
                    );
                }
                $nuevoPesoActual = round(max(0.0, $nuevoPesoNeto - $pesoConsumido), 2);

                if (abs($nuevoPesoNeto - $pesoNetoAnterior) > 0.001) {
                    $cambios[] = [
                        'campo_bd' => 'peso_neto',
                        'campo' => 'Peso Neto (kg)',
                        'valor_anterior' => round($pesoNetoAnterior, 2),
                        'valor_nuevo' => $nuevoPesoNeto,
                    ];
                    $cambios[] = [
                        'campo_bd' => 'peso_actual',
                        'campo' => 'Peso Actual (kg)',
                        'valor_anterior' => round($pesoActualAnterior, 2),
                        'valor_nuevo' => $nuevoPesoActual,
                    ];
                    $blending->peso_neto = $nuevoPesoNeto;
                    $blending->peso_actual = $nuevoPesoActual;
                }

                if (abs($calculados['ley_oro'] - (float) $blending->ley_oro) > 0.0001) {
                    $cambios[] = [
                        'campo_bd' => 'ley_oro',
                        'campo' => 'Ley Au (Oro)',
                        'valor_anterior' => round((float) $blending->ley_oro, 3),
                        'valor_nuevo' => round($calculados['ley_oro'], 3),
                    ];
                    $blending->ley_oro = round($calculados['ley_oro'], 3);
                }

                if (abs($calculados['ley_plata'] - (float) $blending->ley_plata) > 0.0001) {
                    $cambios[] = [
                        'campo_bd' => 'ley_plata',
                        'campo' => 'Ley Ag (Plata)',
                        'valor_anterior' => round((float) $blending->ley_plata, 3),
                        'valor_nuevo' => round($calculados['ley_plata'], 3),
                    ];
                    $blending->ley_plata = round($calculados['ley_plata'], 3);
                }

                if (abs($calculados['ley_humedad'] - (float) $blending->ley_humedad) > 0.0001) {
                    $cambios[] = [
                        'campo_bd' => 'ley_humedad',
                        'campo' => 'Humedad (%)',
                        'valor_anterior' => round((float) $blending->ley_humedad, 3),
                        'valor_nuevo' => round($calculados['ley_humedad'], 3),
                    ];
                    $blending->ley_humedad = round($calculados['ley_humedad'], 3);
                }

                if ($hasLeyRecuperacion) {
                    $nuevaRec = round($calculados['ley_recuperacion'], 3);
                    if (abs($nuevaRec - $leyRecuperacionAnterior) > 0.0001) {
                        $cambios[] = [
                            'campo_bd' => 'ley_recuperacion',
                            'campo' => 'Recuperación (%)',
                            'valor_anterior' => round($leyRecuperacionAnterior, 3),
                            'valor_nuevo' => $nuevaRec,
                        ];
                    }
                    $blending->ley_recuperacion = $nuevaRec;
                }
            }

            if (! empty($cambios)) {
                $logCambios[] = RES_CambiosLog::crear($idEmpleado, 'Edición de Blending', $cambios);
                $blending->log_cambios = $logCambios;
            }

            $blending->save();

            return BlendingData::get_blending_by_id($idBlending);
        });
    }
}
