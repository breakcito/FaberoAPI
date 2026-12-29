<?php

namespace App\Modules\ProgramacionDespachos\Services;

use App\Data\TicketBalanzaData;
use App\Modules\ProgramacionDespachos\Data\ProgramacionDespachosData;
use App\Modules\RecepcionUnidades\Data\RecepcionUnidadesData;
use App\Modules\RecepcionUnidades\Services\UnidadesParaPesarNotifier;
use App\Services\EmpresasService;
use App\Shared\Enums\_Generic\EstadoBase;
use App\Shared\Enums\_Generic\EstadoSalida;
use App\Shared\Enums\_Generic\EstadoUnidad;
use App\Shared\Enums\_Generic\Periodo;
use App\Shared\Enums\ProgramacionDespachos\EstadoDistribucion;
use App\Shared\Helpers\CorrelativoHelper;
use App\Shared\Responses\_Generic\RES_CambiosLog;
use App\Shared\Responses\ApiResponse;
use Illuminate\Support\Facades\DB;

class ProgramacionDespachosService
{
    private const PESO_EPSILON = 0.001;

    private const DEFAULT_ID_SUCURSAL = 1; // El Milagro

    /**
     * Listar despachos.
     *
     * @return array<string, mixed>
     */
    public static function get_despachos(?int $idCliente, ?int $idEmpresa, ?string $fechaInicio, ?string $fechaFin): array
    {
        $filtros = [
            'id_cliente' => $idCliente,
            'id_empresa' => $idEmpresa,
            'fecha_inicio' => $fechaInicio,
            'fecha_fin' => $fechaFin,
        ];

        return ApiResponse::success(
            ProgramacionDespachosData::get_despachos($filtros),
            'Despachos consultados correctamente'
        );
    }

    /**
     * Listar items (lotes completos y blendings confirmados completos) disponibles para despachar.
     *
     * @return array<string, mixed>
     */
    public static function get_items_disponibles(?int $idEmpresa = null): array
    {
        return ApiResponse::success(
            ProgramacionDespachosData::get_items_disponibles($idEmpresa),
            'Items disponibles para despacho consultados correctamente'
        );
    }

    /**
     * Detalle completo de un despacho.
     *
     * @return array<string, mixed>
     */
    public static function get_despacho(int $id): array
    {
        $full = ProgramacionDespachosData::get_despacho_full($id);
        if ($full === null) {
            return ApiResponse::error('Despacho no encontrado.');
        }

        return ApiResponse::success($full, 'Despacho obtenido correctamente');
    }

