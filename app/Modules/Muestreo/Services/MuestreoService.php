<?php

namespace App\Modules\Muestreo\Services;

use App\Models\LoteMineral;
use App\Modules\Muestreo\Data\MuestreoData;
use App\Shared\Enums\_Generic\EstadoBase;
use App\Shared\Responses\_Generic\RES_CambiosLog;
use App\Shared\Responses\ApiResponse;
use Illuminate\Support\Facades\DB;

class MuestreoService
{
    /**
     * Listado de lotes pendientes de muestreo.
     *
     * @param  array{fecha_inicio?: string|null, fecha_fin?: string|null}  $filtros
     */
    public static function get_lotes(array $filtros): array
    {
        return ApiResponse::success(
            MuestreoData::get_lotes_pendientes($filtros),
            'Lotes pendientes de muestreo obtenidos correctamente'
        );
    }

    /**
     * Detalle de un lote de muestreo, con sus particiones activas.
     */
    public static function get_lote(int $id): array
    {
        $lote = MuestreoData::get_lote_by_id($id);

        if (! $lote) {
            return ApiResponse::error('No se encontró el lote.', 404);
        }

        return ApiResponse::success($lote);
    }

    /**
     * Verificar si un correlativo (o cualquiera de sus particiones derivadas)
     * ya está en uso por otro lote activo.
     */
    public static function verificar_correlativo(string $correlativo, int $idLoteExcluir): array
    {
        $corr = strtoupper(trim($correlativo));
        $conflicto = null;

        if ($corr !== '') {
            if (MuestreoData::existe_correlativo($corr, $idLoteExcluir)) {
                $conflicto = $corr;
            } else {
                $particiones = MuestreoData::get_particiones_de_lote($idLoteExcluir);
                foreach ($particiones as $p) {
                    $corrParticion = $corr.'-'.$p->particion;
                    if (MuestreoData::existe_correlativo($corrParticion, $idLoteExcluir)) {
                        $conflicto = $corrParticion;
                        break;
                    }
                }
            }
        }

        return ApiResponse::success([
            'correlativo' => $corr,
            'en_uso' => $conflicto !== null,
            'conflicto' => $conflicto,
        ]);
    }

