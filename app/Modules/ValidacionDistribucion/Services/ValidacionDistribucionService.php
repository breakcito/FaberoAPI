<?php

namespace App\Modules\ValidacionDistribucion\Services;

use App\Data\TicketBalanzaData;
use App\Models\ParticionLoteMineral;
use App\Models\RecepcionUnidad;
use App\Modules\RecepcionMineral\Data\RecepcionMineralData;
use App\Modules\ValidacionDistribucion\Data\ValidacionDistribucionData;
use App\Shared\Enums\_Generic\EstadoBase;
use App\Shared\Enums\_Generic\Periodo;
use App\Shared\Helpers\CorrelativoHelper;
use App\Shared\Responses\_Generic\RES_CambiosLog;
use App\Shared\Responses\ApiResponse;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ValidacionDistribucionService
{
    private const CAMPOS_RECEPCION_ENTEROS = [
        'id_vehiculo',
        'id_vehiculo_carreta',
        'id_conductor',
        'id_empresa_transporte',
        'id_tipo_vehiculo',
        'id_sucursal',
    ];

    /**
     * Construye una respuesta de error manteniendo el código HTTP para el controller.
     */
    private static function errorResponse(string $message, int $status = 422, mixed $errors = null): array
    {
        return [
            ...ApiResponse::error($message, $errors),
            'http_status' => $status,
        ];
    }

    /**
     * Listar lotes pendientes de particion/validacion.
     */
    public static function get_lotes_pendientes(array $filtros): array
    {
        $data = ValidacionDistribucionData::get_lotes_pendientes($filtros);

        return ApiResponse::success($data, 'Lotes pendientes obtenidos correctamente.');
    }

    /**
     * Obtener detalle completo de un lote mineral.
     */
    public static function get_lote_detalle(int $idLote): array
    {
        $lote = ValidacionDistribucionData::get_lote_detalle($idLote);
        if (! $lote) {
            return self::errorResponse('No se encontró el lote.', 404);
        }

        return ApiResponse::success($lote, 'Detalle del lote obtenido correctamente.');
    }

    /**
     * Verifica si un lote está bloqueado por valorización o propuesta viva.
     * Devuelve el mensaje de error si está bloqueado, o null si es editable.
     */
    private static function motivoBloqueoLote(object $lote, int $idLote): ?string
    {
        if ((bool) ($lote->esta_valorizado ?? false)) {
            $codigo = (string) ($lote->correlativo ?? ('#'.$idLote));

            return "El lote {$codigo} ya está valorizado y no se puede modificar.";
        }

        $valorizacionViva = ValidacionDistribucionData::get_valorizacion_viva_por_lote($idLote);
        if ($valorizacionViva !== null) {
            $corrVal = $valorizacionViva->correlativo ?? ('#'.$valorizacionViva->id);
            $estadoVal = (string) ($valorizacionViva->estado ?? '');

            return "El lote está asociado a la valorización de compra {$corrVal} ({$estadoVal}) y no se puede modificar.";
        }

        return null;
    }

    /**
     * Editar datos de un lote (y su unidad de recepción asociada) mientras no esté valorizado.
     *
     * @param  array{
     *   id_proveedor_minero?: int|null,
     *   id_punto_origen?: int|null,
     *   tipo_producto?: string|null,
     *   tipo_mineral?: string|null,
     *   numero_contacto?: string|null,
     *   observaciones?: string|null,
     *   fecha_muestreo?: string|null,
     *   fecha_hora_peso_inicial?: string|null,
     *   fecha_hora_peso_final?: string|null,
     *   motivo?: string|null,
     *   recepcion?: array{
     *     id_empresa_transporte?: int|null,
     *     id_vehiculo?: int|null,
     *     id_vehiculo_carreta?: int|null,
     *     id_conductor?: int|null,
     *     fecha_hora_ingreso?: string|null
     *   }|null
     * }  $data
     */
    public static function update_lote(int $idLote, array $data, int $idEmpleado): array
    {
        try {
            $resultado = DB::transaction(function () use ($idLote, $data, $idEmpleado): array {
                $lote = ValidacionDistribucionData::get_lote_for_update($idLote);
                if (! $lote) {
                    return self::errorResponse('No se encontró el lote.', 404);
                }

                $motivoBloqueo = self::motivoBloqueoLote($lote, $idLote);
                if ($motivoBloqueo !== null) {
                    return self::errorResponse($motivoBloqueo, 422);
                }

                $hasIdCliente = Schema::hasColumn('lote_mineral', 'id_cliente');
                $esParticionadoBalanza = (bool) ($lote->particionado_desde_balanza ?? false);

                $updateLote = [];
                $cambios = [];

                $camposLote = [
                    'id_proveedor_minero' => ['label' => 'Proveedor minero', 'type' => 'int'],
                    'tipo_producto' => ['label' => 'Tipo de producto', 'type' => 'string'],
                    'tipo_mineral' => ['label' => 'Tipo de mineral', 'type' => 'string'],
                    'observaciones' => ['label' => 'Observaciones', 'type' => 'string'],
                    'fecha_muestreo' => ['label' => 'Fecha de muestreo', 'type' => 'date'],
                    'fecha_hora_peso_inicial' => ['label' => 'Fecha/hora peso inicial', 'type' => 'datetime'],
                    'fecha_hora_peso_final' => ['label' => 'Fecha/hora peso final', 'type' => 'datetime'],
                ];
                if ($hasIdCliente) {
                    $camposLote['id_cliente'] = ['label' => 'Cliente', 'type' => 'int'];
                }

                foreach ($camposLote as $campo => $meta) {
                    if (! array_key_exists($campo, $data)) {
                        continue;
                    }
                    $valorNuevo = self::normalizarValor($data[$campo], $meta['type']);
                    $valorAnterior = self::normalizarValor($lote->{$campo} ?? null, $meta['type']);

                    if ($valorNuevo !== $valorAnterior) {
                        $updateLote[$campo] = $valorNuevo;
                        $cambios[] = [
                            'campo_bd' => 'lote_mineral.'.$campo,
                            'campo' => $meta['label'],
                            'valor_anterior' => $valorAnterior,
                            'valor_nuevo' => $valorNuevo,
                        ];
                    }
                }

                if (! empty($updateLote)) {
                    ValidacionDistribucionData::update_lote_fields($idLote, $updateLote);
                }

                $idPuntoUpd = array_key_exists('id_punto_origen', $data) && ! empty($data['id_punto_origen'])
                    ? (int) $data['id_punto_origen']
                    : null;
                $numContactoUpd = array_key_exists('numero_contacto', $data) && trim((string) $data['numero_contacto']) !== ''
                    ? trim((string) $data['numero_contacto'])
                    : null;
                $guiaRemitenteUpd = array_key_exists('guia_remitente', $data) && trim((string) $data['guia_remitente']) !== ''
                    ? trim((string) $data['guia_remitente'])
                    : null;
                $guiaTransportistaUpd = array_key_exists('guia_transportista', $data) && trim((string) $data['guia_transportista']) !== ''
                    ? trim((string) $data['guia_transportista'])
                    : null;

                $recepActual = (! $esParticionadoBalanza && $lote->id_recepcion_unidad !== null)
                    ? ValidacionDistribucionData::get_recepcion_for_update((int) $lote->id_recepcion_unidad)
                    : null;

                if (
                    ! $esParticionadoBalanza
                    && $recepActual !== null
                    && ($idPuntoUpd !== null || $numContactoUpd !== null || $guiaRemitenteUpd !== null || $guiaTransportistaUpd !== null)
                ) {
                    $esOtrosServicios = ($recepActual->tipo_ingreso ?? null) === 'Otros Servicios';
                    $idProveedorEfectivo = array_key_exists('id_proveedor_minero', $updateLote)
                        ? $updateLote['id_proveedor_minero']
                        : ($lote->id_proveedor_minero !== null ? (int) $lote->id_proveedor_minero : null);
                    $idClienteEfectivo = $hasIdCliente
                        ? (array_key_exists('id_cliente', $updateLote)
                            ? $updateLote['id_cliente']
                            : (isset($lote->id_cliente) && $lote->id_cliente !== null ? (int) $lote->id_cliente : null))
                        : null;

                    RecepcionMineralData::upsert_guia_entrada_progresiva([
                        'id_recepcion_unidad' => (int) $lote->id_recepcion_unidad,
                        'id_empleado_registro' => $idEmpleado,
                        'emisor' => $esOtrosServicios ? 'Cliente' : 'Proveedor',
                        'id_proveedor_emisor' => ! $esOtrosServicios && $idProveedorEfectivo !== null ? (int) $idProveedorEfectivo : null,
                        'id_cliente_emisor' => $esOtrosServicios && $idClienteEfectivo !== null ? (int) $idClienteEfectivo : null,
                        'id_punto_origen' => $idPuntoUpd,
                        'numero_contacto' => $numContactoUpd,
                        'guia_remitente' => $guiaRemitenteUpd,
                        'guia_transportista' => $guiaTransportistaUpd,
                        'id_lote_mineral' => $idLote,
                    ]);
                }

                if (
                    ! $esParticionadoBalanza
                    && array_key_exists('recepcion', $data)
                    && is_array($data['recepcion'])
                    && $recepActual !== null
                ) {
                    $idRecepcion = (int) $lote->id_recepcion_unidad;
                    $recepInput = $data['recepcion'];
                    $updateRecep = [];
                    $camposRecep = [
                        'id_empresa_transporte' => ['label' => 'Empresa de transporte', 'type' => 'int'],
                        'id_vehiculo' => ['label' => 'Vehículo', 'type' => 'int'],
                        'id_vehiculo_carreta' => ['label' => 'Vehículo carreta', 'type' => 'int'],
                        'id_conductor' => ['label' => 'Conductor', 'type' => 'int'],
                        'fecha_hora_ingreso' => ['label' => 'Fecha/hora ingreso', 'type' => 'datetime'],
                    ];

                    foreach ($camposRecep as $campo => $meta) {
                        if (! array_key_exists($campo, $recepInput)) {
                            continue;
                        }
                        $valorNuevo = self::normalizarValor($recepInput[$campo], $meta['type']);
                        $valorAnterior = self::normalizarValor($recepActual->{$campo} ?? null, $meta['type']);

                        if ($valorNuevo !== $valorAnterior) {
                            $updateRecep[$campo] = $valorNuevo;
                            $cambios[] = [
                                'campo_bd' => 'recepcion_unidad.'.$campo,
                                'campo' => $meta['label'],
                                'valor_anterior' => $valorAnterior,
                                'valor_nuevo' => $valorNuevo,
                            ];
                        }
                    }

                    if (! empty($updateRecep)) {
                        ValidacionDistribucionData::update_recepcion_fields($idRecepcion, $updateRecep);
                    }
                }

                if (! empty($cambios)) {
                    $motivo = isset($data['motivo']) && trim((string) $data['motivo']) !== ''
                        ? trim((string) $data['motivo'])
                        : 'Edición de lote desde Validación y Distribución';
                    $entry = RES_CambiosLog::crear($idEmpleado, $motivo, $cambios);
                    ValidacionDistribucionData::append_lote_log_cambios($idLote, $entry);
                }

                $detalle = ValidacionDistribucionData::get_lote_detalle($idLote);

                return ApiResponse::success(
                    $detalle,
                    empty($cambios) ? 'No se detectaron cambios en el lote.' : 'Lote actualizado correctamente.'
                );
            });

            return $resultado;
        } catch (\Throwable $e) {
            return self::errorResponse('Error al actualizar el lote: '.$e->getMessage(), 500);
        }
    }

    /**
     * Verifica (de forma no bloqueante) si un correlativo DDMMYY-N ya está en uso
     * y sugiere el siguiente número libre para esa fecha.
     */
    public static function verificar_disponibilidad_ticket(
        string $fecha,
        int $numeroCorrelativo,
        ?int $excluirTicketId = null
    ): array {
        $fechaCarbon = Carbon::createFromFormat('Y-m-d', $fecha);
        if (! $fechaCarbon) {
            return self::errorResponse('Fecha inválida. Use formato YYYY-MM-DD.', 422);
        }

        $prefijo = $fechaCarbon->format('dmy');
        $correlativo = "{$prefijo}-{$numeroCorrelativo}";
        $usos = ValidacionDistribucionData::get_usos_ticket_correlativo($correlativo, $excluirTicketId);
        $siguiente = ValidacionDistribucionData::get_siguiente_numero_ticket_fecha($prefijo);

        return ApiResponse::success([
            'correlativo' => $correlativo,
            'en_uso' => count($usos) > 0,
            'usos' => $usos,
            'siguiente_disponible' => $siguiente,
        ], count($usos) > 0
            ? "El ticket {$correlativo} ya está en uso."
            : "El ticket {$correlativo} está disponible.");
    }

    /**
     * Cambia el ticket de balanza de un lote anulando el anterior y emitiendo
     * uno nuevo con la fecha y número indicados (sin reordenamiento en cascada).
     */
    public static function cambiar_correlativo_ticket_lote(
        int $idLote,
        string $fecha,
        int $nuevoNumeroCorrelativo,
        ?string $motivo,
        int $idEmpleado
    ): array {
        try {
            return DB::transaction(function () use ($idLote, $fecha, $nuevoNumeroCorrelativo, $motivo, $idEmpleado): array {
                $lote = ValidacionDistribucionData::get_lote_for_update($idLote);
                if (! $lote) {
                    return self::errorResponse('No se encontró el lote.', 404);
                }

                $motivoBloqueo = self::motivoBloqueoLote($lote, $idLote);
                if ($motivoBloqueo !== null) {
                    return self::errorResponse($motivoBloqueo, 422);
                }

                $ticketActivo = TicketBalanzaData::get_activo_lote($idLote, true);
                if (! $ticketActivo) {
                    return self::errorResponse('El lote no tiene un ticket de balanza asignado.', 422);
                }

                return self::ejecutar_cambio_ticket(
                    idLoteOrigen: $idLote,
                    idParticionOrigen: null,
                    idTicketOrigen: (int) $ticketActivo->id,
                    etiquetaOrigen: 'lote '.($lote->correlativo ?? ('#'.$idLote)),
                    fecha: $fecha,
                    nuevoNumero: $nuevoNumeroCorrelativo,
                    motivo: $motivo,
                    idEmpleado: $idEmpleado
                );
            });
        } catch (\Throwable $e) {
            return self::errorResponse('Error al cambiar el ticket de balanza: '.$e->getMessage(), 500);
        }
    }

    /**
     * Cambia el ticket de balanza de una partición anulando el anterior y emitiendo
     * uno nuevo con la fecha y número indicados (sin reordenamiento en cascada).
     */
    public static function cambiar_correlativo_ticket_particion(
        int $idParticion,
        string $fecha,
        int $nuevoNumeroCorrelativo,
        ?string $motivo,
        int $idEmpleado
    ): array {
        try {
            return DB::transaction(function () use ($idParticion, $fecha, $nuevoNumeroCorrelativo, $motivo, $idEmpleado): array {
                $particion = ValidacionDistribucionData::get_particion_for_update($idParticion);
                if (! $particion) {
                    return self::errorResponse('No se encontró la partición.', 404);
                }

                $idLote = (int) $particion->id_lote_mineral;
                $lote = ValidacionDistribucionData::get_lote_for_update($idLote);
                if (! $lote) {
                    return self::errorResponse('No se encontró el lote padre de la partición.', 404);
                }

                $motivoBloqueo = self::motivoBloqueoLote($lote, $idLote);
                if ($motivoBloqueo !== null) {
                    return self::errorResponse($motivoBloqueo, 422);
                }

                $ticketActivo = TicketBalanzaData::get_activo_particion($idParticion, true);
                if (! $ticketActivo) {
                    return self::errorResponse('La partición no tiene un ticket de balanza asignado.', 422);
                }

                return self::ejecutar_cambio_ticket(
                    idLoteOrigen: $idLote,
                    idParticionOrigen: $idParticion,
                    idTicketOrigen: (int) $ticketActivo->id,
                    etiquetaOrigen: 'partición '.($particion->correlativo ?? ('#'.$idParticion)),
                    fecha: $fecha,
                    nuevoNumero: $nuevoNumeroCorrelativo,
                    motivo: $motivo,
                    idEmpleado: $idEmpleado
                );
            });
        } catch (\Throwable $e) {
            return self::errorResponse('Error al cambiar el ticket de balanza: '.$e->getMessage(), 500);
        }
    }

    /**
     * Anula el ticket anterior y crea uno nuevo con fecha/número elegidos libremente.
     * No bloquea por duplicados ni desplaza otros tickets.
     * Debe invocarse dentro de `DB::transaction()`.
     */
    private static function ejecutar_cambio_ticket(
        int $idLoteOrigen,
        ?int $idParticionOrigen,
        int $idTicketOrigen,
        string $etiquetaOrigen,
        string $fecha,
        int $nuevoNumero,
        ?string $motivo,
        int $idEmpleado
    ): array {
        $ticketOrigen = ValidacionDistribucionData::get_ticket_for_update($idTicketOrigen);
        if (! $ticketOrigen) {
            return self::errorResponse('No se encontró el ticket de balanza asociado.', 404);
        }

        $fechaCarbon = Carbon::createFromFormat('Y-m-d', $fecha);
        if (! $fechaCarbon) {
            return self::errorResponse('Fecha inválida. Use formato YYYY-MM-DD.', 422);
        }

        $correlativoActual = (string) ($ticketOrigen->correlativo ?? '');
        $numeroAnterior = $ticketOrigen->numero_correlativo !== null
            ? (int) $ticketOrigen->numero_correlativo
            : null;
        $prefijo = $fechaCarbon->format('dmy');
        $nuevoCorrelativo = "{$prefijo}-{$nuevoNumero}";

        if ($nuevoCorrelativo === $correlativoActual) {
            return ApiResponse::success([
                'id_ticket_anterior' => $idTicketOrigen,
                'id_ticket_nuevo' => $idTicketOrigen,
                'correlativo_anterior' => $correlativoActual,
                'correlativo_nuevo' => $correlativoActual,
                'numero_anterior' => $numeroAnterior,
                'numero_nuevo' => $nuevoNumero,
                'fecha_nueva' => $fecha,
                'sin_cambios' => true,
                'duplicados' => [],
            ], 'El ticket ya tiene ese código. No se realizaron cambios.');
        }

        // 1) Consultar duplicados activos únicamente de forma informativa (NO bloqueante).
        $duplicados = ValidacionDistribucionData::get_usos_ticket_correlativo($nuevoCorrelativo, $idTicketOrigen);

        // 2) Anular el ticket anterior dejando rastro de auditoría.
        ValidacionDistribucionData::anular_ticket_balanza(
            idTicket: $idTicketOrigen,
            idLote: $idParticionOrigen === null ? $idLoteOrigen : null,
            idParticion: $idParticionOrigen
        );

        // 3) Insertar nuevo ticket con la fecha y número indicados.
        //    La relación vive en `ticket_balanza` (`id_lote_mineral` / `id_particion_lote_mineral`).
        $nuevoValues = [
            'correlativo' => $nuevoCorrelativo,
            'numero_correlativo' => $nuevoNumero,
            'id_lote_mineral' => $idParticionOrigen === null ? $idLoteOrigen : null,
            'id_particion_lote_mineral' => $idParticionOrigen,
            'created_at' => $fecha.' '.now()->format('H:i:s'),
        ];
        if (ValidacionDistribucionData::has_column_ticket_esta_anulado()) {
            $nuevoValues['esta_anulado'] = 0;
        }
        $idTicketNuevo = ValidacionDistribucionData::insert_ticket_balanza($nuevoValues);

        // 4) Auditoría en `lote_mineral.log_cambios`.
        $motivoFinal = $motivo !== null && trim($motivo) !== ''
            ? trim($motivo)
            : "Cambio de ticket ({$correlativoActual} anulado → nuevo {$nuevoCorrelativo})";

        $cambiosLog = [[
            'campo_bd' => 'ticket_balanza.correlativo',
            'campo' => "Correlativo ticket ({$etiquetaOrigen})",
            'valor_anterior' => $correlativoActual,
            'valor_nuevo' => $nuevoCorrelativo,
        ]];
        $logEntry = RES_CambiosLog::crear($idEmpleado, $motivoFinal, $cambiosLog);
        ValidacionDistribucionData::append_lote_log_cambios($idLoteOrigen, $logEntry);

        return ApiResponse::success([
            'id_ticket_anterior' => $idTicketOrigen,
            'id_ticket_nuevo' => $idTicketNuevo,
            'correlativo_anterior' => $correlativoActual,
            'correlativo_nuevo' => $nuevoCorrelativo,
            'numero_anterior' => $numeroAnterior,
            'numero_nuevo' => $nuevoNumero,
            'fecha_nueva' => $fecha,
            'sin_cambios' => false,
            'duplicados' => $duplicados,
        ], "Ticket actualizado: {$correlativoActual} (anulado) → {$nuevoCorrelativo}.");
    }

    /**
     * Normaliza un valor según tipo para comparación y persistencia.
     */
    private static function normalizarValor(mixed $valor, string $type): mixed
    {
        if ($valor === null || $valor === '') {
            return null;
        }

        return match ($type) {
            'int' => (int) $valor,
            'date' => date('Y-m-d', strtotime((string) $valor)),
            'datetime' => date('Y-m-d H:i:s', strtotime((string) $valor)),
            default => trim((string) $valor),
        };
    }

    /**
     * Validar un lote: trae peso, capacidad, suma de particiones y bandera puede_cerrar.
     */
    public static function get_validar_lote(int $idLote): array
    {
        $lote = ValidacionDistribucionData::get_lote_con_vehiculo($idLote);
        if (! $lote) {
            return self::errorResponse('No se encontró el lote o no tiene vehículo asociado.', 404);
        }

        $suma = ValidacionDistribucionData::get_suma_peso_neto_particiones($idLote);
        $cantidad = ValidacionDistribucionData::count_particiones($idLote);
        $diferencia = round(abs((float) $lote->lote_peso_neto - $suma), 2);

        return ApiResponse::success([
            'id_lote_mineral' => (int) $lote->id_lote_mineral,
            'lote_correlativo' => $lote->lote_correlativo,
            'lote_peso_neto' => (float) $lote->lote_peso_neto,
            'vehiculo_placa' => $lote->vehiculo_placa,
            'vehiculo_capacidad' => (float) $lote->vehiculo_capacidad,
            'excedente' => (float) $lote->excedente,
            'cantidad_particiones' => $cantidad,
            'suma_peso_neto_particiones' => $suma,
            'diferencia' => $diferencia,
            'puede_cerrar' => $cantidad > 0 && $diferencia <= 0.01,
        ], 'Validación del lote obtenida correctamente.');
    }

    /**
     * Listar particiones de un lote.
     */
    public static function get_particiones(int $idLote): array
    {
        $data = ValidacionDistribucionData::get_particiones($idLote);

        return ApiResponse::success($data, 'Particiones obtenidas correctamente.');
    }

    /**
     * Detalle de una particion.
     */
    public static function get_particion(int $idParticion): array
    {
        $particion = ValidacionDistribucionData::get_particion_hydrated($idParticion);
        if (! $particion) {
            return self::errorResponse('No se encontró la partición.', 404);
        }

        return ApiResponse::success($particion, 'Partición obtenida correctamente.');
    }

    /**
     * Crear una partición.
     *
     * @param  array{
     *   peso_inicial?: float|null, fecha_hora_peso_inicial?: string|null,
     *   peso_final?: float|null, fecha_hora_peso_final?: string|null,
     *   peso_neto?: float|null,
     *   recepcion?: array{id_vehiculo?: int|null, id_conductor?: int|null, id_sucursal?: int|null, fecha_hora_ingreso?: string|null, fecha_hora_salida?: string|null, id_vehiculo_carreta?: int|null, id_empresa_transporte?: int|null, id_tipo_vehiculo?: int|null},
     *   id_empleado_registro?: int|null
     * }  $data
     */
    public static function crear_particion(int $idLote, array $data): array
    {
        try {
            DB::beginTransaction();

            $lote = ValidacionDistribucionData::get_lote_for_update($idLote);
            if (! $lote) {
                DB::rollBack();

                return self::errorResponse('No se encontró el lote.', 404);
            }

            $motivoBloqueo = self::motivoBloqueoLote($lote, $idLote);
            if ($motivoBloqueo !== null) {
                DB::rollBack();

                return self::errorResponse($motivoBloqueo, 422);
            }

            if ((bool) ($lote->particionado_desde_balanza ?? false)) {
                DB::rollBack();

                return self::errorResponse('Este lote ya fue particionado desde balanza.', 422);
            }

            $countExistentes = ValidacionDistribucionData::count_particiones($idLote);
            $esPrimera = $countExistentes === 0;

            $fechaPesoInicialInput = ! empty($data['fecha_hora_peso_inicial'])
                ? date('Y-m-d H:i:s', strtotime($data['fecha_hora_peso_inicial']))
                : null;
            $fechaPesoFinalInput = ! empty($data['fecha_hora_peso_final'])
                ? date('Y-m-d H:i:s', strtotime($data['fecha_hora_peso_final']))
                : null;

            $creaciones = [];
            $estadoPart = EstadoBase::Activo;

            if ($esPrimera) {
                $parentRecepcion = $lote->id_recepcion_unidad !== null
                    ? ValidacionDistribucionData::get_recepcion_raw((int) $lote->id_recepcion_unidad)
                    : null;

                $recepcionInput = $data['recepcion'] ?? [];

                if ($parentRecepcion) {
                    $copia = $parentRecepcion;
                    unset($copia->id);
                    $copia->es_recepcion_ficticia = 1;
                    $copia->es_programacion = 0;
                    $copia->created_at = now();
                    $copia->estado = 'Fuera de Planta';
                    $copia->estado_salida = 'Vacío';
                    $copia->estado_pesaje = 'Pesado';
                    $copiaArr = (array) $copia;

                    foreach (self::CAMPOS_RECEPCION_ENTEROS as $campo) {
                        if (! empty($recepcionInput[$campo])) {
                            $copiaArr[$campo] = (int) $recepcionInput[$campo];
                        }
                    }

                    $proveedorHeredado = self::proveedorHeredado(
                        $lote,
                        $lote->id_recepcion_unidad !== null ? (int) $lote->id_recepcion_unidad : null
                    );

                    if (! empty($recepcionInput['fecha_hora_ingreso'])) {
                        $copiaArr['fecha_hora_ingreso'] = date('Y-m-d H:i:s', strtotime($recepcionInput['fecha_hora_ingreso']));
                    }
                    if (! empty($recepcionInput['fecha_hora_salida'])) {
                        $copiaArr['fecha_hora_salida'] = date('Y-m-d H:i:s', strtotime($recepcionInput['fecha_hora_salida']));
                    }

                    $idRecepA = ValidacionDistribucionData::insert_recepcion_unidad($copiaArr);
                    if (($parentRecepcion->tipo_ingreso ?? null) === 'Otros Servicios') {
                        $idClientePadre = isset($lote->id_cliente) && $lote->id_cliente !== null
                            ? (int) $lote->id_cliente
                            : null;
                        ValidacionDistribucionData::registrar_cliente_recepcion($idRecepA, $idClientePadre);
                    } else {
                        ValidacionDistribucionData::registrar_proveedor_recepcion($idRecepA, $proveedorHeredado);
                    }
                } else {
                    $idRecepA = (int) self::crearRecepcionFicticia($lote, $data, $recepcionInput)->id;
                }

                $ticketLote = TicketBalanzaData::get_activo_lote($idLote);
                $creaciones[] = [
                    'letra' => self::letraPara($countExistentes),
                    'idRecepcion' => $idRecepA,
                    'idTicketReasignar' => $ticketLote ? (int) $ticketLote->id : null,
                    'fechaPesoInicial' => $lote->fecha_hora_peso_inicial ?? null,
                    'fechaPesoFinal' => $lote->fecha_hora_peso_final ?? null,
                ];

                $idRecepB = (int) self::crearRecepcionFicticia($lote, $data, $recepcionInput)->id;
                $creaciones[] = [
                    'letra' => self::letraPara($countExistentes + 1),
                    'idRecepcion' => $idRecepB,
                    'idTicketReasignar' => null,
                    'fechaPesoInicial' => $fechaPesoInicialInput,
                    'fechaPesoFinal' => $fechaPesoFinalInput,
                ];
            } else {
                $recepcionInput = $data['recepcion'] ?? [];
                $idRecep = (int) self::crearRecepcionFicticia($lote, $data, $recepcionInput)->id;
                $creaciones[] = [
                    'letra' => self::letraPara($countExistentes),
                    'idRecepcion' => $idRecep,
                    'idTicketReasignar' => null,
                    'fechaPesoInicial' => $fechaPesoInicialInput,
                    'fechaPesoFinal' => $fechaPesoFinalInput,
                ];
            }

            $pesoInicial = (float) ($data['peso_inicial'] ?? 0);
            $pesoFinal = (float) ($data['peso_final'] ?? 0);
            $pesoNeto = isset($data['peso_neto']) && $data['peso_neto'] !== null
                ? (float) $data['peso_neto']
                : round($pesoInicial - $pesoFinal, 2);

            $idsCreadas = [];
            foreach ($creaciones as $c) {
                $idPart = ValidacionDistribucionData::insert_particion([
                    'id_lote_mineral' => $idLote,
                    'id_recepcion_unidad' => $c['idRecepcion'],
                    'correlativo' => $lote->correlativo.'-'.$c['letra'],
                    'particion' => $c['letra'],
                    'peso_inicial' => $pesoInicial,
                    'fecha_hora_peso_inicial' => $c['fechaPesoInicial'],
                    'peso_final' => $pesoFinal,
                    'fecha_hora_peso_final' => $c['fechaPesoFinal'],
                    'peso_neto' => $pesoNeto,
                    'estado' => $estadoPart->value,
                ]);
                if (! empty($c['idTicketReasignar'])) {
                    TicketBalanzaData::reasignar_ticket_a_particion((int) $c['idTicketReasignar'], $idPart);
                }
                $idsCreadas[] = $idPart;
            }

            if ($esPrimera && ! empty($idsCreadas)) {
                $idPartA = $idsCreadas[0];
                $guiasPadre = DB::table('lote_guia')
                    ->where('id_lote_mineral', $idLote)
                    ->whereNull('id_particion_lote_mineral')
                    ->get();

                $transferidas = 0;
                foreach ($guiasPadre as $gp) {
                    DB::table('lote_guia')->insert([
                        'id_guia' => (int) $gp->id_guia,
                        'id_lote_mineral' => null,
                        'id_particion_lote_mineral' => $idPartA,
                        'created_at' => now()->toDateTimeString(),
                    ]);
                    $transferidas++;
                }

                if ($transferidas === 0 && $lote->id_recepcion_unidad !== null) {
                    $hasIdClienteGuia = Schema::hasColumn('lote_mineral', 'id_cliente');
                    $idProvPadreGuia = $lote->id_proveedor_minero !== null ? (int) $lote->id_proveedor_minero : null;
                    $idCliPadreGuia = $hasIdClienteGuia && isset($lote->id_cliente) && $lote->id_cliente !== null
                        ? (int) $lote->id_cliente
                        : null;

                    $guiaPadre = DB::table('guia')
                        ->where('id_recepcion_unidad', (int) $lote->id_recepcion_unidad)
                        ->where('momento', 'Entrada')
                        ->where(static function ($q) {
                            $q->whereNull('estado')
                                ->orWhere('estado', '!=', EstadoBase::Eliminado->value);
                        })
                        ->where(static function ($q) use ($idProvPadreGuia, $idCliPadreGuia) {
                            if ($idProvPadreGuia !== null) {
                                $q->orWhere('id_proveedor_emisor', $idProvPadreGuia);
                            }
                            if ($idCliPadreGuia !== null) {
                                $q->orWhere('id_cliente_emisor', $idCliPadreGuia);
                            }
                            $q->orWhere(static function ($qNull) {
                                $qNull->whereNull('id_proveedor_emisor')
                                    ->whereNull('id_cliente_emisor');
                            });
                        })
                        ->orderBy('id', 'asc')
                        ->first();

                    if ($guiaPadre) {
                        DB::table('lote_guia')->insert([
                            'id_guia' => (int) $guiaPadre->id,
                            'id_lote_mineral' => null,
                            'id_particion_lote_mineral' => $idPartA,
                            'created_at' => now()->toDateTimeString(),
                        ]);
                    }
                }
            }

            $idPuntoGuia = ! empty($data['id_punto_origen']) ? (int) $data['id_punto_origen'] : null;
            $numContactoGuia = array_key_exists('numero_contacto', $data) && trim((string) $data['numero_contacto']) !== ''
                ? trim((string) $data['numero_contacto'])
                : null;
            $guiaRemitente = array_key_exists('guia_remitente', $data) && trim((string) $data['guia_remitente']) !== ''
                ? trim((string) $data['guia_remitente'])
                : null;
            $guiaTransportista = array_key_exists('guia_transportista', $data) && trim((string) $data['guia_transportista']) !== ''
                ? trim((string) $data['guia_transportista'])
                : null;

            if (
                ! empty($idsCreadas)
                && ($idPuntoGuia !== null || $numContactoGuia !== null || $guiaRemitente !== null || $guiaTransportista !== null)
            ) {
                $idxDestino = count($creaciones) - 1;
                $idPartDestino = $idsCreadas[$idxDestino];
                $idRecepDestino = $creaciones[$idxDestino]['idRecepcion'];
                $recepDestino = ValidacionDistribucionData::get_recepcion_raw($idRecepDestino);
                $esOtrosGuia = ($recepDestino->tipo_ingreso ?? null) === 'Otros Servicios';
                $idClienteLote = Schema::hasColumn('lote_mineral', 'id_cliente') && isset($lote->id_cliente) && $lote->id_cliente !== null
                    ? (int) $lote->id_cliente
                    : null;
                $idProvLote = self::proveedorHeredado(
                    $lote,
                    $lote->id_recepcion_unidad !== null ? (int) $lote->id_recepcion_unidad : null
                );

                RecepcionMineralData::upsert_guia_entrada_progresiva([
                    'id_recepcion_unidad' => $idRecepDestino,
                    'id_empleado_registro' => ! empty($data['id_empleado_registro']) ? (int) $data['id_empleado_registro'] : null,
                    'emisor' => $esOtrosGuia ? 'Cliente' : 'Proveedor',
                    'id_proveedor_emisor' => ! $esOtrosGuia ? $idProvLote : null,
                    'id_cliente_emisor' => $esOtrosGuia ? $idClienteLote : null,
                    'id_punto_origen' => $idPuntoGuia,
                    'numero_contacto' => $numContactoGuia,
                    'guia_remitente' => $guiaRemitente,
                    'guia_transportista' => $guiaTransportista,
                    'id_lote_mineral' => null,
                    'id_particion_lote_mineral' => $idPartDestino,
                ]);
            }

            if ((int) $lote->tiene_particion === 0) {
                ValidacionDistribucionData::update_lote_fields($idLote, [
                    'tiene_particion' => 1,
                ]);
            }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();

            return self::errorResponse('Error al crear la partición: '.$e->getMessage(), 500);
        }

        self::recalcularPesosNoBloqueadas($idLote);

        $particiones = ParticionLoteMineral::whereIn('id', $idsCreadas)
            ->orderBy('id')
            ->get()
            ->all();

        $cantidad = count($particiones);
        $msg = $cantidad > 1
            ? "{$cantidad} particiones creadas correctamente. El backend redistribuyó los pesos entre las particiones no bloqueadas."
            : 'Partición creada correctamente con valores en cero. El backend redistribuyó los pesos entre las particiones no bloqueadas.';

        return ApiResponse::success($particiones, $msg);
    }

    /**
     * Genera la letra para una partición (A, B, C, ..., Z, AA, AB, ...).
     */
    private static function letraPara(int $n): string
    {
        $letra = '';
        $m = $n + 1;
        while ($m > 0) {
            $m--;
            $letra = chr(65 + ($m % 26)).$letra;
            $m = intdiv($m, 26);
        }

        return $letra;
    }

    /**
     * Datos de la recepción que hereda una partición ficticia desde su lote padre.
     *
     * @return array{id_vehiculo: int|null, id_vehiculo_carreta: int|null, id_conductor: int|null, id_empresa_transporte: int|null, id_tipo_vehiculo: int|null, id_proveedor_minero: int|null, id_sucursal: int|null}
     */
    private static function datosRecepcionHeredados(object $lote): array
    {
        $heredado = [
            'id_vehiculo' => null,
            'id_vehiculo_carreta' => null,
            'id_conductor' => null,
            'id_empresa_transporte' => null,
            'id_tipo_vehiculo' => null,
            'id_proveedor_minero' => null,
            'id_sucursal' => null,
        ];

        $idProveedorLote = $lote->id_proveedor_minero !== null
            ? (int) $lote->id_proveedor_minero
            : null;

        if ($lote->id_recepcion_unidad === null) {
            $heredado['id_proveedor_minero'] = $idProveedorLote;

            return $heredado;
        }

        $padre = ValidacionDistribucionData::get_recepcion_raw((int) $lote->id_recepcion_unidad);
        if ($padre === null) {
            $heredado['id_proveedor_minero'] = $idProveedorLote;

            return $heredado;
        }

        $heredado['id_vehiculo'] = $padre->id_vehiculo !== null ? (int) $padre->id_vehiculo : null;
        $heredado['id_vehiculo_carreta'] = $padre->id_vehiculo_carreta !== null ? (int) $padre->id_vehiculo_carreta : null;
        $heredado['id_conductor'] = $padre->id_conductor !== null ? (int) $padre->id_conductor : null;
        $heredado['id_empresa_transporte'] = $padre->id_empresa_transporte !== null ? (int) $padre->id_empresa_transporte : null;
        $heredado['id_tipo_vehiculo'] = $padre->id_tipo_vehiculo !== null ? (int) $padre->id_tipo_vehiculo : null;
        $heredado['id_sucursal'] = $padre->id_sucursal !== null ? (int) $padre->id_sucursal : null;
        $heredado['id_proveedor_minero'] = $idProveedorLote
            ?? ValidacionDistribucionData::get_proveedor_principal_recepcion((int) $padre->id);

        return $heredado;
    }

    /**
     * Proveedor que hereda una partición desde el lote padre.
     */
    private static function proveedorHeredado(object $lote, ?int $idRecepcionPadre): ?int
    {
        if ($lote->id_proveedor_minero !== null) {
            return (int) $lote->id_proveedor_minero;
        }

        return ValidacionDistribucionData::get_proveedor_principal_recepcion($idRecepcionPadre);
    }

    /**
     * Crea una RecepcionUnidad ficticia nueva y devuelve el modelo creado.
     */
    private static function crearRecepcionFicticia(
        object $lote,
        array $data,
        ?array $recepcionInput = null
    ): RecepcionUnidad {
        $heredado = self::datosRecepcionHeredados($lote);
        $idSucursalPadre = $heredado['id_sucursal'];

        $idEmpleadoRegistro = (int) ($data['id_empleado_registro'] ?? auth()->id() ?? 0);
        if ($idEmpleadoRegistro === 0 && $lote->id_recepcion_unidad !== null) {
            $idEmpleadoRegistro = ValidacionDistribucionData::get_empleado_recepcion((int) $lote->id_recepcion_unidad) ?? 1;
        }
        if ($idEmpleadoRegistro === 0) {
            $idEmpleadoRegistro = 1;
        }

        if ($recepcionInput === null) {
            $fechaIngreso = now()->toDateTimeString();
            $idVehiculo = $heredado['id_vehiculo'];
            $idVehiculoCarreta = $heredado['id_vehiculo_carreta'];
            $idConductor = $heredado['id_conductor'];
            $idSucursal = $idSucursalPadre;
            $idEmpresaTransporte = $heredado['id_empresa_transporte'];
            $idTipoVehiculo = $heredado['id_tipo_vehiculo'];
        } else {
            $fechaIngreso = ! empty($recepcionInput['fecha_hora_ingreso'])
                ? date('Y-m-d H:i:s', strtotime($recepcionInput['fecha_hora_ingreso']))
                : now()->toDateTimeString();
            $idVehiculo = ! empty($recepcionInput['id_vehiculo']) ? (int) $recepcionInput['id_vehiculo'] : $heredado['id_vehiculo'];
            $idVehiculoCarreta = ! empty($recepcionInput['id_vehiculo_carreta']) ? (int) $recepcionInput['id_vehiculo_carreta'] : $heredado['id_vehiculo_carreta'];
            $idConductor = ! empty($recepcionInput['id_conductor']) ? (int) $recepcionInput['id_conductor'] : $heredado['id_conductor'];
            $idSucursal = ! empty($recepcionInput['id_sucursal']) ? (int) $recepcionInput['id_sucursal'] : $idSucursalPadre;
            $idEmpresaTransporte = ! empty($recepcionInput['id_empresa_transporte']) ? (int) $recepcionInput['id_empresa_transporte'] : $heredado['id_empresa_transporte'];
            $idTipoVehiculo = ! empty($recepcionInput['id_tipo_vehiculo']) ? (int) $recepcionInput['id_tipo_vehiculo'] : $heredado['id_tipo_vehiculo'];
        }

        $parentRecepcion = $lote->id_recepcion_unidad !== null
            ? ValidacionDistribucionData::get_recepcion_raw((int) $lote->id_recepcion_unidad)
            : null;
        $tipoIngreso = $parentRecepcion->tipo_ingreso ?? 'Recepción de Mineral';

        $recepcion = RecepcionUnidad::create([
            'id_empleado_recepcion' => $idEmpleadoRegistro,
            'id_vehiculo' => $idVehiculo,
            'id_vehiculo_carreta' => $idVehiculoCarreta,
            'id_empresa_transporte' => $idEmpresaTransporte,
            'id_tipo_vehiculo' => $idTipoVehiculo,
            'id_conductor' => $idConductor,
            'tipo_ingreso' => $tipoIngreso,
            'fecha_hora_ingreso' => $fechaIngreso,
            'fecha_hora_salida' => date('Y-m-d H:i:s', strtotime($fechaIngreso.' +2 hours')),
            'fecha_hora_inicio_pesaje' => date('Y-m-d H:i:s', strtotime($fechaIngreso.' +30 minutes')),
            'fecha_hora_final_pesaje' => date('Y-m-d H:i:s', strtotime($fechaIngreso.' +40 minutes')),
            'evidencias' => null,
            'observacion' => null,
            'observacion_salida' => null,
            'estado' => 'Fuera de Planta',
            'estado_salida' => 'Vacío',
            'estado_pesaje' => 'Pesado',
            'id_sucursal' => $idSucursal,
            'id_empleado_autoriza' => null,
            'es_programacion' => 0,
            'fecha_estimada_llegada' => null,
            'es_recepcion_ficticia' => true,
        ]);

        if ($tipoIngreso === 'Otros Servicios') {
            $idClientePadre = isset($lote->id_cliente) && $lote->id_cliente !== null
                ? (int) $lote->id_cliente
                : null;
            ValidacionDistribucionData::registrar_cliente_recepcion((int) $recepcion->id, $idClientePadre);
        } else {
            ValidacionDistribucionData::registrar_proveedor_recepcion((int) $recepcion->id, $heredado['id_proveedor_minero']);
        }

        return $recepcion;
    }

    /**
     * Genera un TicketBalanza nuevo y devuelve su id.
     */
    private static function crearTicketBalanza(
        ?int $idLoteMineral = null,
        ?int $idParticionLoteMineral = null
    ): int {
        $ticketData = CorrelativoHelper::generar(
            tabla: 'ticket_balanza',
            prefijo: '',
            filtros: [],
            longitudCeros: 0,
            reseteo: Periodo::Diario,
            formatoFecha: 'dmy',
            incluirPrefijo: false,
        );

        $values = [
            'correlativo' => $ticketData['correlativo'],
            'numero_correlativo' => $ticketData['numero_correlativo'],
            'id_lote_mineral' => $idLoteMineral,
            'id_particion_lote_mineral' => $idParticionLoteMineral,
            'created_at' => now(),
        ];

        if (ValidacionDistribucionData::has_column_ticket_esta_anulado()) {
            $values['esta_anulado'] = 0;
        }

        return ValidacionDistribucionData::insert_ticket_balanza($values);
    }

    /**
     * Registrar peso inicial de una partición (crea ticket_balanza).
     *
     * @param  array{peso_inicial: float, fecha_hora_peso_inicial: string}  $data
     */
    public static function registrar_peso_inicial(int $idParticion, array $data): array
    {
        $particion = ParticionLoteMineral::find($idParticion);
        if (! $particion) {
            return self::errorResponse('No se encontró la partición.', 404);
        }
        if (TicketBalanzaData::exists_activo_particion($idParticion)) {
            return self::errorResponse('La partición ya tiene un ticket de balanza asignado.', 422);
        }

        try {
            DB::transaction(function () use ($idParticion, $data): void {
                self::crearTicketBalanza(idParticionLoteMineral: $idParticion);
                ValidacionDistribucionData::update_particion_fields($idParticion, [
                    'peso_inicial' => (float) $data['peso_inicial'],
                    'fecha_hora_peso_inicial' => date('Y-m-d H:i:s', strtotime($data['fecha_hora_peso_inicial'])),
                ]);
            });
        } catch (\Throwable $e) {
            return self::errorResponse('Error al registrar peso inicial: '.$e->getMessage(), 500);
        }

        return ApiResponse::success(
            ValidacionDistribucionData::get_particion_hydrated($idParticion),
            'Peso inicial registrado correctamente.'
        );
    }

    /**
     * Registrar peso final de una partición.
     *
     * @param  array{peso_final: float, fecha_hora_peso_final: string}  $data
     */
    public static function registrar_peso_final(int $idParticion, array $data): array
    {
        $particion = ParticionLoteMineral::find($idParticion);
        if (! $particion) {
            return self::errorResponse('No se encontró la partición.', 404);
        }

        $pesoFinal = (float) $data['peso_final'];
        $pesoNeto = round(((float) $particion->peso_inicial) - $pesoFinal, 2);

        ValidacionDistribucionData::update_particion_fields($idParticion, [
            'peso_final' => $pesoFinal,
            'fecha_hora_peso_final' => date('Y-m-d H:i:s', strtotime($data['fecha_hora_peso_final'])),
            'peso_neto' => $pesoNeto,
            'estado' => EstadoBase::Inactivo->value,
        ]);

        return ApiResponse::success(
            ValidacionDistribucionData::get_particion_hydrated($idParticion),
            'Peso final registrado correctamente.'
        );
    }

    /**
     * Actualizar una partición (pesos, fechas, bloqueo, estado, campos alternos y recepción).
     * Bloquea si el lote padre está valorizado o tiene valorización viva.
     *
     * @param  array{
     *   peso_inicial?: float|null, peso_final?: float|null, peso_neto?: float|null,
     *   fecha_hora_peso_inicial?: string|null, fecha_hora_peso_final?: string|null,
     *   es_bloqueado?: bool|null, estado?: string|null,
     *   con_codigo_temporal?: bool|null, muestreo_confirmado?: bool|null,
     *   recepcion?: array{id_vehiculo?: int|null, id_vehiculo_carreta?: int|null, id_conductor?: int|null, id_sucursal?: int|null, id_empresa_transporte?: int|null, id_tipo_vehiculo?: int|null, fecha_hora_ingreso?: string|null, fecha_hora_salida?: string|null}|null
     * }  $data
     */
    public static function update_particion(int $idParticion, array $data): array
    {
        $particion = ParticionLoteMineral::find($idParticion);
        if (! $particion) {
            return self::errorResponse('No se encontró la partición.', 404);
        }

        $idLote = (int) $particion->id_lote_mineral;
        $estadoAnterior = (string) ($particion->estado?->value ?? '');
        $hasBloqueadoCol = ValidacionDistribucionData::has_column_es_bloqueado();
        $bloqueadoAnterior = $hasBloqueadoCol ? (bool) $particion->es_bloqueado : false;
        $estadoCambio = false;
        $bloqueoCambio = false;

        try {
            $error = DB::transaction(function () use (
                $idParticion,
                $idLote,
                $particion,
                $data,
                $estadoAnterior,
                $bloqueadoAnterior,
                $hasBloqueadoCol,
                &$estadoCambio,
                &$bloqueoCambio
            ): ?array {
                $lotePadre = ValidacionDistribucionData::get_lote_for_update($idLote);
                if (! $lotePadre) {
                    return self::errorResponse('No se encontró el lote padre de la partición.', 404);
                }

                $motivoBloqueo = self::motivoBloqueoLote($lotePadre, $idLote);
                if ($motivoBloqueo !== null) {
                    return self::errorResponse($motivoBloqueo, 422);
                }

                $updateFields = [];
                if (array_key_exists('peso_inicial', $data) && $data['peso_inicial'] !== null) {
                    $updateFields['peso_inicial'] = round((float) $data['peso_inicial'], 2);
                }
                if (array_key_exists('peso_final', $data) && $data['peso_final'] !== null) {
                    $updateFields['peso_final'] = round((float) $data['peso_final'], 2);
                }
                if (array_key_exists('peso_neto', $data) && $data['peso_neto'] !== null) {
                    $updateFields['peso_neto'] = round((float) $data['peso_neto'], 2);
                }
                if (array_key_exists('fecha_hora_peso_inicial', $data) && $data['fecha_hora_peso_inicial'] !== null) {
                    $updateFields['fecha_hora_peso_inicial'] = date('Y-m-d H:i:s', strtotime($data['fecha_hora_peso_inicial']));
                }
                if (array_key_exists('fecha_hora_peso_final', $data) && $data['fecha_hora_peso_final'] !== null) {
                    $updateFields['fecha_hora_peso_final'] = date('Y-m-d H:i:s', strtotime($data['fecha_hora_peso_final']));
                }
                if (array_key_exists('es_bloqueado', $data) && $hasBloqueadoCol) {
                    $nuevoBloqueado = (bool) $data['es_bloqueado'];
                    if ($nuevoBloqueado !== $bloqueadoAnterior) {
                        $bloqueoCambio = true;
                    }
                    $updateFields['es_bloqueado'] = $nuevoBloqueado ? 1 : 0;
                }
                if (array_key_exists('estado', $data) && $data['estado'] !== null) {
                    if ((string) $data['estado'] !== $estadoAnterior) {
                        $estadoCambio = true;
                    }
                    $updateFields['estado'] = $data['estado'];
                }
                if (array_key_exists('con_codigo_temporal', $data) && $data['con_codigo_temporal'] !== null) {
                    $updateFields['con_codigo_temporal'] = $data['con_codigo_temporal'] ? 1 : 0;
                }
                if (array_key_exists('muestreo_confirmado', $data) && $data['muestreo_confirmado'] !== null) {
                    $updateFields['muestreo_confirmado'] = $data['muestreo_confirmado'] ? 1 : 0;
                }

                if (! empty($updateFields)) {
                    ValidacionDistribucionData::update_particion_fields($idParticion, $updateFields);
                }

                if (array_key_exists('recepcion', $data) && is_array($data['recepcion']) && $particion->id_recepcion_unidad !== null) {
                    $recepUpdate = [];
                    $recep = $data['recepcion'];

                    foreach (self::CAMPOS_RECEPCION_ENTEROS as $campo) {
                        if (array_key_exists($campo, $recep)) {
                            $recepUpdate[$campo] = ! empty($recep[$campo]) ? (int) $recep[$campo] : null;
                        }
                    }
                    if (array_key_exists('fecha_hora_ingreso', $recep) && $recep['fecha_hora_ingreso'] !== null) {
                        $recepUpdate['fecha_hora_ingreso'] = date('Y-m-d H:i:s', strtotime($recep['fecha_hora_ingreso']));
                    }
                    if (array_key_exists('fecha_hora_salida', $recep) && $recep['fecha_hora_salida'] !== null) {
                        $recepUpdate['fecha_hora_salida'] = date('Y-m-d H:i:s', strtotime($recep['fecha_hora_salida']));
                    }

                    if (! empty($recepUpdate)) {
                        ValidacionDistribucionData::update_recepcion_fields((int) $particion->id_recepcion_unidad, $recepUpdate);
                    }
                }

                $idPuntoUpd = ! empty($data['id_punto_origen']) ? (int) $data['id_punto_origen'] : null;
                $numContactoUpd = array_key_exists('numero_contacto', $data) && trim((string) $data['numero_contacto']) !== ''
                    ? trim((string) $data['numero_contacto'])
                    : null;
                $guiaRemitenteUpd = array_key_exists('guia_remitente', $data) && trim((string) $data['guia_remitente']) !== ''
                    ? trim((string) $data['guia_remitente'])
                    : null;
                $guiaTransportistaUpd = array_key_exists('guia_transportista', $data) && trim((string) $data['guia_transportista']) !== ''
                    ? trim((string) $data['guia_transportista'])
                    : null;

                if (
                    $particion->id_recepcion_unidad !== null
                    && ($idPuntoUpd !== null || $numContactoUpd !== null || $guiaRemitenteUpd !== null || $guiaTransportistaUpd !== null)
                ) {
                    $recepPart = ValidacionDistribucionData::get_recepcion_raw((int) $particion->id_recepcion_unidad);
                    $tipoIngresoPart = $recepPart->tipo_ingreso ?? null;
                    if ($tipoIngresoPart === null && $lotePadre->id_recepcion_unidad !== null) {
                        $recepPadre = ValidacionDistribucionData::get_recepcion_raw((int) $lotePadre->id_recepcion_unidad);
                        $tipoIngresoPart = $recepPadre->tipo_ingreso ?? null;
                    }
                    $esOtrosPart = $tipoIngresoPart === 'Otros Servicios';
                    $idClientePart = Schema::hasColumn('lote_mineral', 'id_cliente') && isset($lotePadre->id_cliente) && $lotePadre->id_cliente !== null
                        ? (int) $lotePadre->id_cliente
                        : null;
                    $idProvPart = $lotePadre->id_proveedor_minero !== null
                        ? (int) $lotePadre->id_proveedor_minero
                        : null;

                    RecepcionMineralData::upsert_guia_entrada_progresiva([
                        'id_recepcion_unidad' => (int) $particion->id_recepcion_unidad,
                        'id_empleado_registro' => ! empty($data['id_empleado']) ? (int) $data['id_empleado'] : null,
                        'emisor' => $esOtrosPart ? 'Cliente' : 'Proveedor',
                        'id_proveedor_emisor' => ! $esOtrosPart ? $idProvPart : null,
                        'id_cliente_emisor' => $esOtrosPart ? $idClientePart : null,
                        'id_punto_origen' => $idPuntoUpd,
                        'numero_contacto' => $numContactoUpd,
                        'guia_remitente' => $guiaRemitenteUpd,
                        'guia_transportista' => $guiaTransportistaUpd,
                        'id_lote_mineral' => null,
                        'id_particion_lote_mineral' => $idParticion,
                    ]);
                }

                return null;
            });

            if ($error !== null) {
                return $error;
            }
        } catch (\Throwable $e) {
            return self::errorResponse('Error al actualizar la partición: '.$e->getMessage(), 500);
        }

        if ($estadoCambio || $bloqueoCambio) {
            self::recalcularPesosNoBloqueadas($idLote);
        }

        $particiones = ValidacionDistribucionData::get_particiones($idLote);

        return ApiResponse::success($particiones, 'Partición actualizada correctamente.');
    }

    /**
     * Redistribuye el peso_neto del lote entre las particiones NO bloqueadas y activas.
     */
    public static function recalcularPesosNoBloqueadas(int $idLote): void
    {
        $lote = ValidacionDistribucionData::get_lote_raw($idLote);
        if (! $lote) {
            return;
        }

        $totalLote = round((float) $lote->peso_neto, 2);
        $particiones = ValidacionDistribucionData::get_particiones_activas_para_rebalanceo($idLote);

        if (empty($particiones)) {
            return;
        }

        $hasBloqueadoCol = ValidacionDistribucionData::has_column_es_bloqueado();

        $activasLocked = [];
        $activasUnlocked = [];
        foreach ($particiones as $p) {
            $bloqueada = $hasBloqueadoCol ? (bool) $p->es_bloqueado : false;
            if ($bloqueada) {
                $activasLocked[] = $p;
            } else {
                $activasUnlocked[] = $p;
            }
        }

        if (empty($activasUnlocked)) {
            return;
        }

        $sumLocked = 0.0;
        foreach ($activasLocked as $p) {
            $sumLocked += (float) $p->peso_neto;
        }
        $sumLocked = round($sumLocked, 2);

        $targetUnlocked = round(max(0, $totalLote - $sumLocked), 2);
        $count = count($activasUnlocked);
        $baseShare = $count > 0 ? round($targetUnlocked / $count, 2) : 0.0;

        $asignados = [];
        $acumulado = 0.0;
        foreach ($activasUnlocked as $idx => $p) {
            if ($idx === $count - 1) {
                $share = round($targetUnlocked - $acumulado, 2);
            } else {
                $share = $baseShare;
                $acumulado = round($acumulado + $share, 2);
            }
            $asignados[$p->id] = $share;
        }

        foreach ($activasUnlocked as $p) {
            if (! isset($asignados[$p->id])) {
                continue;
            }
            $newNeto = round((float) $asignados[$p->id], 2);
            $pesoFinal = (float) $p->peso_final;
            $newInicial = round($pesoFinal + $newNeto, 2);

            ValidacionDistribucionData::update_particion_fields((int) $p->id, [
                'peso_neto' => $newNeto,
                'peso_inicial' => $newInicial,
            ]);
        }
    }

    /**
     * DEPRECATED: el backend ya no hace auto-balance.
     */
    public static function auto_balance_particiones(int $idLote, int $idPartExcluir = 0): void
    {
        // No-op.
    }

    /**
     * Obtener metadatos completos para el Ticket de Balanza de una partición.
     */
    public static function get_ticket_balanza(int $idParticion): array
    {
        $data = ValidacionDistribucionData::get_ticket_balanza_particion($idParticion);
        if (! $data) {
            return self::errorResponse('No se encontró la información del ticket para la partición especificada.', 404);
        }

        return ApiResponse::success($data, 'Ticket de balanza obtenido correctamente.');
    }

    /**
     * Obtener metadatos completos para el Ticket de Balanza del lote padre.
     */
    public static function get_ticket_balanza_lote(int $idLote): array
    {
        $data = ValidacionDistribucionData::get_ticket_balanza_lote($idLote);
        if (! $data) {
            return self::errorResponse('No se encontró la información del ticket para el lote especificado.', 404);
        }

        return ApiResponse::success($data, 'Ticket de balanza del lote obtenido correctamente.');
    }

    /**
     * Evalua la factibilidad de validacion de un lote sin persistir.
     */
    public static function get_evaluacion_validacion_lote(int $idLote): array
    {
        $eval = ValidacionDistribucionData::get_evaluacion_validacion([$idLote]);
        if (! isset($eval[$idLote])) {
            return self::errorResponse('No se encontró el lote o no tiene particiones activas.', 404);
        }

        return ApiResponse::success($eval[$idLote], 'Evaluación de validación obtenida correctamente.');
    }

    /**
     * Valida una partición individual.
     *
     * @param  array{id_empleado: int}  $params
     */
    public static function validar_particion(int $idParticion, array $params): array
    {
        $idEmpleado = (int) ($params['id_empleado'] ?? 0);

        $particion = ParticionLoteMineral::find($idParticion);
        if (! $particion) {
            return self::errorResponse('No se encontró la partición.', 404);
        }
        $idLote = (int) $particion->id_lote_mineral;

        $evaluaciones = ValidacionDistribucionData::get_evaluacion_validacion([$idLote]);
        $eval = $evaluaciones[$idLote] ?? null;
        if (! $eval || empty($eval['particiones'][$idParticion])) {
            return self::errorResponse('La partición no está activa o no pertenece a un lote evaluable.', 422);
        }

        $partEval = $eval['particiones'][$idParticion];
        if (! $partEval['cumple']) {
            return self::errorResponse('La partición no cumple los requisitos de validación.', 422, [
                'particion' => $partEval,
                'lote_cumple_suma' => $eval['cumple_suma'],
            ]);
        }

        if (! $eval['cumple_suma']) {
            return self::errorResponse('La suma de pesos netos de las particiones no cuadra con el peso del lote padre.', 422, [
                'diferencia_suma' => $eval['diferencia_suma'],
                'suma_pesos_netos' => $eval['suma_pesos_netos'],
                'peso_neto_lote' => $eval['peso_neto_lote'],
            ]);
        }

        $now = now()->toDateTimeString();

        try {
            DB::transaction(function () use ($idParticion, $particion, $idEmpleado, $now): void {
                $updateFields = [
                    'esta_validado' => 1,
                    'id_empleado_valida' => $idEmpleado,
                    'fecha_hora_validacion' => $now,
                ];

                if (! TicketBalanzaData::exists_activo_particion($idParticion)) {
                    self::crearTicketBalanza(idParticionLoteMineral: $idParticion);
                }

                $hasBloqueadoCol = ValidacionDistribucionData::has_column_es_bloqueado();
                $estabaBloqueada = $hasBloqueadoCol ? (bool) $particion->es_bloqueado : true;
                if ($hasBloqueadoCol && ! $estabaBloqueada) {
                    $updateFields['es_bloqueado'] = 1;
                }

                ValidacionDistribucionData::update_particion_fields($idParticion, $updateFields);
            });
        } catch (\Throwable $e) {
            return self::errorResponse('Error al validar la partición: '.$e->getMessage(), 500);
        }

        $actualizada = ValidacionDistribucionData::get_particion_hydrated($idParticion);

        return ApiResponse::success($actualizada, 'Partición validada correctamente.');
    }

    /**
     * Valida un lote completo.
     *
     * @param  array{id_empleado: int}  $params
     */
    public static function validar_lote(int $idLote, array $params): array
    {
        $idEmpleado = (int) ($params['id_empleado'] ?? 0);

        $lote = ValidacionDistribucionData::get_lote_raw($idLote);
        if (! $lote) {
            return self::errorResponse('No se encontró el lote.', 404);
        }

        $evaluaciones = ValidacionDistribucionData::get_evaluacion_validacion([$idLote]);
        $eval = $evaluaciones[$idLote] ?? null;
        if (! $eval) {
            return self::errorResponse('No se pudo evaluar el lote.', 422);
        }

        if (! $eval['lote_cumple']) {
            return self::errorResponse('El lote no cumple los requisitos de validación.', 422, [
                'evaluacion' => $eval,
            ]);
        }

        $now = now()->toDateTimeString();
        $idParticiones = array_map('intval', array_keys($eval['particiones']));

        try {
            DB::transaction(function () use ($idLote, $idParticiones, $idEmpleado, $now): void {
                if (! empty($idParticiones)) {
                    $partSinTicket = ValidacionDistribucionData::get_ids_particiones_sin_ticket($idParticiones);
                    foreach ($partSinTicket as $idPart) {
                        self::crearTicketBalanza(idParticionLoteMineral: (int) $idPart);
                    }

                    ValidacionDistribucionData::marcar_particiones_validadas($idParticiones, $idEmpleado, $now);
                }

                ValidacionDistribucionData::update_lote_fields($idLote, [
                    'esta_validado' => 1,
                    'id_empleado_valida' => $idEmpleado,
                    'fecha_hora_validacion' => $now,
                ]);
            });
        } catch (\Throwable $e) {
            return self::errorResponse('Error al validar el lote: '.$e->getMessage(), 500);
        }

        $evaluacionesPost = ValidacionDistribucionData::get_evaluacion_validacion([$idLote]);
        $particionesHydrated = ValidacionDistribucionData::get_particiones($idLote);

        return ApiResponse::success([
            'id_lote_mineral' => $idLote,
            'evaluacion' => $evaluacionesPost[$idLote] ?? $eval,
            'particiones' => $particionesHydrated,
        ], 'Lote validado correctamente.');
    }

    /**
     * Validación múltiple de lotes.
     *
     * @param  array{id_lotes: array<int, int>, id_empleado: int}  $data
     */
    public static function validar_lotes(array $data): array
    {
        $idEmpleado = (int) ($data['id_empleado'] ?? 0);

        $idLotes = array_values(array_unique(array_filter(
            array_map('intval', $data['id_lotes'] ?? []),
            fn ($v) => $v > 0,
        )));

        if (empty($idLotes)) {
            return self::errorResponse('No se proporcionaron lotes para validar.', 422);
        }

        $evaluaciones = ValidacionDistribucionData::get_evaluacion_validacion($idLotes);

        $validados = [];
        $omitidos = [];
        $ticketsAsignados = [];

        $now = now()->toDateTimeString();

        try {
            DB::transaction(function () use ($idLotes, $evaluaciones, $idEmpleado, $now, &$validados, &$omitidos, &$ticketsAsignados): void {
                foreach ($idLotes as $idLote) {
                    $eval = $evaluaciones[$idLote] ?? null;
                    if (! $eval || ! $eval['lote_cumple']) {
                        $omitidos[] = [
                            'id_lote_mineral' => $idLote,
                            'lote_correlativo' => $eval['lote_correlativo'] ?? null,
                            'razones' => self::razonesDeEvaluacion($eval),
                        ];

                        continue;
                    }

                    $idParticiones = array_map('intval', array_keys($eval['particiones']));

                    if (! empty($idParticiones)) {
                        $partSinTicket = ValidacionDistribucionData::get_ids_particiones_sin_ticket($idParticiones);
                        foreach ($partSinTicket as $idPart) {
                            $newTicketId = self::crearTicketBalanza(idParticionLoteMineral: (int) $idPart);
                            $ticketsAsignados[$idPart] = ValidacionDistribucionData::get_ticket_correlativo($newTicketId);
                        }

                        ValidacionDistribucionData::marcar_particiones_validadas($idParticiones, $idEmpleado, $now);
                    }

                    ValidacionDistribucionData::update_lote_fields($idLote, [
                        'esta_validado' => 1,
                        'id_empleado_valida' => $idEmpleado,
                        'fecha_hora_validacion' => $now,
                    ]);

                    $validados[] = $idLote;
                }
            });
        } catch (\Throwable $e) {
            return self::errorResponse('Error al validar los lotes: '.$e->getMessage(), 500);
        }

        return ApiResponse::success([
            'validados' => $validados,
            'omitidos' => $omitidos,
            'tickets_asignados' => $ticketsAsignados,
        ], 'Proceso de validación múltiple finalizado.');
    }

    /**
     * Convierte una evaluación en una lista legible de razones.
     *
     * @param  array<string, mixed>|null  $eval
     * @return array<int, string>
     */
    private static function razonesDeEvaluacion(?array $eval): array
    {
        if (! $eval) {
            return ['Lote no encontrado o sin particiones activas.'];
        }

        $razones = [];

        if (! $eval['cumple_suma']) {
            $razones[] = sprintf(
                'La suma de pesos netos (%.2f) no cuadra con el peso del lote padre (%.2f). Diferencia: %.2f.',
                $eval['suma_pesos_netos'],
                $eval['peso_neto_lote'],
                $eval['diferencia_suma'],
            );
        }

        foreach ($eval['particiones'] as $p) {
            if ($p['cumple']) {
                continue;
            }
            $razones[] = sprintf(
                'Partición %s: faltan %s.',
                $p['particion'],
                implode(', ', $p['campos_faltantes']),
            );
        }

        if (empty($razones)) {
            $razones[] = 'Lote sin requisitos pendientes identificados.';
        }

        return $razones;
    }
}