    /**
     * Registrar un nuevo despacho y sus detalles (lotes completos / blendings confirmados completos).
     *
     * @param  array{
     *     id_cliente: int,
     *     id_punto_destino?: int|null,
     *     id_empresa?: int|null,
     *     detalles: array<int, array{id_lote_mineral?: int|null, id_blending?: int|null, peso_tomado?: float|int|null, codigo_preliminar?: string|null}>
     * }  $data
     * @return array<string, mixed>
     */
    public static function crear_despacho(array $data, int $idEmpleadoRegistro): array
    {
        $idCliente = (int) $data['id_cliente'];
        $idPuntoDestino = ! empty($data['id_punto_destino']) ? (int) $data['id_punto_destino'] : null;
        $idEmpresa = (int) ($data['id_empresa'] ?? 1);
        $detalles = $data['detalles'];

        if (empty($detalles)) {
            return ApiResponse::error('Debe incluir al menos un item en el despacho.');
        }

        $empresaOk = EmpresasService::get_empresas(id_empresa: $idEmpresa, estado: EstadoBase::Activo);
        $empresaData = $empresaOk['data'] ?? null;
        if (! $empresaData) {
            return ApiResponse::error('La empresa seleccionada no existe o no está activa.');
        }

        try {
            $correlativo = CorrelativoHelper::generar(
                tabla: 'despacho',
                prefijo: 'DES',
                filtros: [],
                longitudCeros: 5,
                reseteo: Periodo::Anual,
            );
        } catch (\Throwable $e) {
            return ApiResponse::error('No se pudo generar el correlativo del despacho: '.$e->getMessage());
        }

        $idDespacho = 0;
        try {
            DB::transaction(function () use ($idCliente, $idPuntoDestino, $idEmpresa, $detalles, $idEmpleadoRegistro, $correlativo, &$idDespacho) {
                $idDespacho = ProgramacionDespachosData::crear_despacho(
                    idEmpleadoRegistro: $idEmpleadoRegistro,
                    idCliente: $idCliente,
                    idEmpresa: $idEmpresa,
                    correlativo: $correlativo['correlativo'],
                    numeroCorrelativo: $correlativo['numero_correlativo'],
                    idPuntoDestino: $idPuntoDestino,
                );

                $lotesEnDetalles = [];
                $blendingsEnDetalles = [];
                $pesoPorLote = [];
                $pesoPorBlending = [];

                foreach ($detalles as $det) {
                    $idLote = isset($det['id_lote_mineral']) && $det['id_lote_mineral'] !== null
                        ? (int) $det['id_lote_mineral']
                        : null;
                    $idBlending = isset($det['id_blending']) && $det['id_blending'] !== null
                        ? (int) $det['id_blending']
                        : null;
                    $codigoPreliminar = isset($det['codigo_preliminar']) && is_string($det['codigo_preliminar']) && trim($det['codigo_preliminar']) !== ''
                        ? trim($det['codigo_preliminar'])
                        : null;

                    if ((! $idLote && ! $idBlending) || ($idLote && $idBlending)) {
                        throw new \RuntimeException('Cada item debe tener exactamente id_lote_mineral o id_blending, no ambos ni ninguno.');
                    }

                    if ($idLote !== null) {
                        if (in_array($idLote, $lotesEnDetalles, true)) {
                            throw new \RuntimeException("El lote ID {$idLote} está duplicado en los items del despacho.");
                        }
                        $lotesEnDetalles[] = $idLote;
                    }
                    if ($idBlending !== null) {
                        if (in_array($idBlending, $blendingsEnDetalles, true)) {
                            throw new \RuntimeException("El blending ID {$idBlending} está duplicado en los items del despacho.");
                        }
                        $blendingsEnDetalles[] = $idBlending;
                    }

                    $item = ProgramacionDespachosData::get_item_para_despacho($idLote, $idBlending, $idEmpresa);
                    if ($item === null) {
                        throw new \RuntimeException('Uno de los items seleccionados no existe o no pertenece a la empresa.');
                    }

                    $pesoNeto = (float) $item['peso_neto'];
                    $pesoActual = (float) $item['peso_actual'];

                    if ($pesoNeto <= 0) {
                        throw new \RuntimeException("El item {$item['correlativo']} no tiene peso neto válido para despachar.");
                    }

                    if ($item['tipo'] === 'LOTE') {
                        if ($item['estado'] !== EstadoBase::Activo->value) {
                            throw new \RuntimeException("El lote {$item['correlativo']} no está activo.");
                        }
                        if (! $item['esta_validado']) {
                            throw new \RuntimeException("El lote {$item['correlativo']} aún no está validado.");
                        }
                        if (! $item['esta_valorizado']) {
                            throw new \RuntimeException("El lote {$item['correlativo']} aún no está valorizado.");
                        }
                        if (abs($pesoActual - $pesoNeto) >= self::PESO_EPSILON) {
                            throw new \RuntimeException("No se puede despachar el lote {$item['correlativo']} porque ya fue utilizado parcialmente.");
                        }
                    } else {
                        if (! $item['esta_confirmado']) {
                            throw new \RuntimeException("El blending {$item['correlativo']} aún no está confirmado.");
                        }
                        if (abs($pesoActual - $pesoNeto) >= self::PESO_EPSILON) {
                            throw new \RuntimeException("No se puede despachar el blending {$item['correlativo']} porque ya fue utilizado parcialmente.");
                        }
                    }

                    // Siempre se toma el peso completo del lote o blending (100% del peso neto).
                    $pesoTomado = isset($det['peso_tomado']) && $det['peso_tomado'] !== null
                        ? (float) $det['peso_tomado']
                        : $pesoNeto;

                    if (abs($pesoTomado - $pesoNeto) >= self::PESO_EPSILON) {
                        throw new \RuntimeException(sprintf(
                            'El item %s debe despacharse completo (peso neto: %.3f KG, enviado: %.3f KG).',
                            $item['correlativo'],
                            $pesoNeto,
                            $pesoTomado
                        ));
                    }

                    ProgramacionDespachosData::insertar_despacho_detalle(
                        idDespacho: $idDespacho,
                        idBlending: $idBlending,
                        idLoteMineral: $idLote,
                        pesoTomado: $pesoNeto,
                        codigoPreliminar: $codigoPreliminar,
                    );

                    if ($idLote !== null) {
                        $pesoPorLote[$idLote] = ($pesoPorLote[$idLote] ?? 0) + $pesoNeto;
                    } else {
                        $pesoPorBlending[$idBlending] = ($pesoPorBlending[$idBlending] ?? 0) + $pesoNeto;
                    }
                }

                foreach ($pesoPorLote as $idL => $pT) {
                    ProgramacionDespachosData::decrementar_peso_actual_lote($idL, $pT);
                }
                foreach ($pesoPorBlending as $idB => $pT) {
                    ProgramacionDespachosData::decrementar_peso_actual_blending($idB, $pT);
                }
            });
        } catch (\Throwable $e) {
            return ApiResponse::error($e->getMessage());
        }

        $full = ProgramacionDespachosData::get_despacho_full($idDespacho);

        return ApiResponse::success($full, 'Despacho registrado correctamente');
    }

    /**
     * Anular un despacho. Solo permitido si todas sus unidades están en En Espera.
     *
     * @return array<string, mixed>
     */
    public static function anular_despacho(int $id, int $idEmpleadoAnulacion): array
    {
        try {
            DB::transaction(function () use ($id, $idEmpleadoAnulacion) {
                $allEspera = ProgramacionDespachosData::all_distribuciones_en_estado(
                    $id,
                    EstadoDistribucion::EnEspera->value
                );
                if (! $allEspera) {
                    throw new \RuntimeException('No se puede anular: hay unidades de despacho confirmadas o avanzadas.');
                }

                $ok = ProgramacionDespachosData::anular_despacho($id, $idEmpleadoAnulacion);
                if (! $ok) {
                    throw new \RuntimeException('El despacho ya estaba anulado o no existe.');
                }

                ProgramacionDespachosData::restaurar_peso_actual_despacho_detalles($id);
            });
        } catch (\Throwable $e) {
            return ApiResponse::error($e->getMessage());
        }

        return ApiResponse::success(
            ProgramacionDespachosData::get_despacho_full($id),
            'Despacho anulado correctamente'
        );
    }