    /**
     * Confirmar el muestreo de un lote o de una partición.
     *
     * Define el tipo de producto y el tipo de mineral, y consolida el
     * correlativo (el usuario puede mantenerlo o corregirlo). Al confirmar:
     *  - la partición (o el lote sin particiones) queda `con_codigo_temporal = 0`
     *    y `muestreo_confirmado = 1`,
     *  - el tipo de producto y el tipo de mineral se guardan en el LOTE PADRE,
     *  - el correlativo del padre se realinea en todas sus particiones
     *    (`{correlativo}-{letra}`),
     *  - cuando todas las particiones del padre quedan confirmadas, el padre
     *    también pasa a `con_codigo_temporal = 0` y `muestreo_confirmado = 1`,
     *  - el cambio queda registrado en `log_cambios`.
     *
     * @param  array{tipo_producto: string, tipo_mineral: string, correlativo: string, numero_correlativo?: int|null, fecha_muestreo?: string|null}  $data
     */
    public static function confirmar_muestreo(int $idLote, ?int $idParticion, int $idEmpleado, array $data): array
    {
        $lote = LoteMineral::find($idLote);

        if (! $lote) {
            return ApiResponse::error('No se encontró el lote.', 404);
        }

        $estadoLote = $lote->estado instanceof EstadoBase ? $lote->estado->value : $lote->estado;
        if ($estadoLote !== EstadoBase::Activo->value) {
            return ApiResponse::error('El lote no está activo.', 422);
        }

        $particiones = MuestreoData::get_particiones_de_lote($idLote);

        // Partición a confirmar (null = el propio lote).
        $particion = null;
        if ($idParticion !== null) {
            foreach ($particiones as $p) {
                if ((int) $p->id === $idParticion) {
                    $particion = $p;
                    break;
                }
            }

            if ($particion === null) {
                return ApiResponse::error('No se encontró la partición indicada.', 404);
            }

            if ($particion->muestreo_confirmado) {
                return ApiResponse::error('El muestreo de esta partición ya fue confirmado.', 422);
            }
        } else {
            $hayParticionesPendientes = ! empty(array_filter(
                $particiones,
                static fn ($p) => ! $p->muestreo_confirmado
            ));
            if (! $lote->con_codigo_temporal && $lote->muestreo_confirmado && ! $hayParticionesPendientes) {
                return ApiResponse::error('El muestreo de este lote ya fue confirmado.', 422);
            }
        }

        $correlativo = strtoupper(trim((string) ($data['correlativo'] ?? '')));
        if ($correlativo === '') {
            return ApiResponse::error('El correlativo es obligatorio.', 422);
        }

        $numeroCorrelativo = array_key_exists('numero_correlativo', $data) && $data['numero_correlativo'] !== null
            ? (int) $data['numero_correlativo']
            : null;

        $tipoProducto = (string) $data['tipo_producto'];
        $tipoMineral = (string) $data['tipo_mineral'];

        $tieneFechaMuestreo = array_key_exists('fecha_muestreo', $data);
        $fechaMuestreo = null;
        if ($tieneFechaMuestreo) {
            $rawFecha = $data['fecha_muestreo'];
            if ($rawFecha !== null && trim((string) $rawFecha) !== '') {
                $timestamp = strtotime((string) $rawFecha);
                if ($timestamp === false) {
                    return ApiResponse::error('La fecha de muestreo no es válida.', 422);
                }
                $fechaMuestreo = date('Y-m-d', $timestamp);
            }
        }

        try {
            DB::transaction(function () use ($lote, $particion, $particiones, $idEmpleado, $tipoProducto, $tipoMineral, $correlativo, $numeroCorrelativo, $tieneFechaMuestreo, $fechaMuestreo) {
                $cambios = [];
                $updateLote = [
                    'tipo_producto' => $tipoProducto,
                    'tipo_mineral' => $tipoMineral,
                    'correlativo' => $correlativo,
                    'numero_correlativo' => $numeroCorrelativo,
                ];

                if ($lote->tipo_producto !== $tipoProducto) {
                    $cambios[] = [
                        'campo_bd' => 'tipo_producto',
                        'campo' => 'Tipo de producto',
                        'valor_anterior' => $lote->tipo_producto ?? '— (vacío)',
                        'valor_nuevo' => $tipoProducto,
                    ];
                }

                if ($lote->tipo_mineral !== $tipoMineral) {
                    $cambios[] = [
                        'campo_bd' => 'tipo_mineral',
                        'campo' => 'Tipo de mineral',
                        'valor_anterior' => $lote->tipo_mineral ?? '— (vacío)',
                        'valor_nuevo' => $tipoMineral,
                    ];
                }

                if ($lote->correlativo !== $correlativo) {
                    $cambios[] = [
                        'campo_bd' => 'correlativo',
                        'campo' => 'Correlativo del lote',
                        'valor_anterior' => $lote->correlativo,
                        'valor_nuevo' => $correlativo,
                    ];
                }

                $numeroAnterior = $lote->numero_correlativo !== null ? (int) $lote->numero_correlativo : null;
                if ($numeroAnterior !== $numeroCorrelativo) {
                    $cambios[] = [
                        'campo_bd' => 'numero_correlativo',
                        'campo' => 'N° correlativo',
                        'valor_anterior' => $numeroAnterior ?? '— (vacío)',
                        'valor_nuevo' => $numeroCorrelativo ?? '— (vacío)',
                    ];
                }

                if ($tieneFechaMuestreo) {
                    $fechaAnterior = $lote->fecha_muestreo !== null && trim((string) $lote->fecha_muestreo) !== ''
                        ? substr(trim((string) $lote->fecha_muestreo), 0, 10)
                        : null;
                    $updateLote['fecha_muestreo'] = $fechaMuestreo;

                    if ($fechaAnterior !== $fechaMuestreo) {
                        $cambios[] = [
                            'campo_bd' => 'fecha_muestreo',
                            'campo' => 'Fecha de muestreo',
                            'valor_anterior' => $fechaAnterior ?? '— (vacío)',
                            'valor_nuevo' => $fechaMuestreo ?? '— (vacío)',
                        ];
                    }
                }

                $cambios[] = [
                    'campo_bd' => 'con_codigo_temporal',
                    'campo' => 'Código temporal',
                    'valor_anterior' => $lote->con_codigo_temporal ? 'Sí' : 'No',
                    'valor_nuevo' => 'No',
                ];

                $cambios[] = [
                    'campo_bd' => 'muestreo_confirmado',
                    'campo' => 'Muestreo confirmado',
                    'valor_anterior' => $lote->muestreo_confirmado ? 'Sí' : 'No',
                    'valor_nuevo' => 'Sí',
                ];

                // El correlativo del padre se propaga a TODAS sus particiones activas.
                MuestreoData::actualizar_correlativos_particiones((int) $lote->id, $correlativo);

                if ($particion !== null) {
                    // Se confirma SOLO la partición elegida.
                    MuestreoData::confirmar_particion((int) $particion->id);

                    // Si todas las particiones del padre quedaron confirmadas, el padre
                    // también se consolida.
                    if (MuestreoData::contar_particiones_pendientes((int) $lote->id) === 0) {
                        $updateLote['con_codigo_temporal'] = false;
                        $updateLote['muestreo_confirmado'] = true;
                    }
                } else {
                    // El LOTE PADRE engloba a sus particiones: al confirmarlo
                    // se confirman todas.
                    MuestreoData::confirmar_todas_particiones((int) $lote->id);
                    $updateLote['con_codigo_temporal'] = false;
                    $updateLote['muestreo_confirmado'] = true;
                }

                $log = $lote->log_cambios ?? [];
                if (! is_array($log)) {
                    $decoded = json_decode((string) $log, true);
                    $log = is_array($decoded) ? $decoded : [];
                }
                $log[] = RES_CambiosLog::crear($idEmpleado, 'Confirmación de muestreo', $cambios);
                $updateLote['log_cambios'] = json_encode($log);

                MuestreoData::actualizar_lote((int) $lote->id, $updateLote);
            });
        } catch (\Throwable $e) {
            return ApiResponse::error('Error al confirmar el muestreo: '.$e->getMessage(), 500);
        }

        $loteActualizado = MuestreoData::get_lote_by_id($idLote);

        return ApiResponse::success($loteActualizado, 'Muestreo confirmado correctamente.');
    }
}