    /**
     * Finalizar un despacho (`esta_finalizado = 1`, `id_empleado_fin`, y `fecha_hora_fin`
     * protegido con `Schema::hasColumn`).
     *
     * @return array<string, mixed>
     */
    public static function finalizar_despacho(int $id, int $idEmpleadoFin): array
    {
        try {
            DB::transaction(function () use ($id, $idEmpleadoFin) {
                $despacho = ProgramacionDespachosData::get_despacho_basico($id);
                if (! $despacho) {
                    throw new \RuntimeException('Despacho no encontrado.');
                }
                if ((int) ($despacho->es_anulado ?? 0) === 1) {
                    throw new \RuntimeException('No se puede finalizar un despacho anulado.');
                }
                if ((int) ($despacho->esta_finalizado ?? 0) === 1) {
                    throw new \RuntimeException('El despacho ya se encuentra finalizado.');
                }

                $ok = ProgramacionDespachosData::finalizar_despacho($id, $idEmpleadoFin);
                if (! $ok) {
                    throw new \RuntimeException('No se pudo finalizar el despacho.');
                }
            });
        } catch (\Throwable $e) {
            return ApiResponse::error($e->getMessage());
        }

        return ApiResponse::success(
            ProgramacionDespachosData::get_despacho_full($id),
            'Despacho finalizado correctamente'
        );
    }

    /**
     * Crear una programación/unidad de despacho directamente en `recepcion_unidad`
     * (`id_despacho`, `tipo_ingreso = 'Despacho de Mineral'`, `es_programacion = 1`,
     * `id_sucursal` por defecto = 1 El Milagro).
     *
     * @param  array{
     *     id_sucursal?: int|null,
     *     id_empresa_transporte: int,
     *     id_vehiculo: int,
     *     id_vehiculo_carreta?: int|null,
     *     id_tipo_vehiculo: int,
     *     id_conductor: int,
     *     fecha_estimada_llegada?: string|null,
     *     detalles?: array<int, array{id_despacho_detalle: int, peso_tomado: float|int}>|null,
     * }  $data
     * @return array<string, mixed>
     */
    public static function crear_distribucion(int $idDespacho, array $data, int $idEmpleadoRegistro): array
    {
        $detalles = $data['detalles'] ?? [];
        $idSucursal = ! empty($data['id_sucursal']) ? (int) $data['id_sucursal'] : self::DEFAULT_ID_SUCURSAL;
        $idRecepcionUnidad = 0;
        $advertencias = [];

        try {
            DB::transaction(function () use ($idDespacho, $idSucursal, $data, $detalles, $idEmpleadoRegistro, &$idRecepcionUnidad, &$advertencias) {
                $despacho = ProgramacionDespachosData::get_despacho_basico($idDespacho);
                if (! $despacho) {
                    throw new \RuntimeException('Despacho no encontrado.');
                }
                if ((int) ($despacho->es_anulado ?? 0) === 1) {
                    throw new \RuntimeException('No se pueden programar unidades en un despacho anulado.');
                }

                $estadoInicial = EstadoDistribucion::EnEspera->value;

                $logInicial = [
                    RES_CambiosLog::crear($idEmpleadoRegistro, 'Creación de programación de despacho', [
                        [
                            'campo_bd' => 'estado_despacho',
                            'campo' => 'Estado despacho',
                            'valor_anterior' => null,
                            'valor_nuevo' => $estadoInicial,
                        ],
                    ]),
                ];

                $idRecepcionUnidad = ProgramacionDespachosData::crear_recepcion_unidad_despacho([
                    'id_despacho' => $idDespacho,
                    'id_sucursal' => $idSucursal,
                    'id_empleado_autoriza' => $idEmpleadoRegistro,
                    'id_empresa_transporte' => (int) $data['id_empresa_transporte'],
                    'id_vehiculo' => (int) $data['id_vehiculo'],
                    'id_vehiculo_carreta' => ! empty($data['id_vehiculo_carreta'])
                        ? (int) $data['id_vehiculo_carreta']
                        : null,
                    'id_tipo_vehiculo' => (int) $data['id_tipo_vehiculo'],
                    'id_conductor' => (int) $data['id_conductor'],
                    'tipo_ingreso' => 'Despacho de Mineral',
                    'fecha_estimada_llegada' => $data['fecha_estimada_llegada'] ?? null,
                    'estado_despacho' => $estadoInicial,
                    'estado' => $estadoInicial,
                    'es_programacion' => 1,
                    'es_recepcion_ficticia' => 0,
                    'log_cambios' => json_encode($logInicial),
                    'created_at' => now()->toDateTimeString(),
                ]);

                // Los pesos en distribucion_detalle al programar son aproximados/referenciales.
                foreach ($detalles as $det) {
                    $idDespachoDetalle = (int) $det['id_despacho_detalle'];
                    $pesoTomado = (float) $det['peso_tomado'];

                    if ($pesoTomado <= 0) {
                        throw new \RuntimeException('peso_tomado debe ser mayor a 0 en cada detalle.');
                    }

                    $dd = ProgramacionDespachosData::get_despacho_detalle($idDespachoDetalle);
                    if (! $dd || (int) $dd['id_despacho'] !== $idDespacho) {
                        throw new \RuntimeException('Uno de los despacho_detalle no pertenece al despacho.');
                    }
                    $pesoDisponibleItem = (float) $dd['peso_actual'];
                    if ($pesoTomado > $pesoDisponibleItem + self::PESO_EPSILON) {
                        throw new \RuntimeException(sprintf(
                            'peso_tomado (%.3f KG) excede el peso referencial pendiente (%.3f KG) de uno de los items.',
                            $pesoTomado,
                            $pesoDisponibleItem
                        ));
                    }

                    $countPrev = ProgramacionDespachosData::count_distribuciones_por_despacho_detalle($idDespachoDetalle);
                    $numeroParticion = ($countPrev === 0 && $pesoTomado >= $pesoDisponibleItem)
                        ? null
                        : ($countPrev + 1);

                    ProgramacionDespachosData::insertar_distribucion_detalle(
                        idRecepcionUnidad: $idRecepcionUnidad,
                        idDespachoDetalle: $idDespachoDetalle,
                        numeroParticion: $numeroParticion,
                        pesoTomado: $pesoTomado,
                    );

                    ProgramacionDespachosData::decrementar_peso_actual_despacho_detalle(
                        idDespachoDetalle: $idDespachoDetalle,
                        delta: $pesoTomado,
                    );
                }

                $capacidad = ProgramacionDespachosData::get_capacidad_vehiculo((int) $data['id_vehiculo']);
                $pesoTotal = array_sum(array_map(static fn ($d) => (float) $d['peso_tomado'], $detalles));

                if ($capacidad !== null && $pesoTotal > $capacidad) {
                    $advertencias[] = sprintf(
                        'El peso total aproximado de la programación (%.3f TN) supera la capacidad del vehículo (%.3f TN).',
                        $pesoTotal,
                        $capacidad
                    );
                }

                if (! empty($data['fecha_estimada_llegada'])) {
                    $coincidencias = ProgramacionDespachosData::get_distribuciones_con_misma_fecha_estimada(
                        $idDespacho,
                        (string) $data['fecha_estimada_llegada'],
                        $idRecepcionUnidad
                    );
                    if (! empty($coincidencias)) {
                        $advertencias[] = sprintf(
                            'Ya existe(n) %d programación(es) en este despacho con la misma fecha estimada de llegada.',
                            count($coincidencias)
                        );
                    }
                }
            });
        } catch (\Throwable $e) {
            return ApiResponse::error($e->getMessage());
        }

        $full = ProgramacionDespachosData::get_despacho_full($idDespacho);

        return ApiResponse::success(
            [
                'despacho' => $full,
                'id_recepcion_unidad' => $idRecepcionUnidad,
                'advertencias' => $advertencias,
            ],
            'Programación de despacho registrada correctamente'
        );
    }

    /**
     * Agregar un detalle (carga) a una unidad de despacho (`recepcion_unidad`).
     *
     * @param  array{id_despacho_detalle: int, peso_tomado: float|int}  $data
     * @return array<string, mixed>
     */
    public static function agregar_detalle_distribucion(int $idRecepcionUnidad, array $data, int $idEmpleadoRegistro): array
    {
        $idDespachoDetalle = (int) ($data['id_despacho_detalle'] ?? 0);
        $pesoTomado = (float) ($data['peso_tomado'] ?? 0);

        if ($idDespachoDetalle <= 0) {
            return ApiResponse::error('Debe indicar el despacho_detalle a asignar.');
        }
        if ($pesoTomado <= 0) {
            return ApiResponse::error('El peso a tomar debe ser mayor a 0.');
        }

        try {
            return DB::transaction(function () use ($idRecepcionUnidad, $idDespachoDetalle, $pesoTomado) {
                $unidad = ProgramacionDespachosData::get_distribucion($idRecepcionUnidad);
                if (! $unidad) {
                    return ApiResponse::error('La unidad de despacho no existe.');
                }

                $idDespacho = (int) $unidad['id_despacho'];

                $despachoDetalle = ProgramacionDespachosData::get_despacho_detalle($idDespachoDetalle);
                if (! $despachoDetalle) {
                    return ApiResponse::error('El despacho_detalle no existe.');
                }
                if ((int) $despachoDetalle['id_despacho'] !== $idDespacho) {
                    return ApiResponse::error('El despacho_detalle no pertenece al despacho de la unidad.');
                }

                $pesoActual = (float) $despachoDetalle['peso_actual'];
                if ($pesoTomado > $pesoActual + self::PESO_EPSILON) {
                    return ApiResponse::error(
                        sprintf('El peso a tomar (%.3f KG) excede el peso pendiente del item (%.3f KG).', $pesoTomado, $pesoActual)
                    );
                }

                if (ProgramacionDespachosData::existe_detalle_en_recepcion_unidad($idRecepcionUnidad, $idDespachoDetalle)) {
                    return ApiResponse::error('Este item ya está asignado a la unidad de despacho.');
                }

                $countPrev = ProgramacionDespachosData::count_distribuciones_por_despacho_detalle($idDespachoDetalle);
                $numeroParticion = ($countPrev === 0 && $pesoTomado >= $pesoActual)
                    ? null
                    : ($countPrev + 1);

                $idDetalle = ProgramacionDespachosData::insertar_distribucion_detalle(
                    idRecepcionUnidad: $idRecepcionUnidad,
                    idDespachoDetalle: $idDespachoDetalle,
                    numeroParticion: $numeroParticion,
                    pesoTomado: $pesoTomado,
                );

                ProgramacionDespachosData::decrementar_peso_actual_despacho_detalle(
                    idDespachoDetalle: $idDespachoDetalle,
                    delta: $pesoTomado,
                );

                $detalle = ProgramacionDespachosData::get_detalle_by_id_with_lote($idDetalle);

                return ApiResponse::success($detalle, 'Carga asignada a la unidad de despacho.');
            });
        } catch (\Throwable $e) {
            return ApiResponse::error('No se pudo asignar la carga: '.$e->getMessage());
        }
    }

    /**
     * Listar los despacho_detalle aún no asignados a una recepcion_unidad.
     *
     * @return array<int, object>
     */
    public static function get_lotes_disponibles_para_distribucion(int $idRecepcionUnidad): array
    {
        $unidad = ProgramacionDespachosData::get_distribucion($idRecepcionUnidad);
        if (! $unidad) {
            return [];
        }

        return ProgramacionDespachosData::get_lotes_disponibles_para_distribucion(
            (int) $unidad['id_despacho'],
            $idRecepcionUnidad
        );
    }

    /**
     * Confirmar una unidad de despacho (En Espera → En Planta).
     *
     * @return array<string, mixed>
     */
    public static function confirmar_distribucion(int $idRecepcionUnidad, int $idEmpleadoRecepcion, bool $notificar = true): array
    {
        try {
            DB::transaction(function () use ($idRecepcionUnidad, $idEmpleadoRecepcion) {
                $unidad = ProgramacionDespachosData::get_distribucion($idRecepcionUnidad);
                if (! $unidad) {
                    throw new \RuntimeException('Unidad de despacho no encontrada.');
                }
                if ($unidad['estado_despacho'] !== EstadoDistribucion::EnEspera->value) {
                    throw new \RuntimeException('Solo se pueden confirmar unidades en estado "En Espera".');
                }

                $nuevoEstado = EstadoDistribucion::EnPlanta->value;
                $logExistente = $unidad['log_cambios'] ?? [];
                $logNuevo = RES_CambiosLog::crear($idEmpleadoRecepcion, 'Confirmación de llegada a planta', [
                    [
                        'campo_bd' => 'estado_despacho',
                        'campo' => 'Estado despacho',
                        'valor_anterior' => EstadoDistribucion::EnEspera->value,
                        'valor_nuevo' => $nuevoEstado,
                    ],
                ]);

                $updates = [
                    'id_empleado_recepcion' => $idEmpleadoRecepcion,
                    'fecha_hora_ingreso' => now()->toDateTimeString(),
                    'estado' => EstadoUnidad::EnPlanta->value,
                    'estado_despacho' => $nuevoEstado,
                    'log_cambios' => json_encode(array_merge($logExistente, [$logNuevo])),
                ];

                $recRow = ProgramacionDespachosData::get_recepcion_unidad_raw($idRecepcionUnidad);
                if ($recRow && empty($recRow->id_ticket_recepcion_unidades)) {
                    $tkt = RecepcionUnidadesData::generar_ticket_recepcion_unidad();
                    $updates['id_ticket_recepcion_unidades'] = $tkt['id'];
                }

                ProgramacionDespachosData::update_recepcion_unidad($idRecepcionUnidad, $updates);
            });
        } catch (\Throwable $e) {
            return ApiResponse::error($e->getMessage());
        }

        if ($notificar) {
            UnidadesParaPesarNotifier::notificar($idRecepcionUnidad);
        }

        return ApiResponse::success(
            ProgramacionDespachosData::get_distribucion($idRecepcionUnidad),
            'Unidad de despacho confirmada correctamente'
        );
    }

    /**
     * Registrar salida de planta (En Planta → Salió de Planta).
     *
     * @return array<string, mixed>
     */
    public static function registrar_salida(int $idRecepcionUnidad, int $idEmpleadoOperador, ?string $observacion): array
    {
        try {
            DB::transaction(function () use ($idRecepcionUnidad, $idEmpleadoOperador, $observacion) {
                $unidad = ProgramacionDespachosData::get_distribucion($idRecepcionUnidad);
                if (! $unidad) {
                    throw new \RuntimeException('Unidad de despacho no encontrada.');
                }
                if ($unidad['estado_despacho'] !== EstadoDistribucion::EnPlanta->value) {
                    throw new \RuntimeException('Solo se puede registrar salida cuando la unidad está "En Planta".');
                }

                $nuevoEstado = EstadoDistribucion::SalioDePlanta->value;
                $logExistente = $unidad['log_cambios'] ?? [];
                $logNuevo = RES_CambiosLog::crear($idEmpleadoOperador, 'Salida de planta', [
                    [
                        'campo_bd' => 'estado_despacho',
                        'campo' => 'Estado despacho',
                        'valor_anterior' => EstadoDistribucion::EnPlanta->value,
                        'valor_nuevo' => $nuevoEstado,
                    ],
                ]);

                $updates = [
                    'estado' => EstadoUnidad::FueraDePlanta->value,
                    'estado_despacho' => $nuevoEstado,
                    'estado_salida' => EstadoSalida::ConCarga->value,
                    'fecha_hora_salida' => now()->toDateTimeString(),
                    'log_cambios' => json_encode(array_merge($logExistente, [$logNuevo])),
                ];
                if ($observacion !== null) {
                    $updates['observacion_salida'] = $observacion;
                }

                ProgramacionDespachosData::update_recepcion_unidad($idRecepcionUnidad, $updates);
            });
        } catch (\Throwable $e) {
            return ApiResponse::error($e->getMessage());
        }

        return ApiResponse::success(
            ProgramacionDespachosData::get_distribucion($idRecepcionUnidad),
            'Salida de planta registrada correctamente'
        );
    }

    /**
     * Registrar llegada al cliente (Salió de Planta → Llegó al Cliente).
     *
     * @return array<string, mixed>
     */
    public static function registrar_llegada(int $idRecepcionUnidad, int $idEmpleadoOperador): array
    {
        try {
            DB::transaction(function () use ($idRecepcionUnidad, $idEmpleadoOperador) {
                $unidad = ProgramacionDespachosData::get_distribucion($idRecepcionUnidad);
                if (! $unidad) {
                    throw new \RuntimeException('Unidad de despacho no encontrada.');
                }
                if ($unidad['estado_despacho'] !== EstadoDistribucion::SalioDePlanta->value) {
                    throw new \RuntimeException('Solo se puede registrar llegada cuando la unidad está "Salió de Planta".');
                }

                $nuevoEstado = EstadoDistribucion::LlegoAlCliente->value;
                $logExistente = $unidad['log_cambios'] ?? [];
                $logNuevo = RES_CambiosLog::crear($idEmpleadoOperador, 'Llegó al cliente', [
                    [
                        'campo_bd' => 'estado_despacho',
                        'campo' => 'Estado despacho',
                        'valor_anterior' => EstadoDistribucion::SalioDePlanta->value,
                        'valor_nuevo' => $nuevoEstado,
                    ],
                ]);

                ProgramacionDespachosData::update_recepcion_unidad($idRecepcionUnidad, [
                    'estado_despacho' => $nuevoEstado,
                    'log_cambios' => json_encode(array_merge($logExistente, [$logNuevo])),
                ]);
            });
        } catch (\Throwable $e) {
            return ApiResponse::error($e->getMessage());
        }

        return ApiResponse::success(
            ProgramacionDespachosData::get_distribucion($idRecepcionUnidad),
            'Llegada al cliente registrada correctamente'
        );
    }

    /**
     * Persistir los datos reportados por el cliente (fecha de llegada + datos por detalle).
     *
     * @param  array{
     *     fecha_llegada_cliente: string,
     *     detalles: array<int, array<string, mixed>>
     * }  $data
     * @return array<string, mixed>
     */
    public static function actualizar_datos_cliente(int $idRecepcionUnidad, array $data, int $idEmpleadoOperador): array
    {
        $fechaLlegada = $data['fecha_llegada_cliente'] ?? null;
        $detalles = $data['detalles'] ?? [];

        if (! is_string($fechaLlegada) || $fechaLlegada === '') {
            return ApiResponse::error('Debe indicar la fecha de llegada al cliente.');
        }
        if (! is_array($detalles)) {
            return ApiResponse::error('El detalle de datos del cliente es inválido.');
        }

        $idDespacho = 0;
        try {
            DB::transaction(function () use ($idRecepcionUnidad, $fechaLlegada, $detalles, $idEmpleadoOperador, &$idDespacho) {
                $unidad = ProgramacionDespachosData::get_distribucion($idRecepcionUnidad);
                if (! $unidad) {
                    throw new \RuntimeException('Unidad de despacho no encontrada.');
                }

                $idDespacho = (int) $unidad['id_despacho'];
                $estadoActual = $unidad['estado_despacho'] ?? null;
                if ($estadoActual !== EstadoDistribucion::SalioDePlanta->value
                    && $estadoActual !== EstadoDistribucion::LlegoAlCliente->value) {
                    throw new \RuntimeException(
                        'Solo se pueden registrar datos del cliente cuando la unidad '
                        .'está en estado "Salió de Planta" o "Llegó al Cliente".'
                    );
                }

                $logExistente = is_array($unidad['log_cambios'] ?? null) ? $unidad['log_cambios'] : [];
                $logsNuevos = [];

                $fechaAnterior = $unidad['fecha_llegada_cliente'] ?? null;
                ProgramacionDespachosData::update_distribucion_fecha_llegada($idRecepcionUnidad, $fechaLlegada);
                if ($fechaAnterior !== $fechaLlegada) {
                    $logsNuevos[] = RES_CambiosLog::crear($idEmpleadoOperador, 'Edición datos del cliente', [
                        [
                            'campo_bd' => 'fecha_llegada_cliente',
                            'campo' => 'Fecha llegada cliente',
                            'valor_anterior' => $fechaAnterior,
                            'valor_nuevo' => $fechaLlegada,
                        ],
                    ]);
                }

                $camposCliente = [
                    'peso_neto_cliente',
                    'codigo_cliente',
                    'ley_oro_cliente',
                    'ley_plata_cliente',
                    'ley_humedad_cliente',
                ];

                foreach ($detalles as $det) {
                    $idDetalle = (int) ($det['id_detalle'] ?? 0);
                    if ($idDetalle <= 0) {
                        throw new \RuntimeException('Cada detalle debe incluir `id_detalle` válido.');
                    }

                    $datosDetalle = [];
                    foreach ($camposCliente as $campo) {
                        if (! array_key_exists($campo, $det)) {
                            continue;
                        }
                        $valorNuevo = $det[$campo];
                        if ($valorNuevo === '') {
                            $valorNuevo = null;
                        }
                        $datosDetalle[$campo] = $valorNuevo;
                    }

                    if (! empty($datosDetalle)) {
                        ProgramacionDespachosData::update_detalle_datos_cliente($idDetalle, $datosDetalle);
                    }
                }

                $updates = [];
                if ($estadoActual === EstadoDistribucion::SalioDePlanta->value) {
                    $nuevoEstado = EstadoDistribucion::LlegoAlCliente->value;
                    $logsNuevos[] = RES_CambiosLog::crear(
                        $idEmpleadoOperador,
                        'Llegó al cliente',
                        [[
                            'campo_bd' => 'estado_despacho',
                            'campo' => 'Estado despacho',
                            'valor_anterior' => $estadoActual,
                            'valor_nuevo' => $nuevoEstado,
                        ]],
                    );
                    $updates['estado_despacho'] = $nuevoEstado;
                }

                if (! empty($logsNuevos)) {
                    $updates['log_cambios'] = json_encode(array_merge($logExistente, $logsNuevos));
                }

                if (! empty($updates)) {
                    ProgramacionDespachosData::update_recepcion_unidad($idRecepcionUnidad, $updates);
                }
            });
        } catch (\Throwable $e) {
            return ApiResponse::error($e->getMessage());
        }

        return ApiResponse::success(
            ProgramacionDespachosData::get_despacho_full($idDespacho),
            'Datos del cliente guardados correctamente.'
        );
    }

    /**
     * Registrar el pesaje (tara/bruto/neto) de un detalle de `distribucion_detalle`.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function pesar_distribucion_detalle(
        int $idRecepcionUnidad,
        int $idDetalle,
        array $data,
        int $idEmpleadoOperador
    ): array {
        $pesoTaraInput = array_key_exists('peso_tara', $data) && $data['peso_tara'] !== null
            ? (float) $data['peso_tara']
            : null;
        $pesoBrutoInput = array_key_exists('peso_bruto', $data) && $data['peso_bruto'] !== null
            ? (float) $data['peso_bruto']
            : null;
        $confirmarTaraInput = array_key_exists('confirmar_tara', $data) && $data['confirmar_tara'] !== null
            ? (bool) $data['confirmar_tara']
            : null;
        $confirmarBrutoInput = array_key_exists('confirmar_bruto', $data) && $data['confirmar_bruto'] !== null
            ? (bool) $data['confirmar_bruto']
            : null;

        $esSoloToggle =
            $pesoTaraInput === null
            && $pesoBrutoInput === null
            && ($confirmarTaraInput !== null || $confirmarBrutoInput !== null);

        if (! $esSoloToggle) {
            if ($pesoTaraInput === null && $pesoBrutoInput === null) {
                return ApiResponse::error('Debe ingresar al menos peso_tara o peso_bruto.');
            }
            if ($pesoTaraInput !== null && $pesoTaraInput <= 0) {
                return ApiResponse::error('El peso tara debe ser mayor a 0.');
            }
            if ($pesoBrutoInput !== null && $pesoBrutoInput <= 0) {
                return ApiResponse::error('El peso bruto debe ser mayor a 0.');
            }
        }

        $advertencias = [];
        $idTicket = null;
        $pesoNeto = null;

        try {
            DB::transaction(function () use ($idRecepcionUnidad, $idDetalle, $data, $pesoTaraInput, $pesoBrutoInput, $confirmarTaraInput, $confirmarBrutoInput, &$idTicket, &$pesoNeto, &$advertencias) {
                $detalle = ProgramacionDespachosData::get_detalle_by_id_with_lote($idDetalle);
                if (! $detalle) {
                    throw new \RuntimeException('Detalle no encontrado.');
                }

                if ((int) $detalle['id_recepcion_unidad'] !== $idRecepcionUnidad) {
                    throw new \RuntimeException('El detalle no pertenece a la unidad de despacho indicada.');
                }

                $pesoTaraFinal = $pesoTaraInput !== null
                    ? $pesoTaraInput
                    : ($detalle['peso_tara'] !== null ? (float) $detalle['peso_tara'] : 0.0);
                $pesoBrutoFinal = $pesoBrutoInput !== null
                    ? $pesoBrutoInput
                    : ($detalle['peso_bruto'] !== null ? (float) $detalle['peso_bruto'] : 0.0);

                if ($pesoTaraFinal > 0 && $pesoBrutoFinal > 0 && $pesoTaraFinal >= $pesoBrutoFinal) {
                    throw new \RuntimeException('El peso tara debe ser menor que el peso bruto.');
                }

                $ticketActivo = TicketBalanzaData::get_activo_distribucion_detalle($idDetalle);
                $idTicket = $ticketActivo ? (int) $ticketActivo->id : null;
                if (! $idTicket) {
                    $ticket = ProgramacionDespachosData::generar_ticket_balanza($idDetalle);
                    $idTicket = $ticket['id'];
                }

                $pesoNetoLocal = ($pesoTaraFinal > 0 && $pesoBrutoFinal > 0)
                    ? round($pesoBrutoFinal - $pesoTaraFinal, 3)
                    : null;

                ProgramacionDespachosData::update_detalle_pesaje(
                    $idDetalle,
                    $pesoTaraInput,
                    $pesoBrutoInput,
                    $pesoNetoLocal,
                    $confirmarTaraInput,
                    $confirmarBrutoInput
                );

                if (array_key_exists('observaciones', $data)) {
                    ProgramacionDespachosData::update_detalle_observaciones($idDetalle, $data['observaciones']);
                }

                $pesoNeto = $pesoNetoLocal;
                $esBlending = isset($detalle['detalle_id_blending']) && $detalle['detalle_id_blending'] !== null;
                $humedad = $esBlending
                    ? (float) ($detalle['blending_ley_humedad'] ?? 0.0)
                    : (float) ($detalle['lote_ley_humedad'] ?? 0.0);
                $pesoTomadoHumedo = (float) $detalle['peso_tomado'];

                if ($humedad > 0 && $pesoTomadoHumedo > 0 && $pesoNetoLocal !== null && $pesoNetoLocal > 0) {
                    $factorSeco = 1 - ($humedad / 100);
                    $pesoTomadoSeco = $pesoTomadoHumedo * $factorSeco;
                    $pesoNetoRealSeco = $pesoNetoLocal * $factorSeco;
                    $diferenciaSeca = $pesoNetoRealSeco - $pesoTomadoSeco;
                    $absDiff = abs($diferenciaSeca);
                    $mermaPct = $pesoTomadoSeco > 0 ? ($absDiff / $pesoTomadoSeco) * 100 : 0.0;

                    if ($mermaPct > 1.0) {
                        if ($diferenciaSeca < 0) {
                            $advertencias[] = sprintf(
                                'Falta peso vs P.Seco programado (Merma: %.2f Kg, -%.2f%%)',
                                $absDiff,
                                $mermaPct
                            );
                        } else {
                            $advertencias[] = sprintf(
                                'Sobra peso vs P.Seco programado (Excedente: %.2f Kg, +%.2f%%)',
                                $absDiff,
                                $mermaPct
                            );
                        }
                    }
                }
            });
        } catch (\Throwable $e) {
            return ApiResponse::error($e->getMessage());
        }

        return ApiResponse::success([
            'detalle' => ProgramacionDespachosData::get_detalle_by_id_with_lote($idDetalle),
            'id_ticket_balanza' => $idTicket,
            'peso_neto' => $pesoNeto,
            'advertencias' => $advertencias,
        ], 'Pesaje registrado correctamente');
    }

    /**
     * Actualizar y confirmar/desconfirmar la ley final (Oro o Plata) de un despacho_detalle.
     *
     * @return array<string, mixed>
     */
    public static function actualizar_ley_final(int $idDetalle, string $elemento, float $leyFinal, bool $confirmada): array
    {
        $dd = ProgramacionDespachosData::get_despacho_detalle($idDetalle);
        if (! $dd) {
            return ApiResponse::error('El item de despacho no existe.');
        }

        $esOro = strtolower($elemento) === 'oro';
        $campoValorizado = $esOro ? 'esta_valorizado_oro' : 'esta_valorizado_plata';
        if (! empty($dd[$campoValorizado])) {
            return ApiResponse::error("No se puede modificar la ley final de {$elemento} porque este item ya se encuentra valorizado en venta.");
        }

        if ($confirmada) {
            if ($leyFinal < 0) {
                return ApiResponse::error('La ley final no puede ser negativa.');
            }

            $totalDist = ProgramacionDespachosData::count_distribuciones_por_despacho_detalle($idDetalle);
            if ($totalDist === 0) {
                return ApiResponse::error('El item aún no tiene unidades de despacho asociadas.');
            }

            $incompletas = ProgramacionDespachosData::count_distribuciones_incompletas_para_ley($idDetalle, $esOro);
            if ($incompletas > 0) {
                return ApiResponse::error("Para confirmar la ley final de {$elemento}, todas las unidades de despacho deben tener fecha de llegada y ley de cliente registrada.");
            }
        }

        ProgramacionDespachosData::actualizar_ley_final_despacho_detalle($idDetalle, $elemento, $leyFinal, $confirmada);

        $despachoActualizado = ProgramacionDespachosData::get_despacho_full((int) $dd['id_despacho']);

        return ApiResponse::success(
            $despachoActualizado,
            $confirmada ? "Ley final de {$elemento} confirmada correctamente." : "Ley final de {$elemento} desbloqueada."
        );
    }

    /**
     * Actualiza las observaciones de un detalle de `distribucion_detalle`.
     *
     * @return array<string, mixed>
     */
    public static function actualizar_observaciones_detalle(
        int $idRecepcionUnidad,
        int $idDetalle,
        ?string $observaciones
    ): array {
        $detalle = ProgramacionDespachosData::get_detalle_by_id_with_lote($idDetalle);
        if (! $detalle) {
            return ApiResponse::error('Detalle no encontrado.');
        }
        if ((int) $detalle['id_recepcion_unidad'] !== $idRecepcionUnidad) {
            return ApiResponse::error('El detalle no pertenece a la unidad de despacho indicada.');
        }

        ProgramacionDespachosData::update_detalle_observaciones($idDetalle, $observaciones);

        return ApiResponse::success([
            'detalle' => ProgramacionDespachosData::get_detalle_by_id_with_lote($idDetalle),
        ], 'Observaciones actualizadas correctamente.');
    }
}
