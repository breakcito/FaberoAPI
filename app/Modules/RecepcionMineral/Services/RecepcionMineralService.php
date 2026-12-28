<?php

namespace App\Modules\RecepcionMineral\Services;

use App\Data\TicketBalanzaData;
use App\Models\Empresa;
use App\Models\Guia;
use App\Models\LoteMineral;
use App\Models\ParticionLoteMineral;
use App\Models\RecepcionUnidad;
use App\Models\Vehiculo;
use App\Modules\InterfacesPesosBalanzas\Data\InterfacesPesosBalanzasData;
use App\Modules\RecepcionMineral\Data\RecepcionMineralData;
use App\Shared\Enums\_Generic\EstadoBase;
use App\Shared\Enums\_Generic\Periodo;
use App\Shared\Helpers\ArchivoHelper;
use App\Shared\Helpers\CorrelativoHelper;
use App\Shared\Responses\_Generic\RES_CambiosLog;
use App\Shared\Responses\ApiResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class RecepcionMineralService
{
    /**
     * Obtener listado de recepciones filtradas por sucursal
     */
    public static function get_recepciones_mineral(array $filters): array
    {
        if (empty($filters['id_sucursal'])) {
            return ApiResponse::error('Debe seleccionar una sucursal.');
        }

        $data = RecepcionMineralData::get_recepciones_mineral($filters);

        return ApiResponse::success($data, 'Recepciones obtenidas correctamente');
    }

    /**
     * Si la unidad aún no tiene `fecha_hora_inicio_pesaje`, la marca con la fecha/hora actual.
     */
    private static function asegurar_inicio_pesaje(?int $idRecepcionUnidad): void
    {
        if (! $idRecepcionUnidad) {
            return;
        }
        $recepcion = RecepcionUnidad::find($idRecepcionUnidad);
        if ($recepcion && empty($recepcion->fecha_hora_inicio_pesaje)) {
            $recepcion->fecha_hora_inicio_pesaje = now()->toDateTimeString();
            $recepcion->save();
        }
    }

    /**
     * Iniciar el proceso de pesaje
     */
    public static function iniciar_pesaje(int $id): array
    {
        $recepcion = RecepcionUnidad::find($id);
        if (! $recepcion) {
            return ApiResponse::error('No se encontró el registro de recepción.');
        }

        $recepcion->estado_pesaje = 'En Proceso';
        if (empty($recepcion->fecha_hora_inicio_pesaje)) {
            $recepcion->fecha_hora_inicio_pesaje = now()->toDateTimeString();
        }
        $recepcion->save();

        $updated = RecepcionMineralData::get_recepcion_by_id_with_lotes($id);

        return ApiResponse::success($updated, 'Proceso de pesaje iniciado correctamente.');
    }

    /**
     * Validar y actualizar un campo del registro de recepción o vehículo de forma dinámica
     */
    public static function validar_campo(int $id, string $field, $value): array
    {
        $recepcion = RecepcionUnidad::find($id);
        if (! $recepcion) {
            return ApiResponse::error('No se encontró el registro de recepción.');
        }

        // 1. Modificar la tabla correspondiente según el campo
        switch ($field) {
            case 'tipo_ingreso':
            case 'condicion_ingreso':
                $recepcion->tipo_ingreso = $value;
                break;

            case 'placa':
                $vehiculo = null;
                if ($recepcion->id_vehiculo) {
                    $vehiculo = Vehiculo::find($recepcion->id_vehiculo);
                }

                // Separar serie y número si viene en formato XXX-YYY
                $serie = null;
                $numero = $value ? strtoupper(trim($value)) : '';
                if ($value && str_contains($value, '-')) {
                    $parts = explode('-', $value, 2);
                    $serie = strtoupper(trim($parts[0]));
                    $numero = strtoupper(trim($parts[1]));
                }

                // Buscar si existe un vehículo con esa placa en la BD
                $vehiculoExistente = Vehiculo::where('placa', $value)->first();

                if ($vehiculoExistente) {
                    // Si ya existe el vehículo, asociamos su ID
                    $recepcion->id_vehiculo = $vehiculoExistente->id;
                    $recepcion->save();

                    // Si el vehículo que tenía asignado anteriormente era ficticio o temporal, lo borramos para no dejar basura
                    if ($vehiculo && $vehiculo->id !== $vehiculoExistente->id) {
                        if ($vehiculo->placa && str_contains($vehiculo->placa, 'FICT')) {
                            $vehiculo->delete();
                        }
                    }
                } else {
                    // Si no existe, creamos o modificamos el vehículo actual
                    if (! $vehiculo) {
                        $vehiculo = Vehiculo::create([
                            'estado' => 'Activo',
                        ]);
                        $recepcion->id_vehiculo = $vehiculo->id;
                    }
                    $vehiculo->placa = $value;
                    $vehiculo->save();

                    $recepcion->save();
                }
                break;

            case 'empresa_transporte':
                $recepcion->id_empresa_transporte = $value ? (int) $value : null;
                break;

            case 'tipo_vehiculo':
                $recepcion->id_tipo_vehiculo = $value ? (int) $value : null;
                if ($recepcion->id_vehiculo) {
                    $vehiculo = Vehiculo::find($recepcion->id_vehiculo);
                    if ($vehiculo) {
                        $vehiculo->id_tipo_vehiculo = $value ? (int) $value : null;
                        $vehiculo->save();
                    }
                }
                break;

            case 'id_vehiculo_carreta':
                $recepcion->id_vehiculo_carreta = $value ? (int) $value : null;
                break;

            case 'conductor':
                $recepcion->id_conductor = $value ? (int) $value : null;
                break;

            case 'fecha_hora_ingreso':
                if ($value) {
                    $parsed = date('Y-m-d H:i:s', strtotime($value));
                    if ($parsed) {
                        $recepcion->fecha_hora_ingreso = $parsed;
                    }
                }
                break;
        }

        $recepcion->save();

        $updated = RecepcionMineralData::get_recepcion_by_id_with_lotes($id);

        return ApiResponse::success($updated, 'Campo validado y actualizado correctamente.');
    }

    /**
     * Crear un lote vacío para una recepción de unidad.
     *
     * Si $particionar=true:
     *   - Crea lote SIN id_recepcion_unidad, SIN ticket, con particionado_desde_balanza=1.
     *   - Crea automáticamente la partición A con id_recepcion_unidad=$id (la unidad actual),
     *     SIN ticket (se crea al primer pesaje), correlativo = lote.correlativo.'-A', etc.
     *   - Todo en una sola transacción.
     *
     * @param  int  $id  id de la recepción de unidad
     */
    /**
     * Genera los datos de correlativo del próximo lote.
     *
     * Los lotes eliminados lógicamente liberan su número: la secuencia no deja
     * huecos y el código se puede repetir.
     */
    private static function generar_correlativo_lote(string $tipoIngreso, int $idEmpresa): array
    {
        $esOtrosServicios = $tipoIngreso === 'Otros Servicios';
        $prefijo = $esOtrosServicios ? 'LT' : 'FB';
        $filtros = $esOtrosServicios
            ? ['correlativo' => ['like', '%-LT-%']]
            : ['id_empresa' => $idEmpresa, 'correlativo' => ['like', '%-FB-%']];

        return CorrelativoHelper::generar(
            tabla: 'lote_mineral',
            prefijo: $prefijo,
            filtros: $filtros,
            longitudCeros: 3,
            reseteo: Periodo::Anual,
            estado: EstadoBase::Activo->value,
        );
    }

    /**
     * Previsualiza el correlativo que se generará para el próximo lote.
     */
    public static function preview_correlativo_lote(int $idEmpresa, string $tipoIngreso = 'Recepción de Mineral'): array
    {
        return ApiResponse::success(
            self::generar_correlativo_lote($tipoIngreso, $idEmpresa)
        );
    }

    public static function crear_lote(
        int $id,
        int $idEmpleadoRegistro,
        int $idEmpresa,
        bool $particionar = false,
        ?string $correlativoManual = null,
        ?int $numeroCorrelativoManual = null,
        array $extras = [],
    ): array {
        $recepcion = RecepcionUnidad::find($id);
        if (! $recepcion) {
            return ApiResponse::error('No se encontró el registro de recepción.');
        }

        // El tipo de lote se deriva directamente de recepcion_unidad.tipo_ingreso:
        //   - 'Recepción de Mineral' → prefijo FB
        //   - 'Otros Servicios'      → prefijo LT
        if (empty($recepcion->tipo_ingreso)) {
            return ApiResponse::error('Debe definir el tipo de ingreso del vehículo antes de agregar lotes.', 422);
        }
        if ($recepcion->tipo_ingreso === 'Despacho de Mineral') {
            return ApiResponse::error('No se pueden crear lotes de recepción en una unidad de Despacho de Mineral.', 422);
        }
        self::asegurar_inicio_pesaje($id);
        $tipoIngreso = $recepcion->tipo_ingreso;

        $empresa = Empresa::find($idEmpresa);
        if (! $empresa) {
            return ApiResponse::error('No se encontró la empresa seleccionada.');
        }

        $correlativoData = self::generar_correlativo_lote($tipoIngreso, $idEmpresa);
        $correlativoAuto = $correlativoData['correlativo'];
        $numeroAuto = $correlativoData['numero_correlativo'];

        $correlativoIngresado = $correlativoManual !== null ? trim($correlativoManual) : '';
        $esCorrelativoManual = $correlativoIngresado !== ''
            && ($correlativoIngresado !== $correlativoAuto || $numeroCorrelativoManual === null);

        $correlativo = $esCorrelativoManual ? $correlativoIngresado : $correlativoAuto;
        $numeroCorrelativo = $esCorrelativoManual
            ? $numeroCorrelativoManual
            : $numeroAuto;

        $conCodigoTemporal = true;

        $idProveedorMinero = ! empty($extras['id_proveedor_minero']) ? (int) $extras['id_proveedor_minero'] : null;
        $idCliente = ! empty($extras['id_cliente']) ? (int) $extras['id_cliente'] : null;
        $idPuntoOrigen = ! empty($extras['id_punto_origen']) ? (int) $extras['id_punto_origen'] : null;
        $observaciones = array_key_exists('observaciones', $extras) && $extras['observaciones'] !== null && trim((string) $extras['observaciones']) !== ''
            ? trim((string) $extras['observaciones'])
            : null;
        $hasIdCliente = Schema::hasColumn('lote_mineral', 'id_cliente');

        $atributosEntidad = [
            'id_proveedor_minero' => $tipoIngreso === 'Otros Servicios' ? null : $idProveedorMinero,
            'observaciones' => $observaciones,
        ];
        if ($hasIdCliente) {
            $atributosEntidad['id_cliente'] = $tipoIngreso === 'Otros Servicios' ? $idCliente : null;
        }

        // Particionar desde balanza: lote sin unidad, sin ticket; partición A con la unidad actual.
        if ($particionar) {
            $particionId = null;
            DB::beginTransaction();
            try {
                $lote = LoteMineral::create(array_merge([
                    'id_recepcion_unidad' => null,
                    'id_empleado_registro' => $idEmpleadoRegistro,
                    'id_empresa' => $idEmpresa,
                    'correlativo' => $correlativo,
                    'numero_correlativo' => $numeroCorrelativo,
                    'con_codigo_temporal' => $conCodigoTemporal,
                    'tiene_particion' => true,
                    'particionado_desde_balanza' => true,
                    'particion_finalizada' => false,
                    'estado' => EstadoBase::Activo->value,
                    'created_at' => now()->toDateTimeString(),
                ], $atributosEntidad));

                $particionId = (int) DB::table('particion_lote_mineral')->insertGetId([
                    'id_lote_mineral' => $lote->id,
                    'id_recepcion_unidad' => $id,
                    'correlativo' => $correlativo.'-A',
                    'particion' => 'A',
                    'peso_inicial' => null,
                    'fecha_hora_peso_inicial' => null,
                    'peso_final' => null,
                    'fecha_hora_peso_final' => null,
                    'peso_neto' => null,
                    'estado' => EstadoBase::Activo->value,
                    'es_bloqueado' => false,
                    'esta_validado' => false,
                    'id_empleado_valida' => null,
                    'fecha_hora_validacion' => null,
                    'evidencias' => null,
                    'con_codigo_temporal' => $conCodigoTemporal,
                    'muestreo_confirmado' => false,
                ]);

                self::sincronizar_guia_entrada_progresiva(
                    $id,
                    $idEmpleadoRegistro,
                    $extras,
                    $idProveedorMinero,
                    $idPuntoOrigen,
                    (int) $lote->id,
                    $particionId,
                    $idCliente,
                );

                DB::commit();
            } catch (\Throwable $e) {
                DB::rollBack();

                return ApiResponse::error('Error al crear el lote particionado: '.$e->getMessage(), 500);
            }

            $loteDetalle = RecepcionMineralData::get_lote_by_id($lote->id);
            if ($loteDetalle !== null && $particionId !== null) {
                $loteDetalle['primera_particion'] = RecepcionMineralData::get_particion_by_id($particionId);
            }

            return ApiResponse::success($loteDetalle, 'Lote particionado generado correctamente.');
        }

        // Flujo normal: crear lote y su ticket de balanza vinculado desde `ticket_balanza`.
        $lote = LoteMineral::create(array_merge([
            'id_recepcion_unidad' => $id,
            'id_empleado_registro' => $idEmpleadoRegistro,
            'id_empresa' => $idEmpresa,
            'correlativo' => $correlativo,
            'numero_correlativo' => $numeroCorrelativo,
            'con_codigo_temporal' => $conCodigoTemporal,
            'estado' => EstadoBase::Activo->value,
            'created_at' => now()->toDateTimeString(),
        ], $atributosEntidad));

        RecepcionMineralData::crear_ticket_balanza(
            idLoteMineral: (int) $lote->id,
        );

        self::sincronizar_guia_entrada_progresiva(
            $id,
            $idEmpleadoRegistro,
            $extras,
            $idProveedorMinero,
            $idPuntoOrigen,
            (int) $lote->id,
            null,
            $idCliente,
        );

        $loteDetalle = RecepcionMineralData::get_lote_by_id($lote->id);

        return ApiResponse::success($loteDetalle, 'Lote generado correctamente.');
    }

    /**
     * Actualizar información no-peso de un lote (proveedor/cliente, observaciones y guías)
     * desde el tab "Información" del modal unificado de Balanza.
     *
     * @param  array<string, mixed>  $data
     */
    public static function actualizar_informacion_lote(int $loteId, array $data, ?int $idEmpleado = null): array
    {
        $lote = LoteMineral::find($loteId);
        if (! $lote) {
            return ApiResponse::error('No se encontró el lote de mineral.', 404);
        }

        $bloqueo = self::get_bloqueo_valorizacion($loteId);
        if ($bloqueo !== null) {
            return ApiResponse::error($bloqueo, 422);
        }

        if (array_key_exists('id_proveedor_minero', $data)) {
            $lote->id_proveedor_minero = ! empty($data['id_proveedor_minero']) ? (int) $data['id_proveedor_minero'] : null;
        }
        if (array_key_exists('id_cliente', $data) && Schema::hasColumn('lote_mineral', 'id_cliente')) {
            $lote->id_cliente = ! empty($data['id_cliente']) ? (int) $data['id_cliente'] : null;
        }
        if (array_key_exists('observaciones', $data)) {
            $obs = $data['observaciones'];
            $lote->observaciones = ($obs !== null && trim((string) $obs) !== '') ? trim((string) $obs) : null;
        }

        if ($lote->isDirty()) {
            $lote->save();
        }

        if ($lote->id_recepcion_unidad !== null) {
            $idPuntoOrigen = ! empty($data['id_punto_origen']) ? (int) $data['id_punto_origen'] : null;
            $idCliente = array_key_exists('id_cliente', $data) && ! empty($data['id_cliente'])
                ? (int) $data['id_cliente']
                : null;
            self::sincronizar_guia_entrada_progresiva(
                (int) $lote->id_recepcion_unidad,
                $idEmpleado,
                $data,
                $lote->id_proveedor_minero !== null ? (int) $lote->id_proveedor_minero : null,
                $idPuntoOrigen,
                $loteId,
                null,
                $idCliente,
            );
        }

        return ApiResponse::success(
            RecepcionMineralData::get_lote_by_id($loteId),
            'Información del lote actualizada correctamente.',
        );
    }

    /**
     * Eliminar un lote vacío, incompleto o padre particionado (Eliminación Lógica).
     * También elimina lógicamente todas sus particiones si las tuviera.
     */
    public static function eliminar_lote(int $loteId): array
    {
        $lote = LoteMineral::find($loteId);
        if (! $lote) {
            return ApiResponse::error('No se encontró el registro de lote.');
        }

        $lote->estado = EstadoBase::Eliminado->value;
        $lote->save();

        ParticionLoteMineral::where('id_lote_mineral', $loteId)
            ->where('estado', '!=', EstadoBase::Eliminado->value)
            ->update(['estado' => EstadoBase::Eliminado->value]);

        return ApiResponse::success(null, 'Lote y particiones eliminados correctamente.');
    }

    /**
     * Registrar la información del peso inicial de un lote.
     */
    public static function registrar_peso_inicial(int $loteId, array $data, array $archivos, ?int $idEmpleado = null): array
    {
        $lote = LoteMineral::find($loteId);
        if (! $lote) {
            return ApiResponse::error('No se encontró el registro de lote.');
        }

        $pesoInicialInput = array_key_exists('peso_inicial', $data) && $data['peso_inicial'] !== null
            ? (float) $data['peso_inicial']
            : null;

        if ($pesoInicialInput === null || $pesoInicialInput <= 0) {
            return ApiResponse::error('Debe registrar un peso inicial válido y mayor a cero.', 422);
        }

        // Estructura fija de evidencias: { peso_inicial: object|null, peso_final: object|null }
        $evidenciasGuardadas = RecepcionMineralData::normalizar_evidencias_pesaje($lote->evidencias ?? null);
        if (! empty($archivos)) {
            $guardados = ArchivoHelper::guardarArchivos('lotes', [$archivos[0]]);
            if (! empty($guardados[0])) {
                $evidenciasGuardadas['peso_inicial'] = $guardados[0];
            }
        }

        $lote->id_proveedor_minero = ! empty($data['id_proveedor_minero']) ? (int) $data['id_proveedor_minero'] : null;
        if (array_key_exists('id_cliente', $data) && Schema::hasColumn('lote_mineral', 'id_cliente')) {
            $lote->id_cliente = ! empty($data['id_cliente']) ? (int) $data['id_cliente'] : null;
        }
        $idPuntoOrigen = ! empty($data['id_punto_origen']) ? (int) $data['id_punto_origen'] : null;
        // Producto y tipo de mineral ya no se capturan en el formulario: si
        // vienen, se actualizan; si no, se conservan los valores del lote.
        if (array_key_exists('tipo_producto', $data)) {
            $lote->tipo_producto = $data['tipo_producto'];
        }
        if (array_key_exists('tipo_mineral', $data)) {
            $lote->tipo_mineral = $data['tipo_mineral'];
        }
        if (array_key_exists('observaciones', $data)) {
            $lote->observaciones = $data['observaciones'];
        }
        $lote->peso_inicial = $pesoInicialInput;
        $lote->fecha_hora_peso_inicial = now()->toDateTimeString();
        $lote->evidencias = json_encode($evidenciasGuardadas);

        // Al registrar el peso inicial desde balanza, crear registro en ticket_balanza si no tiene uno activo
        if (! TicketBalanzaData::exists_activo_lote((int) $lote->id)) {
            RecepcionMineralData::crear_ticket_balanza(
                idLoteMineral: (int) $lote->id,
            );
        }

        $lote->save();

        // Actualizar progresivamente la guía de entrada si se envió info de guías o punto origen.
        if ($lote->id_recepcion_unidad !== null) {
            self::asegurar_inicio_pesaje((int) $lote->id_recepcion_unidad);
            $idCli = ! empty($data['id_cliente']) ? (int) $data['id_cliente'] : null;
            self::sincronizar_guia_entrada_progresiva(
                (int) $lote->id_recepcion_unidad,
                $idEmpleado,
                $data,
                $lote->id_proveedor_minero !== null ? (int) $lote->id_proveedor_minero : null,
                $idPuntoOrigen,
                $loteId,
                null,
                $idCli,
            );
        }

        // La balanza queda libre para publicar la siguiente lectura (peso final).
        self::liberar_balanza();

        $updatedLote = RecepcionMineralData::get_lote_by_id($loteId);

        return ApiResponse::success($updatedLote, 'Peso inicial registrado correctamente.');
    }

    /**
     * Obtener los datos completos del ticket de balanza
     */
    public static function get_ticket_balanza(int $loteId): array
    {
        $data = RecepcionMineralData::get_ticket_balanza_info($loteId);
        if (! $data) {
            return ApiResponse::error('No se encontró la información del ticket para el lote especificado.');
        }

        return ApiResponse::success($data, 'Ticket de balanza obtenido correctamente.');
    }

    /**
     * Obtener los datos completos del ticket de balanza partiendo de un id de
     * distribucion_detalle. Se usa para imprimir el ticket de las filas del Bloque B
     * (Despacho de Mineral) del Resumen de Balanza, incluyendo despachos cuyo origen
     * es un blending.
     */
    public static function get_ticket_balanza_by_distribucion_detalle(int $idDistribucionDetalle): array
    {
        $data = RecepcionMineralData::get_ticket_balanza_info_by_distribucion_detalle($idDistribucionDetalle);
        if (! $data) {
            return ApiResponse::error('No se encontró la información del ticket para el detalle de distribución especificado.');
        }

        return ApiResponse::success($data, 'Ticket de balanza obtenido correctamente.');
    }

    /**
     * Registrar la información del peso final de un lote.
     */
    public static function registrar_peso_final(int $loteId, array $data, array $archivos, ?int $idEmpleado = null): array
    {
        $lote = LoteMineral::find($loteId);
        if (! $lote) {
            return ApiResponse::error('No se encontró el registro de lote.');
        }

        $pesoFinalInput = array_key_exists('peso_final', $data) && $data['peso_final'] !== null
            ? (float) $data['peso_final']
            : null;

        if ($pesoFinalInput === null || $pesoFinalInput <= 0) {
            return ApiResponse::error('Debe registrar un peso final válido y mayor a cero.', 422);
        }

        if ($lote->peso_inicial === null && ! isset($data['peso_inicial']) && $pesoFinalInput !== null) {
            return ApiResponse::error('Debe registrar primero el peso inicial del lote.');
        }

        // Estructura fija de evidencias: { peso_inicial: object|null, peso_final: object|null }
        $evidenciasGuardadas = RecepcionMineralData::normalizar_evidencias_pesaje($lote->evidencias ?? null);
        if (! empty($archivos)) {
            $guardados = ArchivoHelper::guardarArchivos('lotes', [$archivos[0]]);
            if (! empty($guardados[0])) {
                $evidenciasGuardadas['peso_final'] = $guardados[0];
            }
        }

        // Actualizar datos del peso inicial si fueron provistos
        if (array_key_exists('id_proveedor_minero', $data)) {
            $lote->id_proveedor_minero = $data['id_proveedor_minero'] ? (int) $data['id_proveedor_minero'] : null;
        }
        if (array_key_exists('id_cliente', $data) && Schema::hasColumn('lote_mineral', 'id_cliente')) {
            $lote->id_cliente = $data['id_cliente'] ? (int) $data['id_cliente'] : null;
        }
        $idPuntoOrigen = ! empty($data['id_punto_origen']) ? (int) $data['id_punto_origen'] : null;
        if (array_key_exists('tipo_producto', $data)) {
            $lote->tipo_producto = $data['tipo_producto'];
        }
        if (array_key_exists('tipo_mineral', $data)) {
            $lote->tipo_mineral = $data['tipo_mineral'];
        }
        if (array_key_exists('observaciones', $data)) {
            $lote->observaciones = $data['observaciones'];
        }
        if (array_key_exists('peso_inicial', $data) && $data['peso_inicial'] !== null) {
            $lote->peso_inicial = (float) $data['peso_inicial'];
        }

        $pesoFinal = $pesoFinalInput;
        $pesoInicial = (float) $lote->peso_inicial;

        $lote->peso_final = $pesoFinal;
        $lote->fecha_hora_peso_final = now()->toDateTimeString();
        $lote->peso_neto = $pesoInicial - $pesoFinal; // Peso Inicial - Peso Final
        $lote->peso_actual = $lote->peso_neto; // Mantener peso_actual sincronizado con peso_neto
        $lote->evidencias = json_encode($evidenciasGuardadas);
        $lote->save();

        // Actualizar progresivamente la guía de entrada si se envió info de guías o punto origen.
        if ($lote->id_recepcion_unidad !== null) {
            self::asegurar_inicio_pesaje((int) $lote->id_recepcion_unidad);
            $idCli = ! empty($data['id_cliente']) ? (int) $data['id_cliente'] : null;
            self::sincronizar_guia_entrada_progresiva(
                (int) $lote->id_recepcion_unidad,
                $idEmpleado,
                $data,
                $lote->id_proveedor_minero !== null ? (int) $lote->id_proveedor_minero : null,
                $idPuntoOrigen,
                $loteId,
                null,
                $idCli,
            );
        }

        // La balanza queda libre para publicar la siguiente lectura.
        self::liberar_balanza();

        $updatedLote = RecepcionMineralData::get_lote_by_id($loteId);

        return ApiResponse::success($updatedLote, 'Peso final registrado correctamente.');
    }

    /**
     * Cerrar el proceso de balanza de una recepción.
     *
     * Bifurca la validación según `tipo_ingreso`:
     *   - "Recepción de Mineral" → exige `lote_mineral` con `peso_final` registrado.
     *   - "Despacho de Mineral" → exige `distribucion_detalle` con `peso_neto` registrado.
     *
     * En ambos casos sella `recepcion_unidad.estado_pesaje = 'Pesado'` y
     * `fecha_hora_final_pesaje`, lo que automáticamente saca la unidad de la
     * lista de Balanza (filtro `estado_pesaje IN ('Sin Pesar', 'En Proceso')`).
     */
    public static function cerrar_proceso(int $id, ?int $idEmpleado = null): array
    {
        $recepcion = RecepcionUnidad::find($id);
        if (! $recepcion) {
            return ApiResponse::error('No se encontró el registro de recepción.');
        }

        if (empty($recepcion->tipo_ingreso)) {
            return ApiResponse::error('Debe definir el tipo de ingreso del vehículo antes de finalizar el pesaje.', 422);
        }

        $tipoIngreso = $recepcion->tipo_ingreso;
        $proveedoresReales = [];
        $clientesReales = [];

        if ($tipoIngreso === 'Despacho de Mineral') {
            $detalles = RecepcionMineralData::get_distribucion_detalles_by_recepcion($id);

            if (empty($detalles)) {
                return ApiResponse::error('Debe registrar al menos una carga del despacho con peso.');
            }

            foreach ($detalles as $detalle) {
                if ($detalle->peso_neto === null || ! $detalle->peso_tara_confirmado || ! $detalle->peso_bruto_confirmado) {
                    return ApiResponse::error('Todas las cargas del despacho deben tener la tara y el bruto confirmados.');
                }
            }

            if ($recepcion->id_despacho !== null) {
                $despacho = RecepcionMineralData::get_despacho_by_id((int) $recepcion->id_despacho);
                if ($despacho && ! empty($despacho->id_cliente)) {
                    $clientesReales[] = (int) $despacho->id_cliente;
                }
            }
        } else {
            // Recepción de Mineral / Otros Servicios: la unidad puede tener lotes
            // regulares y/o particiones de lotes padre particionados desde Balanza.
            $hasIdCliente = Schema::hasColumn('lote_mineral', 'id_cliente');
            $lotes = LoteMineral::where('id_recepcion_unidad', $id)
                ->where(function ($q) {
                    $q->whereNull('estado')
                        ->orWhere('estado', '!=', EstadoBase::Eliminado->value);
                })
                ->where('tiene_particion', false)
                ->get();
            $selectParticiones = ['p.*', 'lm.id_proveedor_minero as lote_id_proveedor_minero'];
            if ($hasIdCliente) {
                $selectParticiones[] = 'lm.id_cliente as lote_id_cliente';
            }
            $particionesDeUnidad = DB::table('particion_lote_mineral as p')
                ->join('lote_mineral as lm', 'lm.id', '=', 'p.id_lote_mineral')
                ->where('p.id_recepcion_unidad', $id)
                ->where(function ($q) {
                    $q->whereNull('p.estado')
                        ->orWhere('p.estado', '!=', EstadoBase::Eliminado->value);
                })
                ->where(function ($q) {
                    $q->whereNull('lm.estado')
                        ->orWhere('lm.estado', '!=', EstadoBase::Eliminado->value);
                })
                ->select($selectParticiones)
                ->get();
            if ($lotes->isEmpty() && $particionesDeUnidad->isEmpty()) {
                return ApiResponse::error('Debe registrar al menos un lote o partición de mineral para esta unidad.');
            }
            foreach ($lotes as $lote) {
                if ($lote->peso_final === null) {
                    return ApiResponse::error("El lote {$lote->correlativo} no tiene registrado su peso final.");
                }
                if ($lote->id_proveedor_minero !== null && (int) $lote->id_proveedor_minero > 0) {
                    $proveedoresReales[] = (int) $lote->id_proveedor_minero;
                }
                if ($hasIdCliente && $lote->id_cliente !== null && (int) $lote->id_cliente > 0) {
                    $clientesReales[] = (int) $lote->id_cliente;
                }
            }
            foreach ($particionesDeUnidad as $particion) {
                if ($particion->peso_final === null) {
                    return ApiResponse::error("La partición {$particion->correlativo} no tiene registrado su peso final.");
                }
                if ($particion->lote_id_proveedor_minero !== null && (int) $particion->lote_id_proveedor_minero > 0) {
                    $proveedoresReales[] = (int) $particion->lote_id_proveedor_minero;
                }
                if ($hasIdCliente && ! empty($particion->lote_id_cliente) && (int) $particion->lote_id_cliente > 0) {
                    $clientesReales[] = (int) $particion->lote_id_cliente;
                }
            }
        }

        // Reconciliar proveedor_recepcion / cliente_recepcion y guías con lo
        // realmente pesado en la unidad, dentro de la misma transacción.
        DB::transaction(static function () use ($recepcion, $id, $tipoIngreso, $proveedoresReales, $clientesReales, $idEmpleado): void {
            RecepcionMineralData::reconciliar_entidades_y_guias_recepcion(
                $id,
                $tipoIngreso ?? 'Recepción de Mineral',
                $proveedoresReales,
                $clientesReales,
                $idEmpleado,
            );

            if (empty($recepcion->fecha_hora_inicio_pesaje)) {
                $recepcion->fecha_hora_inicio_pesaje = now()->toDateTimeString();
            }
            $recepcion->estado_pesaje = 'Pesado';
            $recepcion->fecha_hora_final_pesaje = now()->toDateTimeString();
            $recepcion->save();
        });

        return ApiResponse::success(null, 'Proceso de balanza cerrado correctamente.');
    }

    /**
     * Obtener el resumen de balanza filtrado
     */
    public static function get_resumen_balanza(array $filters): array
    {
        if (empty($filters['id_sucursal'])) {
            return ApiResponse::error('Debe seleccionar una sucursal.');
        }

        $data = RecepcionMineralData::get_resumen_balanza($filters);

        return ApiResponse::success($data, 'Resumen de balanza obtenido correctamente.');
    }

    /**
     * Actualizar toda la información de un lote de mineral (para Resumen de Balanza)
     */
    public static function actualizar_lote(int $loteId, array $data, array $archivos, ?int $idEmpleado = null): array
    {
        $lote = LoteMineral::find($loteId);
        if (! $lote) {
            return ApiResponse::error('No se encontró el registro de lote.');
        }

        // Un lote con valorización viva (Propuesta o Aprobado) no es editable:
        // sus datos ya sustentan el monto a pagar al proveedor.
        $bloqueo = self::get_bloqueo_valorizacion($loteId);
        if ($bloqueo !== null) {
            return ApiResponse::error($bloqueo, 422);
        }

        $cambios = [];
        $motivo = $data['motivo'] ?? null;

        // En un lote padre particionado los pesos NO son del lote: cada
        // partición tiene los suyos y el peso_neto del padre es el sumatorio
        // que fija `finalizar_particion_lote`. Tocarlos aquí destruiría el
        // agregado, por eso se ignoran en la edición del padre.
        $esPadreParticionado = (bool) $lote->particionado_desde_balanza;

        $ru = $lote->id_recepcion_unidad !== null
            ? RecepcionMineralData::get_recepcion_raw((int) $lote->id_recepcion_unidad)
            : null;

        // 2. Comparar el resto de los campos editables
        $camposAuditar = [
            'id_proveedor_minero' => [
                'nombre' => 'Proveedor minero',
                'tipo' => 'int',
                'resolver' => function ($id) {
                    if (! $id) {
                        return null;
                    }
                    $p = RecepcionMineralData::get_proveedor_by_id((int) $id);

                    return $p ? $p->razon_social : "ID #$id";
                },
            ],
            'tipo_producto' => ['nombre' => 'Tipo de producto', 'tipo' => 'string'],
            'tipo_mineral' => ['nombre' => 'Tipo de mineral', 'tipo' => 'string'],
        ];

        // Los pesos no se auditan en un padre particionado: no son datos del lote.
        if (! $esPadreParticionado) {
            $camposAuditar['peso_inicial'] = ['nombre' => 'Peso inicial', 'tipo' => 'float'];
            $camposAuditar['peso_final'] = ['nombre' => 'Peso final (tara)', 'tipo' => 'float'];
        }

        foreach ($camposAuditar as $campoBd => $meta) {
            if (! array_key_exists($campoBd, $data)) {
                continue;
            }
            $valAnt = $lote->$campoBd;
            $valNue = $data[$campoBd];

            // Normalizar tipos para la comparación
            if ($meta['tipo'] === 'int') {
                $valAnt = $valAnt !== null ? (int) $valAnt : null;
                $valNue = ($valNue !== null && $valNue !== '') ? (int) $valNue : null;
            } elseif ($meta['tipo'] === 'float') {
                $valAnt = $valAnt !== null ? (float) $valAnt : null;
                $valNue = ($valNue !== null && $valNue !== '') ? (float) $valNue : null;
            } else {
                $valAnt = $valAnt !== null ? trim((string) $valAnt) : '';
                $valNue = $valNue !== null ? trim((string) $valNue) : '';
            }

            if ($valAnt !== $valNue) {
                $valAntLabel = isset($meta['resolver']) ? $meta['resolver']($valAnt) : $valAnt;
                $valNueLabel = isset($meta['resolver']) ? $meta['resolver']($valNue) : $valNue;

                $cambios[] = [
                    'campo_bd' => $campoBd,
                    'campo' => $meta['nombre'],
                    'valor_anterior' => $valAntLabel,
                    'valor_nuevo' => $valNueLabel,
                ];
            }
        }

        // Transporte: estos datos viven en `recepcion_unidad`, no en el lote.
        $camposTransporte = [
            'id_vehiculo' => [
                'nombre' => 'Vehículo',
                'resolver' => function ($id) {
                    if (! $id) {
                        return null;
                    }
                    $v = RecepcionMineralData::get_vehiculo_by_id((int) $id);

                    return $v ? $v->placa : "ID #$id";
                },
            ],
            'id_empresa_transporte' => [
                'nombre' => 'Empresa de transporte',
                'resolver' => function ($id) {
                    if (! $id) {
                        return null;
                    }
                    $e = RecepcionMineralData::get_empresa_transporte_by_id((int) $id);

                    return $e ? $e->razon_social : "ID #$id";
                },
            ],
            'id_conductor' => [
                'nombre' => 'Conductor',
                'resolver' => function ($id) {
                    if (! $id) {
                        return null;
                    }
                    $c = RecepcionMineralData::get_conductor_by_id((int) $id);

                    return $c ? trim($c->nombre.' '.$c->apellido) : "ID #$id";
                },
            ],
        ];

        $actualizacionesTransporte = [];
        if ($ru) {
            foreach ($camposTransporte as $campoBd => $meta) {
                if (! array_key_exists($campoBd, $data)) {
                    continue;
                }
                $valAnt = $ru->{$campoBd} !== null ? (int) $ru->{$campoBd} : null;
                $valNue = ($data[$campoBd] !== null && $data[$campoBd] !== '')
                    ? (int) $data[$campoBd]
                    : null;

                if ($valAnt !== $valNue) {
                    $cambios[] = [
                        'campo_bd' => "recepcion_unidad.{$campoBd}",
                        'campo' => $meta['nombre'],
                        'valor_anterior' => $meta['resolver']($valAnt),
                        'valor_nuevo' => $meta['resolver']($valNue),
                    ];
                    $actualizacionesTransporte[$campoBd] = $valNue;
                }
            }
        }

        // Evidencias: solo tocar si se enviaron explícitamente para no destruir
        // la estructura `{ peso_inicial, peso_final }` gestionada por etapa.
        $tocarEvidencias = array_key_exists('evidencias_existentes', $data) || ! empty($archivos);
        $evidenciasGuardadas = null;
        if ($tocarEvidencias) {
            if (array_key_exists('evidencias_existentes', $data)) {
                $evidenciasGuardadas = is_array($data['evidencias_existentes'])
                    ? $data['evidencias_existentes']
                    : (json_decode($data['evidencias_existentes'], true) ?? []);
            } else {
                $evidenciasGuardadas = $lote->evidencias ?? [];
            }

            if (! empty($archivos)) {
                $nuevosArchivos = ArchivoHelper::guardarArchivos('lotes', $archivos);
                $evidenciasGuardadas = array_merge($evidenciasGuardadas, $nuevosArchivos);
            }

            // Comparar evidencias
            $vAntEvidencias = $lote->evidencias ?? [];
            if (! is_array($vAntEvidencias)) {
                $vAntEvidencias = json_decode($vAntEvidencias, true) ?? [];
            }
            $nombresAnt = [];
            foreach ($vAntEvidencias as $e) {
                if (isset($e['nombre_original'])) {
                    $nombresAnt[] = $e['nombre_original'];
                }
            }
            $nombresNue = [];
            foreach ($evidenciasGuardadas as $e) {
                if (isset($e['nombre_original'])) {
                    $nombresNue[] = $e['nombre_original'];
                }
            }

            sort($nombresAnt);
            sort($nombresNue);

            if ($nombresAnt !== $nombresNue) {
                $cambios[] = [
                    'campo_bd' => 'evidencias',
                    'campo' => 'Evidencias',
                    'valor_anterior' => ! empty($nombresAnt) ? implode(', ', $nombresAnt) : '— (sin evidencias)',
                    'valor_nuevo' => ! empty($nombresNue) ? implode(', ', $nombresNue) : '— (sin evidencias)',
                ];
            }
        }

        // 3. Registrar auditoría si hubo algún cambio
        if (! empty($cambios)) {
            $logActual = $lote->log_cambios ?? [];
            if (! is_array($logActual)) {
                $logActual = json_decode($logActual, true) ?? [];
            }
            $nuevoLog = [
                'id_empleado' => $idEmpleado,
                'motivo' => $motivo,
                'update_at' => now()->toDateTimeString(),
                'cambios' => $cambios,
            ];
            array_unshift($logActual, $nuevoLog);
            $lote->log_cambios = $logActual;
        }

        // Actualizar datos del lote
        $lote->id_proveedor_minero = ! empty($data['id_proveedor_minero']) ? (int) $data['id_proveedor_minero'] : null;
        $idPuntoOrigenEdit = ! empty($data['id_punto_origen']) ? (int) $data['id_punto_origen'] : null;
        $lote->tipo_producto = $data['tipo_producto'];
        $lote->tipo_mineral = $data['tipo_mineral'];

        // Los pesos del padre particionado son el agregado de sus particiones:
        // no se tocan desde la edición del lote.
        if (! $esPadreParticionado) {
            $lote->peso_inicial = $data['peso_inicial'] !== null ? (float) $data['peso_inicial'] : null;
            $lote->peso_final = $data['peso_final'] !== null ? (float) $data['peso_final'] : null;

            // Calcular peso neto si ambos pesos existen
            if ($lote->peso_inicial !== null && $lote->peso_final !== null) {
                $lote->peso_neto = $lote->peso_inicial - $lote->peso_final;
                $lote->peso_actual = $lote->peso_neto; // Mantener peso_actual sincronizado con peso_neto
            } else {
                $lote->peso_neto = null;
                $lote->peso_actual = null;
            }
        }

        if ($tocarEvidencias) {
            $lote->evidencias = $evidenciasGuardadas;
        }
        $lote->save();

        // Transporte: se persiste en la unidad que pesó el lote.
        if (! empty($actualizacionesTransporte) && $lote->id_recepcion_unidad !== null) {
            RecepcionMineralData::actualizar_recepcion_raw(
                (int) $lote->id_recepcion_unidad,
                $actualizacionesTransporte,
            );
        }

        // Punto de origen / contacto: se persisten en la guía de entrada del proveedor/cliente.
        $hayContactoEdit = isset($data['numero_contacto']) && trim((string) $data['numero_contacto']) !== '';
        if (($idPuntoOrigenEdit !== null || $hayContactoEdit) && $lote->id_recepcion_unidad !== null) {
            self::sincronizar_guia_entrada_progresiva(
                (int) $lote->id_recepcion_unidad,
                $idEmpleado,
                $data,
                $lote->id_proveedor_minero !== null ? (int) $lote->id_proveedor_minero : null,
                $idPuntoOrigenEdit,
                $loteId,
                null,
            );
        }

        $updatedLote = RecepcionMineralData::get_lote_by_id($loteId);

        return ApiResponse::success($updatedLote, 'Lote actualizado correctamente.');
    }

    /**
     * Obtener los metadatos para los filtros de resumen de balanza
     */
    public static function get_resumen_filtros(int $idSucursal): array
    {
        $data = RecepcionMineralData::get_resumen_filtros($idSucursal);

        return ApiResponse::success($data, 'Metadatos de filtros obtenidos correctamente.');
    }

    /**
     * Listar las particiones activas de un lote padre particionado desde Balanza.
     */
    public static function listar_particiones(int $idLote): array
    {
        $lote = LoteMineral::find($idLote);
        if (! $lote) {
            return ApiResponse::error('No se encontró el lote padre.', 404);
        }

        $particiones = RecepcionMineralData::get_particiones_by_lote($idLote);

        return ApiResponse::success($particiones, 'Particiones obtenidas correctamente.');
    }

    /**
     * Detalle de una partición.
     */
    public static function get_particion(int $idParticion): array
    {
        $particion = RecepcionMineralData::get_particion_by_id($idParticion);
        if (! $particion) {
            return ApiResponse::error('No se encontró la partición.', 404);
        }

        return ApiResponse::success($particion, 'Partición obtenida correctamente.');
    }

    /**
     * Crear una partición adicional para un lote padre particionado desde Balanza.
     * Se usa cuando el usuario arrastra el card del lote padre a otra unidad.
     *
     * Reglas:
     *  - El lote padre debe tener particionado_desde_balanza=true y particion_finalizada=false.
     *  - No puede existir ya una partición activa del mismo lote en la misma unidad destino.
     *  - La letra se asigna secuencialmente: A, B, C, ..., Z, AA, AB, ... según las existentes.
     */
    public static function crear_particion(int $idLote, int $idRecepcionUnidad, int $idEmpleadoRegistro): array
    {
        DB::beginTransaction();
        try {
            // Lock pesimista para evitar duplicados por concurrencia.
            $lote = DB::table('lote_mineral')->where('id', $idLote)->lockForUpdate()->first();
            if (! $lote) {
                DB::rollBack();

                return ApiResponse::error('No se encontró el lote padre.', 404);
            }

            if (! $lote->particionado_desde_balanza) {
                DB::rollBack();

                return ApiResponse::error('El lote no está particionado desde Balanza.', 422);
            }

            if ($lote->particion_finalizada) {
                DB::rollBack();

                return ApiResponse::error('El lote padre ya está finalizado. No se pueden crear más particiones.', 422);
            }

            $recepcionDestino = DB::table('recepcion_unidad')->where('id', $idRecepcionUnidad)->first();
            if (! $recepcionDestino) {
                DB::rollBack();

                return ApiResponse::error('No se encontró la unidad de recepción destino.', 404);
            }

            if (empty($recepcionDestino->tipo_ingreso)) {
                DB::rollBack();

                return ApiResponse::error('Debe definir el tipo de ingreso del vehículo antes de agregar particiones.', 422);
            }

            if ($recepcionDestino->tipo_ingreso === 'Despacho de Mineral') {
                DB::rollBack();

                return ApiResponse::error('No se pueden agregar particiones en una unidad de Despacho de Mineral.', 422);
            }

            $tipoIngresoPadre = DB::table('particion_lote_mineral as p_ori')
                ->join('recepcion_unidad as ru_ori', 'ru_ori.id', '=', 'p_ori.id_recepcion_unidad')
                ->where('p_ori.id_lote_mineral', $idLote)
                ->where('p_ori.estado', EstadoBase::Activo->value)
                ->whereNotNull('ru_ori.tipo_ingreso')
                ->orderBy('p_ori.id')
                ->value('ru_ori.tipo_ingreso');

            if ($tipoIngresoPadre !== null && $tipoIngresoPadre !== $recepcionDestino->tipo_ingreso) {
                DB::rollBack();

                return ApiResponse::error(
                    "No se puede agregar esta partición en una unidad de \"{$recepcionDestino->tipo_ingreso}\": el lote padre pertenece a \"{$tipoIngresoPadre}\".",
                    422
                );
            }

            if (RecepcionMineralData::existe_particion_en_unidad($idLote, $idRecepcionUnidad)) {
                DB::rollBack();

                return ApiResponse::error('Ya existe una partición activa de este lote en esa unidad.', 422);
            }

            // Calcular la siguiente letra.
            $letra = self::siguienteLetraParticion($idLote);

            DB::table('particion_lote_mineral')->insert([
                'id_lote_mineral' => $idLote,
                'id_recepcion_unidad' => $idRecepcionUnidad,
                'correlativo' => $lote->correlativo.'-'.$letra,
                'particion' => $letra,
                'peso_inicial' => null,
                'fecha_hora_peso_inicial' => null,
                'peso_final' => null,
                'fecha_hora_peso_final' => null,
                'peso_neto' => null,
                'estado' => EstadoBase::Activo->value,
                'es_bloqueado' => false,
                'esta_validado' => false,
                'id_empleado_valida' => null,
                'fecha_hora_validacion' => null,
                'evidencias' => null,
                // La partición hereda el carácter temporal y la confirmación de
                // muestreo del lote padre.
                'con_codigo_temporal' => (bool) $lote->con_codigo_temporal,
                'muestreo_confirmado' => (bool) ($lote->muestreo_confirmado ?? false),
            ]);

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();

            return ApiResponse::error('Error al crear la partición: '.$e->getMessage(), 500);
        }

        $particiones = RecepcionMineralData::get_particiones_by_lote($idLote);

        return ApiResponse::success($particiones, 'Partición creada correctamente.');
    }

    /**
     * Devuelve la siguiente letra disponible (A, B, ..., Z, AA, AB, ...) según las
     * particiones activas del lote. La primera partición se crea como "A" al generar
     * el lote, así que esta función devuelve "B" la primera vez.
     */
    private static function siguienteLetraParticion(int $idLote): string
    {
        $existentes = DB::table('particion_lote_mineral')
            ->where('id_lote_mineral', $idLote)
            ->where('estado', EstadoBase::Activo->value)
            ->pluck('particion')
            ->all();

        if (empty($existentes)) {
            return 'A';
        }

        $maxIndex = -1;
        foreach ($existentes as $letra) {
            $idx = self::letraAIndice($letra);
            if ($idx !== null && $idx > $maxIndex) {
                $maxIndex = $idx;
            }
        }

        return self::indiceALetra($maxIndex + 1);
    }

    /**
     * Convierte "A" → 0, "B" → 1, ..., "Z" → 25, "AA" → 26, "AB" → 27, ...
     */
    private static function letraAIndice(string $letra): ?int
    {
        if ($letra === '' || ! ctype_upper($letra)) {
            return null;
        }
        $n = 0;
        $len = strlen($letra);
        for ($i = 0; $i < $len; $i++) {
            $v = ord($letra[$i]) - 65;
            if ($v < 0 || $v > 25) {
                return null;
            }
            $n = $n * 26 + ($v + 1);
        }

        return $n - 1;
    }

    private static function indiceALetra(int $n): string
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
     * Eliminar (lógicamente) una partición. La fila se conserva en la tabla
     * `particion_lote_mineral` con `estado = 'Eliminado'`; los archivos físicos
     * de `evidencias` y el `ticket_balanza` asociado NO se borran del storage
     * (preservan la trazabilidad del pesaje y pueden consultarse por el log de
     * cambios del lote padre). Antes de la baja se registra un snapshot completo
     * en `lote_mineral.log_cambios`.
     *
     * Si tras la baja lógica no quedan particiones activas, se resetea
     * `tiene_particion=false` en el lote padre y se lo marca como `Eliminado`.
     */
    public static function eliminar_particion(int $idParticion, ?int $idEmpleado = null): array
    {
        DB::beginTransaction();
        try {
            $particion = ParticionLoteMineral::find($idParticion);
            if (! $particion) {
                DB::rollBack();

                return ApiResponse::error('No se encontró la partición.', 404);
            }

            if ((string) $particion->estado === EstadoBase::Eliminado->value) {
                DB::rollBack();

                return ApiResponse::error('La partición ya está eliminada.', 422);
            }

            $idLote = (int) $particion->id_lote_mineral;
            $lote = LoteMineral::find($idLote);
            if (! $lote) {
                DB::rollBack();

                return ApiResponse::error('No se encontró el lote padre de la partición.', 404);
            }

            // Snapshot completo para el log de auditoría (se conserva antes
            // de cualquier cambio de estado para que el log refleje los valores
            // reales que tenía la partición al momento de la eliminación).
            $evidencias = is_array($particion->evidencias) ? $particion->evidencias : [];
            $ticketActivoParticion = TicketBalanzaData::get_activo_particion((int) $particion->id);
            $snapshot = [
                'id_particion' => (int) $particion->id,
                'id_lote_mineral' => $idLote,
                'id_ticket_balanza' => $ticketActivoParticion ? (int) $ticketActivoParticion->id : null,
                'id_recepcion_unidad' => $particion->id_recepcion_unidad !== null ? (int) $particion->id_recepcion_unidad : null,
                'correlativo' => (string) $particion->correlativo,
                'particion' => (string) $particion->particion,
                'peso_inicial' => $particion->peso_inicial !== null ? (float) $particion->peso_inicial : null,
                'peso_final' => $particion->peso_final !== null ? (float) $particion->peso_final : null,
                'estado' => $particion->estado instanceof EstadoBase ? $particion->estado->value : (string) $particion->estado,
                'es_bloqueado' => (bool) $particion->es_bloqueado,
                'esta_validado' => (bool) $particion->esta_validado,
                'evidencias_count' => count($evidencias),
            ];

            $cambios = [];
            foreach ($snapshot as $campoBd => $valor) {
                $cambios[] = [
                    'campo_bd' => "particion_lote_mineral.{$campoBd}",
                    'campo' => "Partición {$snapshot['particion']} ({$snapshot['correlativo']}) — {$campoBd}",
                    'valor_anterior' => $valor,
                    'valor_nuevo' => null,
                ];
            }

            // Baja lógica: cambiar estado. NO se borran archivos físicos ni
            // ticket_balanza (decisión del proyecto: conservar para auditoría).
            $particion->estado = EstadoBase::Eliminado->value;
            $particion->save();

            // Mantener sincronizado el peso neto acumulado del lote padre.
            RecepcionMineralData::recalcular_peso_neto_lote_padre($idLote);

            // Log de cambios en el lote padre (trazabilidad obligatoria).
            if ($idEmpleado !== null) {
                $logActual = $lote->log_cambios ?? [];
                if (! is_array($logActual)) {
                    $logActual = json_decode((string) $logActual, true) ?? [];
                }
                $nuevoLog = RES_CambiosLog::crear(
                    $idEmpleado,
                    'Eliminación lógica de partición',
                    $cambios,
                );
                array_unshift($logActual, $nuevoLog);
                $lote->log_cambios = $logActual;
                if ($lote->isDirty()) {
                    $lote->save();
                }
            }

            // Si no quedan particiones ACTIVAS, revertir flags del lote y
            // marcarlo como Eliminado para que desaparezca del grid y del
            // header global (las queries ya filtran por estado != "Eliminado").
            $quedanActivas = DB::table('particion_lote_mineral')
                ->where('id_lote_mineral', $idLote)
                ->where('estado', EstadoBase::Activo->value)
                ->count();
            if ($quedanActivas === 0) {
                DB::table('lote_mineral')->where('id', $idLote)->update([
                    'tiene_particion' => false,
                    'estado' => EstadoBase::Eliminado->value,
                ]);
            }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();

            return ApiResponse::error('Error al eliminar la partición: '.$e->getMessage(), 500);
        }

        $particiones = RecepcionMineralData::get_particiones_by_lote($idLote);

        return ApiResponse::success($particiones, 'Partición eliminada correctamente.');
    }

    /**
     * Actualizar los campos no-peso del lote padre (cascada a todas las particiones).
     * Los campos editables: id_proveedor_minero, id_punto_origen, numero_contacto,
     * tipo_producto, tipo_mineral. Se persisten en lote_mineral y se devuelven
     * las particiones actualizadas (con campos del padre hidratados).
     *
     * @param  array{id_proveedor_minero?: int|null, id_punto_origen?: int|null, numero_contacto?: string|null, tipo_producto?: string|null, tipo_mineral?: string|null}  $data
     */
    public static function actualizar_campos_no_peso(int $idParticion, array $data, ?int $idEmpleado = null): array
    {
        $particion = ParticionLoteMineral::find($idParticion);
        if (! $particion) {
            return ApiResponse::error('No se encontró la partición.', 404);
        }

        $idLote = (int) $particion->id_lote_mineral;
        $lote = LoteMineral::find($idLote);
        if (! $lote) {
            return ApiResponse::error('No se encontró el lote padre.', 404);
        }

        // La cascada escribe sobre el LOTE PADRE: si el lote tiene valorización
        // viva, ningún campo (de la partición ni del padre) puede editarse.
        $bloqueo = self::get_bloqueo_valorizacion($idLote);
        if ($bloqueo !== null) {
            return ApiResponse::error($bloqueo, 422);
        }

        $cambios = [];
        $campos = [
            'id_proveedor_minero' => ['tipo' => 'int', 'etiqueta' => 'Proveedor minero'],
            'tipo_producto' => ['tipo' => 'string', 'etiqueta' => 'Tipo de producto'],
            'tipo_mineral' => ['tipo' => 'string', 'etiqueta' => 'Tipo de mineral'],
            'observaciones' => ['tipo' => 'string', 'etiqueta' => 'Observaciones'],
        ];
        if (Schema::hasColumn('lote_mineral', 'id_cliente')) {
            $campos['id_cliente'] = ['tipo' => 'int', 'etiqueta' => 'Cliente'];
        }

        foreach ($campos as $campo => $meta) {
            if (! array_key_exists($campo, $data)) {
                continue;
            }
            $ant = $lote->{$campo};
            $nue = $data[$campo];
            if ($meta['tipo'] === 'int') {
                $ant = $ant !== null ? (int) $ant : null;
                $nue = $nue !== null && $nue !== '' ? (int) $nue : null;
            } else {
                $ant = $ant !== null ? (string) $ant : null;
                $nue = $nue !== null ? (string) $nue : null;
            }
            if ($ant !== $nue) {
                $cambios[] = [
                    'campo_bd' => $campo,
                    'campo' => $meta['etiqueta'],
                    'valor_anterior' => $ant,
                    'valor_nuevo' => $nue,
                ];
                $lote->{$campo} = $data[$campo];
            }
        }

        if (! empty($cambios) && $idEmpleado !== null) {
            $logActual = $lote->log_cambios ?? [];
            if (! is_array($logActual)) {
                $logActual = json_decode($logActual, true) ?? [];
            }
            array_unshift($logActual, [
                'id_empleado' => $idEmpleado,
                'motivo' => 'Actualización desde partición',
                'update_at' => now()->toDateTimeString(),
                'cambios' => $cambios,
            ]);
            $lote->log_cambios = $logActual;
        }

        if ($lote->isDirty()) {
            $lote->save();
        }

        $hayGuiaPart = (isset($data['guia_remitente']) && trim((string) $data['guia_remitente']) !== '')
            || (isset($data['guia_transportista']) && trim((string) $data['guia_transportista']) !== '');
        $hayContactoPart = isset($data['numero_contacto']) && trim((string) $data['numero_contacto']) !== '';
        if ((! empty($data['id_punto_origen']) || $hayContactoPart || $hayGuiaPart) && $particion->id_recepcion_unidad !== null) {
            $idCli = ! empty($data['id_cliente']) ? (int) $data['id_cliente'] : null;
            self::sincronizar_guia_entrada_progresiva(
                (int) $particion->id_recepcion_unidad,
                $idEmpleado,
                $data,
                $lote->id_proveedor_minero !== null ? (int) $lote->id_proveedor_minero : null,
                ! empty($data['id_punto_origen']) ? (int) $data['id_punto_origen'] : null,
                $idLote,
                $idParticion,
                $idCli,
            );
        }

        $particiones = RecepcionMineralData::get_particiones_by_lote($idLote);

        return ApiResponse::success([
            'particiones' => $particiones,
            'lote' => RecepcionMineralData::get_lote_by_id($idLote),
        ], 'Campos no-peso actualizados correctamente.');
    }

    /**
     * Editar una partición: sus pesos y evidencias, más los campos no-peso del
     * lote padre (que el resto de particiones heredan en cascada).
     *
     * NO modifica las fechas de pesaje: son el registro histórico del pesaje.
     * Tras el cambio recalcula el peso neto agregado del lote padre.
     */
    public static function actualizar_particion(int $idParticion, array $data, array $archivos, ?int $idEmpleado = null): array
    {
        DB::beginTransaction();
        try {
            $particion = ParticionLoteMineral::find($idParticion);
            if (! $particion) {
                DB::rollBack();

                return ApiResponse::error('No se encontró la partición.', 404);
            }

            if ((string) $particion->estado !== EstadoBase::Activo->value) {
                DB::rollBack();

                return ApiResponse::error('La partición no está activa.', 422);
            }

            $idLote = (int) $particion->id_lote_mineral;
            $lote = LoteMineral::find($idLote);
            if (! $lote) {
                DB::rollBack();

                return ApiResponse::error('No se encontró el lote padre de la partición.', 404);
            }

            $bloqueo = self::get_bloqueo_valorizacion($idLote);
            if ($bloqueo !== null) {
                DB::rollBack();

                return ApiResponse::error($bloqueo, 422);
            }

            $letra = (string) $particion->particion;
            $correlativo = (string) $particion->correlativo;
            $pesoNetoAnterior = $lote->peso_neto !== null ? round((float) $lote->peso_neto, 2) : null;

            // ── 1. Pesos de la partición ────────────────────────────────────
            $pesoInicial = array_key_exists('peso_inicial', $data)
                ? ($data['peso_inicial'] !== null ? (float) $data['peso_inicial'] : null)
                : $particion->peso_inicial;
            $pesoFinal = array_key_exists('peso_final', $data)
                ? ($data['peso_final'] !== null ? (float) $data['peso_final'] : null)
                : $particion->peso_final;

            if ($pesoInicial !== null && $pesoInicial <= 0) {
                DB::rollBack();

                return ApiResponse::error('El peso inicial debe ser mayor a cero.', 422);
            }
            if ($pesoFinal !== null && $pesoFinal <= 0) {
                DB::rollBack();

                return ApiResponse::error('El peso final (tara) debe ser mayor a cero.', 422);
            }
            if ($pesoInicial !== null && $pesoFinal !== null && $pesoFinal >= $pesoInicial) {
                DB::rollBack();

                return ApiResponse::error('El peso final (tara) no puede ser mayor o igual al peso inicial (bruto).', 422);
            }

            $pesoNeto = ($pesoInicial !== null && $pesoFinal !== null)
                ? round($pesoInicial - $pesoFinal, 2)
                : null;

            $cambios = [];
            $pesos = [
                'peso_inicial' => ['Peso inicial (bruto)', $particion->peso_inicial, $pesoInicial],
                'peso_final' => ['Peso final (tara)', $particion->peso_final, $pesoFinal],
            ];
            foreach ($pesos as $campoBd => $valores) {
                [$etiqueta, $anterior, $nuevo] = $valores;
                $anterior = $anterior !== null ? (float) $anterior : null;
                $nuevo = $nuevo !== null ? (float) $nuevo : null;
                if ($anterior !== $nuevo) {
                    $cambios[] = [
                        'campo_bd' => "particion_lote_mineral.{$campoBd}",
                        'campo' => "Partición {$letra} ({$correlativo}) — {$etiqueta}",
                        'valor_anterior' => $anterior,
                        'valor_nuevo' => $nuevo,
                    ];
                }
            }

            // ── 2. Evidencias de la partición ────────────────────────────────
            $evidencias = $particion->evidencias ?? [];
            if (! is_array($evidencias)) {
                $evidencias = json_decode((string) $evidencias, true) ?? [];
            }
            if (array_key_exists('evidencias_existentes', $data)) {
                $evidencias = is_array($data['evidencias_existentes'])
                    ? $data['evidencias_existentes']
                    : (json_decode((string) $data['evidencias_existentes'], true) ?? []);
            }
            if (! empty($archivos)) {
                $evidencias = array_merge($evidencias, ArchivoHelper::guardarArchivos('particiones_lotes', $archivos));
            }

            $nombresAnteriores = [];
            foreach ($particion->evidencias ?? [] as $evidencia) {
                if (isset($evidencia['nombre_original'])) {
                    $nombresAnteriores[] = $evidencia['nombre_original'];
                }
            }
            $nombresNuevos = [];
            foreach ($evidencias as $evidencia) {
                if (isset($evidencia['nombre_original'])) {
                    $nombresNuevos[] = $evidencia['nombre_original'];
                }
            }
            sort($nombresAnteriores);
            sort($nombresNuevos);
            if ($nombresAnteriores !== $nombresNuevos) {
                $cambios[] = [
                    'campo_bd' => 'particion_lote_mineral.evidencias',
                    'campo' => "Partición {$letra} ({$correlativo}) — Evidencias",
                    'valor_anterior' => ! empty($nombresAnteriores) ? implode(', ', $nombresAnteriores) : '— (sin evidencias)',
                    'valor_nuevo' => ! empty($nombresNuevos) ? implode(', ', $nombresNuevos) : '— (sin evidencias)',
                ];
            }

            // ── 3. Campos no-peso del lote padre (cascada a las particiones) ──
            $camposNoPeso = [
                'id_proveedor_minero' => ['Proveedor minero', 'int'],
                'tipo_producto' => ['Tipo de producto', 'string'],
                'tipo_mineral' => ['Tipo de mineral', 'string'],
            ];
            $cambiosPadre = [];
            foreach ($camposNoPeso as $campoBd => $meta) {
                if (! array_key_exists($campoBd, $data)) {
                    continue;
                }
                [$etiqueta, $tipo] = $meta;
                $anterior = $lote->{$campoBd};
                $nuevo = $data[$campoBd];
                if ($tipo === 'int') {
                    $anterior = $anterior !== null ? (int) $anterior : null;
                    $nuevo = ($nuevo !== null && $nuevo !== '') ? (int) $nuevo : null;
                } else {
                    $anterior = $anterior !== null ? trim((string) $anterior) : '';
                    $nuevo = ($nuevo !== null && $nuevo !== '') ? trim((string) $nuevo) : '';
                }
                if ($anterior !== $nuevo) {
                    $cambiosPadre[] = [
                        'campo_bd' => $campoBd,
                        'campo' => $etiqueta,
                        'valor_anterior' => $anterior,
                        'valor_nuevo' => $nuevo,
                    ];
                }
            }

            // ── 4. Persistencia ─────────────────────────────────────────────
            RecepcionMineralData::actualizar_particion($idParticion, [
                'peso_inicial' => $pesoInicial,
                'peso_final' => $pesoFinal,
                'peso_neto' => $pesoNeto,
                'evidencias' => $evidencias,
            ]);

            self::persistir_campos_no_peso_en_padre($idLote, $data);

            $hayContactoUpdPart = isset($data['numero_contacto']) && trim((string) $data['numero_contacto']) !== '';
            if ((! empty($data['id_punto_origen']) || $hayContactoUpdPart) && $particion->id_recepcion_unidad !== null) {
                self::sincronizar_guia_entrada_progresiva(
                    (int) $particion->id_recepcion_unidad,
                    $idEmpleado,
                    $data,
                    ! empty($data['id_proveedor_minero']) ? (int) $data['id_proveedor_minero'] : ($lote->id_proveedor_minero !== null ? (int) $lote->id_proveedor_minero : null),
                    ! empty($data['id_punto_origen']) ? (int) $data['id_punto_origen'] : null,
                    $idLote,
                    $idParticion,
                );
            }

            $totalNeto = RecepcionMineralData::recalcular_peso_neto_lote_padre($idLote);
            if ($pesoNetoAnterior !== $totalNeto) {
                $cambiosPadre[] = [
                    'campo_bd' => 'peso_neto',
                    'campo' => 'Peso neto del lote (suma de particiones)',
                    'valor_anterior' => $pesoNetoAnterior,
                    'valor_nuevo' => $totalNeto,
                ];
            }

            // ── 5. Trazabilidad (el log vive en el lote padre) ──────────────
            $todosLosCambios = array_merge($cambios, $cambiosPadre);
            if (! empty($todosLosCambios) && $idEmpleado !== null) {
                $lote->refresh();
                $logActual = $lote->log_cambios ?? [];
                if (! is_array($logActual)) {
                    $logActual = json_decode((string) $logActual, true) ?? [];
                }
                array_unshift($logActual, RES_CambiosLog::crear(
                    $idEmpleado,
                    $data['motivo'] ?? "Edición de la partición {$letra} ({$correlativo})",
                    $todosLosCambios,
                ));
                $lote->log_cambios = $logActual;
                $lote->save();
            }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();

            return ApiResponse::error('Error al actualizar la partición: '.$e->getMessage(), 500);
        }

        return ApiResponse::success([
            'particion' => RecepcionMineralData::get_particion_by_id($idParticion),
            'lote' => RecepcionMineralData::get_lote_by_id($idLote),
        ], 'Partición actualizada correctamente.');
    }

    /**
     * Mensaje de bloqueo si el lote tiene una valorización viva (Propuesta o
     * Aprobado). Devuelve null cuando el lote es editable.
     */
    private static function get_bloqueo_valorizacion(int $idLote): ?string
    {
        $valorizacion = RecepcionMineralData::get_valorizacion_viva_por_lote($idLote);
        if ($valorizacion === null) {
            return null;
        }

        $referencia = $valorizacion['correlativo'] !== null
            ? ' ('.$valorizacion['correlativo'].')'
            : '';

        return 'El lote tiene una valorización en estado "'.$valorizacion['estado'].'"'.$referencia
            .' y no puede editarse. Anule o desestime la valorización antes de modificarlo.';
    }

    /**
     * Registrar peso inicial de una partición. Crea el ticket de balanza si no tiene uno.
     * Devuelve la partición hidratada con el correlativo del ticket.
     *
     * Si la request incluye campos no-peso (id_proveedor_minero, id_punto_origen,
     * numero_contacto, tipo_producto, tipo_mineral), se persisten en el lote
     * padre para que las demás particiones los hereden vía JOIN al listarse.
     *
     * @param  array{peso_inicial: float, fecha_hora_peso_inicial?: string|null, observacion_peso_inicial?: string|null, evidencias_existentes?: array<int, mixed>|null, id_proveedor_minero?: int|null, id_punto_origen?: int|null, numero_contacto?: string|null, tipo_producto?: string|null, tipo_mineral?: string|null, guia_remitente?: string|null, guia_transportista?: string|null}  $data
     */
    public static function registrar_peso_inicial_particion(int $idParticion, array $data, array $archivos, ?int $idEmpleado = null): array
    {
        DB::beginTransaction();
        try {
            $particion = ParticionLoteMineral::find($idParticion);
            if (! $particion) {
                DB::rollBack();

                return ApiResponse::error('No se encontró la partición.', 404);
            }

            if ((string) $particion->estado !== EstadoBase::Activo->value) {
                DB::rollBack();

                return ApiResponse::error('La partición no está activa.', 422);
            }

            $pesoInicial = (float) ($data['peso_inicial'] ?? 0);
            if ($pesoInicial <= 0) {
                DB::rollBack();

                return ApiResponse::error('El peso inicial debe ser mayor a cero.', 422);
            }

            // Crear ticket de balanza si la partición aún no tiene uno activo.
            if (! TicketBalanzaData::exists_activo_particion((int) $particion->id)) {
                RecepcionMineralData::crear_ticket_balanza(
                    idParticionLoteMineral: (int) $particion->id,
                );
            }

        // Guardar archivo individual en el slot fijo `peso_inicial`
            $evidenciasActuales = RecepcionMineralData::normalizar_evidencias_pesaje($particion->evidencias ?? null);
            if (! empty($archivos)) {
                $guardados = ArchivoHelper::guardarArchivos('particiones_lotes', [$archivos[0]]);
                if (! empty($guardados[0])) {
                    $evidenciasActuales['peso_inicial'] = $guardados[0];
                }
            }

            $particion->peso_inicial = $pesoInicial;
            $particion->fecha_hora_peso_inicial = now()->toDateTimeString();
            $particion->evidencias = json_encode($evidenciasActuales);
            $particion->save();

            // Cascada de campos no-peso al lote padre (si vienen en la request).
            self::persistir_campos_no_peso_en_padre((int) $particion->id_lote_mineral, $data);

            // Actualizar progresivamente la guía de entrada de la unidad de la partición.
            if ($particion->id_recepcion_unidad !== null) {
                self::asegurar_inicio_pesaje((int) $particion->id_recepcion_unidad);
                $idProv = ! empty($data['id_proveedor_minero']) ? (int) $data['id_proveedor_minero'] : null;
                $idCli = ! empty($data['id_cliente']) ? (int) $data['id_cliente'] : null;
                $idPunto = ! empty($data['id_punto_origen']) ? (int) $data['id_punto_origen'] : null;
                self::sincronizar_guia_entrada_progresiva(
                    (int) $particion->id_recepcion_unidad,
                    $idEmpleado,
                    $data,
                    $idProv,
                    $idPunto,
                    (int) $particion->id_lote_mineral,
                    $idParticion,
                    $idCli,
                );
            }

            // La balanza queda libre para publicar la siguiente lectura.
            self::liberar_balanza();

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();

            return ApiResponse::error('Error al registrar peso inicial de la partición: '.$e->getMessage(), 500);
        }

        $actualizada = RecepcionMineralData::get_particion_by_id($idParticion);

        return ApiResponse::success($actualizada, 'Peso inicial registrado correctamente.');
    }

    /**
     * Registrar peso final de una partición. Calcula peso_neto = peso_inicial - peso_final.
     *
     * Si la request incluye campos no-peso, también se persisten en el lote
     * padre (mismo criterio que `registrar_peso_inicial_particion`).
     *
     * @param  array{peso_final: float, fecha_hora_peso_final?: string|null, observacion_peso_final?: string|null, evidencias_existentes?: array<int, mixed>|null, id_proveedor_minero?: int|null, id_punto_origen?: int|null, numero_contacto?: string|null, tipo_producto?: string|null, tipo_mineral?: string|null, guia_remitente?: string|null, guia_transportista?: string|null}  $data
     * @param  array<\Illuminate\Http\UploadedFile>  $archivos
     */
    public static function registrar_peso_final_particion(int $idParticion, array $data, array $archivos = [], ?int $idEmpleado = null): array
    {
        $particion = ParticionLoteMineral::find($idParticion);
        if (! $particion) {
            return ApiResponse::error('No se encontró la partición.', 404);
        }

        if ($particion->peso_inicial === null || (float) $particion->peso_inicial <= 0) {
            return ApiResponse::error('Debe registrar primero el peso inicial de la partición.', 422);
        }

        $pesoFinal = (float) ($data['peso_final'] ?? 0);
        if ($pesoFinal <= 0) {
            return ApiResponse::error('El peso final debe ser mayor a cero.', 422);
        }
        if ($pesoFinal >= (float) $particion->peso_inicial) {
            return ApiResponse::error('El peso final no puede ser mayor o igual al peso inicial.', 422);
        }

        $pesoNeto = round(((float) $particion->peso_inicial) - $pesoFinal, 2);

        // Guardar archivo individual en el slot fijo `peso_final`
        $evidenciasActuales = RecepcionMineralData::normalizar_evidencias_pesaje($particion->evidencias ?? null);
        if (! empty($archivos)) {
            $guardados = ArchivoHelper::guardarArchivos('particiones_lotes', [$archivos[0]]);
            if (! empty($guardados[0])) {
                $evidenciasActuales['peso_final'] = $guardados[0];
            }
        }

        $particion->peso_final = $pesoFinal;
        $particion->fecha_hora_peso_final = now()->toDateTimeString();
        $particion->peso_neto = $pesoNeto;
        $particion->evidencias = json_encode($evidenciasActuales);
        $particion->save();

        // Sincronizar peso neto acumulado del lote padre con sus particiones activas.
        RecepcionMineralData::recalcular_peso_neto_lote_padre((int) $particion->id_lote_mineral);

        // Cascada de campos no-peso al lote padre (si vienen en la request).
        self::persistir_campos_no_peso_en_padre((int) $particion->id_lote_mineral, $data);

        // Actualizar progresivamente la guía de entrada de la unidad de la partición.
        if ($particion->id_recepcion_unidad !== null) {
            $idProv = ! empty($data['id_proveedor_minero']) ? (int) $data['id_proveedor_minero'] : null;
            $idCli = ! empty($data['id_cliente']) ? (int) $data['id_cliente'] : null;
            $idPunto = ! empty($data['id_punto_origen']) ? (int) $data['id_punto_origen'] : null;
            self::sincronizar_guia_entrada_progresiva(
                (int) $particion->id_recepcion_unidad,
                $idEmpleado,
                $data,
                $idProv,
                $idPunto,
                (int) $particion->id_lote_mineral,
                $idParticion,
                $idCli,
            );
        }

        // La balanza queda libre para publicar la siguiente lectura.
        self::liberar_balanza();

        $actualizada = RecepcionMineralData::get_particion_by_id($idParticion);

        return ApiResponse::success($actualizada, 'Peso final registrado correctamente.');
    }

    /**
     * Guarda un archivo (por ejemplo el PDF del ticket generado) en el slot
     * fijo `evidencias.peso_inicial` o `evidencias.peso_final` de un lote.
     */
    public static function guardar_evidencia_peso_lote(int $loteId, string $etapa, UploadedFile $archivo): array
    {
        if (! in_array($etapa, ['peso_inicial', 'peso_final'], true)) {
            return ApiResponse::error('Etapa de evidencia inválida.', 422);
        }

        $lote = LoteMineral::find($loteId);
        if (! $lote) {
            return ApiResponse::error('No se encontró el lote.', 404);
        }

        $evidencias = RecepcionMineralData::normalizar_evidencias_pesaje($lote->evidencias ?? null);
        $guardados = ArchivoHelper::guardarArchivos('lotes', [$archivo]);
        if (empty($guardados[0])) {
            return ApiResponse::error('No se pudo almacenar el archivo de evidencia.', 500);
        }

        $evidencias[$etapa] = $guardados[0];
        $lote->evidencias = json_encode($evidencias);
        $lote->save();

        return ApiResponse::success(
            RecepcionMineralData::get_lote_by_id($loteId),
            'Evidencia de peso guardada correctamente.',
        );
    }

    /**
     * Guarda un archivo (por ejemplo el PDF del ticket generado) en el slot
     * fijo `evidencias.peso_inicial` o `evidencias.peso_final` de una partición.
     */
    public static function guardar_evidencia_peso_particion(int $idParticion, string $etapa, UploadedFile $archivo): array
    {
        if (! in_array($etapa, ['peso_inicial', 'peso_final'], true)) {
            return ApiResponse::error('Etapa de evidencia inválida.', 422);
        }

        $particion = ParticionLoteMineral::find($idParticion);
        if (! $particion) {
            return ApiResponse::error('No se encontró la partición.', 404);
        }

        $evidencias = RecepcionMineralData::normalizar_evidencias_pesaje($particion->evidencias ?? null);
        $guardados = ArchivoHelper::guardarArchivos('particiones_lotes', [$archivo]);
        if (empty($guardados[0])) {
            return ApiResponse::error('No se pudo almacenar el archivo de evidencia.', 500);
        }

        $evidencias[$etapa] = $guardados[0];
        $particion->evidencias = json_encode($evidencias);
        $particion->save();

        return ApiResponse::success(
            RecepcionMineralData::get_particion_by_id($idParticion),
            'Evidencia de peso guardada correctamente.',
        );
    }

    /**
     * Elimina el archivo del slot `evidencias.peso_inicial` o `evidencias.peso_final` de un lote.
     */
    public static function eliminar_evidencia_peso_lote(int $loteId, string $etapa): array
    {
        if (! in_array($etapa, ['peso_inicial', 'peso_final'], true)) {
            return ApiResponse::error('Etapa de evidencia inválida.', 422);
        }

        $lote = LoteMineral::find($loteId);
        if (! $lote) {
            return ApiResponse::error('No se encontró el lote.', 404);
        }

        $evidencias = RecepcionMineralData::normalizar_evidencias_pesaje($lote->evidencias ?? null);
        $evidencias[$etapa] = null;
        $lote->evidencias = json_encode($evidencias);
        $lote->save();

        return ApiResponse::success(
            RecepcionMineralData::get_lote_by_id($loteId),
            'Evidencia de peso eliminada correctamente.',
        );
    }

    /**
     * Elimina el archivo del slot `evidencias.peso_inicial` o `evidencias.peso_final` de una partición.
     */
    public static function eliminar_evidencia_peso_particion(int $idParticion, string $etapa): array
    {
        if (! in_array($etapa, ['peso_inicial', 'peso_final'], true)) {
            return ApiResponse::error('Etapa de evidencia inválida.', 422);
        }

        $particion = ParticionLoteMineral::find($idParticion);
        if (! $particion) {
            return ApiResponse::error('No se encontró la partición.', 404);
        }

        $evidencias = RecepcionMineralData::normalizar_evidencias_pesaje($particion->evidencias ?? null);
        $evidencias[$etapa] = null;
        $particion->evidencias = json_encode($evidencias);
        $particion->save();

        return ApiResponse::success(
            RecepcionMineralData::get_particion_by_id($idParticion),
            'Evidencia de peso eliminada correctamente.',
        );
    }

    /**
     * Devuelve la balanza a su estado de espera (`peso = '-1'`).
     *
     * Se invoca después de registrar el peso de un lote o una partición: la
     * lectura publicada por la balanza ya fue consumida y la balanza puede
     * publicar la siguiente.
     */
    private static function liberar_balanza(): void
    {
        InterfacesPesosBalanzasData::liberar((int) config('balanza.cod_balanza', 1));
    }

    /**
     * Persiste los campos no-peso en el lote padre de la partición (cascada).
     * Helper compartido por `registrar_peso_inicial_particion` y
     * `registrar_peso_final_particion`. Solo actualiza los campos que vienen
     * explícitamente en $data.
     *
     * @param  array{id_proveedor_minero?: mixed, id_punto_origen?: mixed, numero_contacto?: mixed, tipo_producto?: mixed, tipo_mineral?: mixed}  $data
     */
    private static function persistir_campos_no_peso_en_padre(int $idLote, array $data): void
    {
        $campos = [
            'id_proveedor_minero',
            'tipo_producto',
            'tipo_mineral',
            'observaciones',
        ];
        if (Schema::hasColumn('lote_mineral', 'id_cliente')) {
            $campos[] = 'id_cliente';
        }

        $hayCambios = false;
        foreach ($campos as $campo) {
            if (array_key_exists($campo, $data)) {
                $hayCambios = true;
                break;
            }
        }
        if (! $hayCambios) {
            return;
        }

        $lote = LoteMineral::find($idLote);
        if (! $lote) {
            return;
        }

        foreach ($campos as $campo) {
            if (! array_key_exists($campo, $data)) {
                continue;
            }
            $valor = $data[$campo];
            // Normalizar '' → null para strings opcionales para mantener consistencia.
            if (in_array($campo, ['tipo_producto', 'tipo_mineral', 'observaciones'], true) && $valor === '') {
                $valor = null;
            }
            $lote->{$campo} = $valor;
        }

        if ($lote->isDirty()) {
            $lote->save();
        }
    }

    /**
     * Finalizar el lote padre particionado desde Balanza.
     * Suma los peso_neto de las particiones activas y los asigna como peso_neto_oficial
     * y peso_actual del lote padre. Sella particion_finalizada + fecha/empleado.
     * Valida que TODAS las particiones activas tengan peso_final.
     */
    public static function finalizar_particion_lote(int $idLote, int $idEmpleado): array
    {
        error_log("[finalizar_particion_lote] START idLote={$idLote} idEmpleado={$idEmpleado}");
        DB::beginTransaction();
        try {
            $lote = LoteMineral::find($idLote);
            if (! $lote) {
                DB::rollBack();
                error_log('[finalizar_particion_lote] 404 lote no encontrado');

                return ApiResponse::error('No se encontró el lote.', 404);
            }
            error_log('[finalizar_particion_lote] lote encontrado '.json_encode([
                'particionado_desde_balanza' => (bool) $lote->particionado_desde_balanza,
                'particion_finalizada' => (bool) $lote->particion_finalizada,
                'estado' => $lote->estado,
            ]));

            if (! $lote->particionado_desde_balanza) {
                DB::rollBack();
                error_log('[finalizar_particion_lote] 422 no particionado desde balanza');

                return ApiResponse::error('El lote no está particionado desde Balanza.', 422);
            }

            if ($lote->particion_finalizada) {
                DB::rollBack();
                error_log('[finalizar_particion_lote] 422 ya finalizado');

                return ApiResponse::error('El lote ya fue finalizado.', 422);
            }

            $sinPesoFinal = RecepcionMineralData::count_particiones_sin_peso_final($idLote);
            error_log("[finalizar_particion_lote] sinPesoFinal={$sinPesoFinal}");
            if ($sinPesoFinal > 0) {
                DB::rollBack();
                error_log("[finalizar_particion_lote] 422 hay {$sinPesoFinal} particiones sin peso final");

                return ApiResponse::error(
                    "No se puede finalizar: hay {$sinPesoFinal} partición(es) sin peso final registrado.",
                );
            }

            // Regla: el padre debe tener al menos 2 particiones activas para finalizar.
            $totalParticiones = RecepcionMineralData::count_particiones_activas($idLote);
            error_log("[finalizar_particion_lote] totalParticiones={$totalParticiones}");
            if ($totalParticiones < 2) {
                DB::rollBack();

                return ApiResponse::error(
                    "No se puede finalizar: se requieren al menos 2 particiones (hay {$totalParticiones}).",
                    422,
                );
            }

            // Regla: cada partición debe vivir en una unidad con `estado_pesaje = 'Pesado'`,
            // lo cual se logra cerrando el proceso de esa unidad anfitriona.
            $particionesUnidades = RecepcionMineralData::get_particiones_estado_pesaje_unidades($idLote);
            $sinCerrar = array_values(array_filter(
                $particionesUnidades,
                static fn ($p) => ($p['estado_pesaje'] ?? null) !== 'Pesado',
            ));
            if (! empty($sinCerrar)) {
                DB::rollBack();
                $letras = implode(', ', array_map(static fn ($p) => $p['particion'], $sinCerrar));
                $detalle = array_map(
                    static fn ($p) => sprintf(
                        '%s (unidad %s, estado "%s")',
                        $p['particion'],
                        $p['id_recepcion_unidad'] ?? '—',
                        $p['estado_pesaje'] ?? 'sin unidad',
                    ),
                    $sinCerrar,
                );
                error_log('[finalizar_particion_lote] 422 particiones en unidades no Pesado: '.implode(' | ', $detalle));

                return ApiResponse::error(
                    'No se puede finalizar: debe cerrar el proceso de las unidades anfitrionas de las particiones '.$letras.' antes de finalizar el lote padre.',
                    422,
                );
            }

            $totalNeto = RecepcionMineralData::sum_peso_neto_particiones($idLote);
            error_log("[finalizar_particion_lote] totalNeto={$totalNeto}");

            $now = now()->toDateTimeString();
            $lote->peso_neto = round($totalNeto, 2);
            $lote->peso_actual = round($totalNeto, 2);
            $lote->particion_finalizada = true;
            $lote->id_empleado_fin_particion = $idEmpleado;
            $lote->fecha_hora_fin_particion = Carbon::now();
            $lote->save();
            error_log('[finalizar_particion_lote] lote guardado OK');

            DB::commit();
            error_log('[finalizar_particion_lote] COMMIT OK');
        } catch (\Throwable $e) {
            DB::rollBack();
            error_log('[finalizar_particion_lote] THROWABLE: '.$e->getMessage().' @ '.$e->getFile().':'.$e->getLine());
            error_log('[finalizar_particion_lote] TRACE: '.$e->getTraceAsString());

            return ApiResponse::error('Error al finalizar el lote particionado: '.$e->getMessage(), 500);
        }

        $loteDetalle = RecepcionMineralData::get_lote_by_id($idLote);
        $particiones = RecepcionMineralData::get_particiones_by_lote($idLote);
        error_log('[finalizar_particion_lote] devolviendo respuesta success');

        return ApiResponse::success([
            'lote' => $loteDetalle,
            'particiones' => $particiones,
        ], 'Lote particionado finalizado correctamente.');
    }

    /**
     * Lotes padre particionados desde Balanza con particiones activas en una sucursal.
     * Sirve para alimentar el header global del frontend.
     */
    public static function get_lotes_padre_particionados(int $idSucursal): array
    {
        $rows = RecepcionMineralData::get_lotes_padre_particionados_by_sucursal($idSucursal);

        return ApiResponse::success($rows, 'Lotes padre particionados obtenidos correctamente.');
    }

    /**
     * Metadatos para imprimir el Ticket de Balanza de una PARTICIÓN de Balanza.
     *
     * Usa la query SQL dedicada `get_ticket_balanza_info_particion`, que pivota
     * desde `particion_lote_mineral` y resuelve todos los JOINs contra la UNIDAD
     * DESTINO de la partición (`plm.id_recepcion_unidad`):
     *  - ticket propio de la partición (`tb.id = plm.id_ticket_balanza`)
     *  - placa, conductor, transportista y operador desde la unidad destino
     *  - proveedor con cascada `lot.id_proveedor_minero → gui.id_proveedor → prp.id_proveedor_minero`
     *    (proveedor principal de la unidad destino, vía `proveedor_recepcion`)
     *
     * Antes esta función reusaba `get_ticket_balanza_info($particion->id_lote_mineral)`,
     * que devolvía los datos del LOTE PADRE (ticket, unidad, operador, etc.) — no
     * los de la partición. Ahora cada módulo imprime correctamente para su tipo.
     *
     * Los overrides defensivos de `peso_bruto`/`peso_tara`/`peso_neto` se mantienen
     * por si la query dedicada deja `null` (defensa en profundidad).
     */
    public static function get_ticket_balanza_particion(int $idParticion): array
    {
        $particion = RecepcionMineralData::get_particion_by_id($idParticion);
        if (! $particion) {
            return ApiResponse::error('No se encontró la partición.', 404);
        }

        if ($particion->id_ticket_balanza === null) {
            return ApiResponse::error('La partición aún no tiene ticket de balanza. Registre primero el peso inicial.', 422);
        }

        $data = RecepcionMineralData::get_ticket_balanza_info_particion($idParticion);
        if (! $data) {
            return ApiResponse::error('No se encontró la información del ticket para la partición especificada.', 404);
        }

        // Defenderse por si la query dedicada dejó los pesos en null (no debería,
        // pero preserva el comportamiento histórico por si cambia el contrato).
        if ($particion->peso_inicial !== null) {
            $data['peso_bruto'] = (float) $particion->peso_inicial;
            $data['fecha_hora_peso_bruto'] = $particion->fecha_hora_peso_inicial;
        }
        if ($particion->peso_final !== null) {
            $data['peso_tara'] = (float) $particion->peso_final;
            $data['fecha_hora_peso_tara'] = $particion->fecha_hora_peso_final;
        }
        if ($particion->peso_neto !== null) {
            $data['peso_neto'] = (float) $particion->peso_neto;
        }
        if (empty($data['observaciones']) && ! empty($particion->observaciones)) {
            $data['observaciones'] = (string) $particion->observaciones;
        }

        // Metadato adicional por si el frontend lo requiere en el futuro.
        $data['particion'] = $particion->particion;

        return ApiResponse::success($data, 'Ticket de balanza de la partición obtenido correctamente.');
    }

    /**
     * Sincroniza progresivamente la guía de Entrada (`guia`) cuando en balanza
     * se informa `guia_remitente`, `guia_transportista` o `id_punto_origen`.
     *
     * @param  array<string, mixed>  $data
     */
    private static function sincronizar_guia_entrada_progresiva(
        int $idRecepcionUnidad,
        ?int $idEmpleado,
        array $data,
        ?int $idProveedorLote,
        ?int $idPuntoOrigen,
        ?int $idLoteMineral,
        ?int $idParticion,
        ?int $idClienteLote = null,
    ): void {
        $guiaRemitente = array_key_exists('guia_remitente', $data) ? $data['guia_remitente'] : null;
        $guiaTransportista = array_key_exists('guia_transportista', $data) ? $data['guia_transportista'] : null;
        $hasNumeroContacto = array_key_exists('numero_contacto', $data);
        $numeroContacto = $hasNumeroContacto && $data['numero_contacto'] !== null && trim((string) $data['numero_contacto']) !== ''
            ? trim((string) $data['numero_contacto'])
            : null;

        $hayGuiaTexto = ($guiaRemitente !== null && trim((string) $guiaRemitente) !== '')
            || ($guiaTransportista !== null && trim((string) $guiaTransportista) !== '');
        if (! $hayGuiaTexto && $idPuntoOrigen === null && $numeroContacto === null) {
            return;
        }

        $recepcion = RecepcionUnidad::find($idRecepcionUnidad);
        if (! $recepcion) {
            return;
        }

        $esOtrosServicios = $recepcion->tipo_ingreso === 'Otros Servicios';
        $emisor = $esOtrosServicios ? 'Cliente' : 'Proveedor';
        $idProveedorEmisor = $esOtrosServicios
            ? null
            : ($idProveedorLote ?? RecepcionMineralData::get_proveedor_principal_recepcion($idRecepcionUnidad));
        $idClienteEmisor = $esOtrosServicios
            ? ($idClienteLote ?? RecepcionMineralData::get_cliente_principal_recepcion($idRecepcionUnidad))
            : null;

        $payloadGuia = [
            'id_recepcion_unidad' => $idRecepcionUnidad,
            'id_empleado_registro' => $idEmpleado,
            'emisor' => $emisor,
            'id_proveedor_emisor' => $idProveedorEmisor,
            'id_cliente_emisor' => $idClienteEmisor,
            'id_punto_origen' => $idPuntoOrigen,
            'guia_remitente' => $guiaRemitente !== null ? (string) $guiaRemitente : null,
            'guia_transportista' => $guiaTransportista !== null ? (string) $guiaTransportista : null,
            'id_lote_mineral' => $idLoteMineral,
            'id_particion_lote_mineral' => $idParticion,
        ];
        if ($hasNumeroContacto) {
            $payloadGuia['numero_contacto'] = $numeroContacto;
        }

        RecepcionMineralData::upsert_guia_entrada_progresiva($payloadGuia);
    }

    /**
     * Asignar o cambiar el `tipo_ingreso` de una recepción de unidad desde balanza
     * y opcionalmente vincularla a un despacho disponible. Si la unidad ya tiene
     * lotes o particiones registradas y cambia `tipo_ingreso`, exige y aplica la
     * reasignación de proveedor/cliente por lote y limpia vínculos y guías incompatibles.
     *
     * @param  array<int, array{id_lote_mineral: int|string, id_proveedor_minero?: int|string|null, id_cliente?: int|string|null}>  $asignacionesLotes
     */
    public static function actualizar_tipo_ingreso(
        int $id,
        string $tipoIngreso,
        ?int $idDespacho = null,
        array $asignacionesLotes = [],
    ): array {
        $recepcion = RecepcionUnidad::find($id);
        if (! $recepcion) {
            return ApiResponse::error('No se encontró el registro de recepción.', 404);
        }

        $lotesActivosIds = RecepcionMineralData::get_lotes_activos_de_recepcion($id);
        $cambiaTipo = $recepcion->tipo_ingreso !== $tipoIngreso;

        if ($tipoIngreso === 'Despacho de Mineral') {
            if ($idDespacho === null || $idDespacho <= 0) {
                return ApiResponse::error('Debe seleccionar un despacho disponible.', 422);
            }
            $despacho = RecepcionMineralData::get_despacho_by_id($idDespacho);
            if (! $despacho || (bool) $despacho->es_anulado || (bool) $despacho->esta_finalizado) {
                return ApiResponse::error('El despacho seleccionado no está disponible (anulado o finalizado).', 422);
            }
        }

        $asignacionesPorLote = [];
        foreach ($asignacionesLotes as $asig) {
            $idLote = isset($asig['id_lote_mineral']) ? (int) $asig['id_lote_mineral'] : 0;
            if ($idLote > 0) {
                $asignacionesPorLote[$idLote] = $asig;
            }
        }

        if (count($lotesActivosIds) > 0 && $cambiaTipo) {
            if ($tipoIngreso === 'Recepción de Mineral') {
                foreach ($lotesActivosIds as $idLoteActivo) {
                    $provId = isset($asignacionesPorLote[$idLoteActivo]['id_proveedor_minero'])
                        ? (int) $asignacionesPorLote[$idLoteActivo]['id_proveedor_minero']
                        : 0;
                    if ($provId <= 0) {
                        return ApiResponse::error(
                            'Debe asignar un proveedor para cada lote/partición antes de cambiar a Recepción de Mineral.',
                            422,
                        );
                    }
                }
            } elseif ($tipoIngreso === 'Otros Servicios') {
                foreach ($lotesActivosIds as $idLoteActivo) {
                    $cliId = isset($asignacionesPorLote[$idLoteActivo]['id_cliente'])
                        ? (int) $asignacionesPorLote[$idLoteActivo]['id_cliente']
                        : 0;
                    if ($cliId <= 0) {
                        return ApiResponse::error(
                            'Debe asignar un cliente para cada lote/partición antes de cambiar a Otros Servicios.',
                            422,
                        );
                    }
                }
            }
        }

        $idsProveedores = [];
        $idsClientes = [];
        $asignacionesFiltradas = [];
        foreach ($lotesActivosIds as $idLoteActivo) {
            if (! isset($asignacionesPorLote[$idLoteActivo])) {
                continue;
            }
            $asig = $asignacionesPorLote[$idLoteActivo];
            $asignacionesFiltradas[] = $asig;
            if ($tipoIngreso === 'Recepción de Mineral' && ! empty($asig['id_proveedor_minero'])) {
                $idsProveedores[] = (int) $asig['id_proveedor_minero'];
            }
            if ($tipoIngreso === 'Otros Servicios' && ! empty($asig['id_cliente'])) {
                $idsClientes[] = (int) $asig['id_cliente'];
            }
        }

        DB::transaction(static function () use (
            $recepcion,
            $id,
            $tipoIngreso,
            $idDespacho,
            $lotesActivosIds,
            $cambiaTipo,
            $asignacionesFiltradas,
            $idsProveedores,
            $idsClientes,
        ): void {
            $recepcion->tipo_ingreso = $tipoIngreso;
            $recepcion->id_despacho = $tipoIngreso === 'Despacho de Mineral' ? $idDespacho : null;
            $recepcion->save();

            if (count($lotesActivosIds) > 0 && in_array($tipoIngreso, ['Recepción de Mineral', 'Otros Servicios'], true) && ! empty($asignacionesFiltradas)) {
                RecepcionMineralData::actualizar_entidad_lotes_por_cambio_tipo($asignacionesFiltradas, $tipoIngreso);
            }

            if ($cambiaTipo) {
                RecepcionMineralData::limpiar_y_sincronizar_por_cambio_tipo_ingreso(
                    $id,
                    $tipoIngreso,
                    $idsProveedores,
                    $idsClientes,
                );
            }
        });

        $updated = RecepcionMineralData::get_recepcion_by_id_with_lotes($id);

        return ApiResponse::success($updated, 'Tipo de ingreso actualizado correctamente.');
    }

    /**
     * Subir o reemplazar los archivos de guía remitente y/o transportista de una recepción desde Balanza.
     */
    public static function actualizar_archivos_guia(
        int $idRecepcionUnidad,
        ?int $idGuia,
        ?UploadedFile $remitenteFile,
        ?UploadedFile $transportistaFile,
        ?int $idEmpleado = null,
    ): array {
        $recepcion = RecepcionUnidad::find($idRecepcionUnidad);
        if (! $recepcion) {
            return ApiResponse::error('No se encontró la recepción de unidad.', 404);
        }

        if ($remitenteFile === null && $transportistaFile === null) {
            return ApiResponse::error('Debe seleccionar al menos un archivo para subir.', 422);
        }

        $guia = null;
        if ($idGuia !== null && $idGuia > 0) {
            $guia = Guia::where('id', $idGuia)
                ->where('id_recepcion_unidad', $idRecepcionUnidad)
                ->first();
            if (! $guia) {
                return ApiResponse::error('La guía indicada no pertenece a esta recepción.', 422);
            }
        } else {
            $guia = Guia::where('id_recepcion_unidad', $idRecepcionUnidad)
                ->where('momento', 'Entrada')
                ->where(static function ($q) {
                    $q->whereNull('estado')
                        ->orWhere('estado', '!=', EstadoBase::Eliminado->value);
                })
                ->orderBy('id', 'asc')
                ->first();
        }

        if (! $guia) {
            $esOtrosServicios = $recepcion->tipo_ingreso === 'Otros Servicios';
            $guia = Guia::create([
                'id_empleado_registro' => $idEmpleado,
                'id_recepcion_unidad' => $idRecepcionUnidad,
                'momento' => 'Entrada',
                'emisor' => $esOtrosServicios ? 'Cliente' : 'Proveedor',
                'id_proveedor_emisor' => $esOtrosServicios
                    ? null
                    : RecepcionMineralData::get_proveedor_principal_recepcion($idRecepcionUnidad),
                'id_cliente_emisor' => $esOtrosServicios
                    ? RecepcionMineralData::get_cliente_principal_recepcion($idRecepcionUnidad)
                    : null,
                'documentos' => json_encode([]),
                'created_at' => now()->toDateTimeString(),
                'estado' => EstadoBase::Activo->value,
            ]);
        }

        $docs = is_string($guia->documentos)
            ? (json_decode($guia->documentos, true) ?? [])
            : (is_array($guia->documentos) ? $guia->documentos : []);

        if ($remitenteFile !== null) {
            $guardados = ArchivoHelper::guardarArchivos('guias', [$remitenteFile]);
            if (! empty($guardados[0])) {
                $docs['guia_remitente'] = $guardados[0];
            }
        }

        if ($transportistaFile !== null) {
            $guardados = ArchivoHelper::guardarArchivos('guias', [$transportistaFile]);
            if (! empty($guardados[0])) {
                $docs['guia_transportista'] = $guardados[0];
            }
        }

        $guia->documentos = json_encode($docs);
        $guia->save();

        $actualizada = RecepcionMineralData::get_recepcion_by_id_with_lotes($idRecepcionUnidad);

        return ApiResponse::success($actualizada, 'Documentos de guía actualizados correctamente.');
    }

    /**
     * Listar despachos disponibles (no anulados y no finalizados) con sus detalles.
     */
    public static function get_despachos_disponibles(): array
    {
        $data = RecepcionMineralData::get_despachos_disponibles();

        return ApiResponse::success($data, 'Despachos disponibles obtenidos correctamente.');
    }

    /**
     * Agregar una carga (`distribucion_detalle`) de despacho a una unidad en balanza.
     * Opcionalmente registra y confirma de inmediato el `peso_tara` inicial.
     */
    public static function agregar_carga_despacho(
        int $idRecepcionUnidad,
        int $idDespachoDetalle,
        ?float $pesoTomado = null,
        ?float $pesoTara = null,
        ?string $observaciones = null,
    ): array {
        $recepcion = RecepcionUnidad::find($idRecepcionUnidad);
        if (! $recepcion) {
            return ApiResponse::error('No se encontró la unidad de recepción.', 404);
        }
        if ($recepcion->tipo_ingreso !== 'Despacho de Mineral') {
            return ApiResponse::error('La unidad no es de tipo Despacho de Mineral.', 422);
        }

        $detalleDespacho = RecepcionMineralData::get_despacho_detalle_by_id($idDespachoDetalle);
        if (! $detalleDespacho) {
            return ApiResponse::error('No se encontró el ítem de despacho seleccionado.', 404);
        }

        if ($recepcion->id_despacho !== null && (int) $recepcion->id_despacho !== (int) $detalleDespacho->id_despacho) {
            return ApiResponse::error('El ítem seleccionado no pertenece al despacho asignado a esta unidad.', 422);
        }

        $despacho = RecepcionMineralData::get_despacho_by_id((int) $detalleDespacho->id_despacho);
        if (! $despacho || (bool) $despacho->es_anulado || (bool) $despacho->esta_finalizado) {
            return ApiResponse::error('El despacho asociado está anulado o finalizado.', 422);
        }

        if ($pesoTara !== null && $pesoTara <= 0) {
            return ApiResponse::error('El peso tara debe ser mayor a cero.', 422);
        }

        $idDetalle = DB::transaction(static function () use (
            $recepcion,
            $idRecepcionUnidad,
            $idDespachoDetalle,
            $detalleDespacho,
            $pesoTomado,
            $pesoTara,
            $observaciones,
        ): int {
            if ($recepcion->id_despacho === null) {
                $recepcion->id_despacho = (int) $detalleDespacho->id_despacho;
                $recepcion->save();
            }

            $payload = [
                'id_recepcion_unidad' => $idRecepcionUnidad,
                'id_despacho_detalle' => $idDespachoDetalle,
                'peso_tomado' => $pesoTomado !== null ? round($pesoTomado, 6) : 0,
                'peso_tara' => $pesoTara !== null ? round($pesoTara, 6) : 0,
                'fecha_hora_peso_tara' => $pesoTara !== null ? now()->toDateTimeString() : null,
                'peso_tara_confirmado' => $pesoTara !== null ? 1 : 0,
                'peso_bruto' => 0,
                'fecha_hora_peso_bruto' => null,
                'peso_bruto_confirmado' => 0,
                'peso_neto' => 0,
                'observaciones' => $observaciones !== null && trim($observaciones) !== '' ? trim($observaciones) : null,
            ];

            $nuevoId = RecepcionMineralData::crear_distribucion_detalle($payload);

            if ($pesoTara !== null) {
                self::liberar_balanza();
            }

            return $nuevoId;
        });

        $creado = RecepcionMineralData::get_distribucion_detalle_by_id($idDetalle);

        return ApiResponse::success($creado, 'Carga de despacho agregada correctamente.');
    }

    /**
     * Registrar y confirmar el peso tara de una carga de despacho en balanza.
     */
    public static function registrar_peso_tara_despacho(
        int $idDetalle,
        float $pesoTara,
        ?string $observaciones = null,
    ): array {
        if ($pesoTara <= 0) {
            return ApiResponse::error('El peso tara debe ser mayor a cero.', 422);
        }

        $detalle = RecepcionMineralData::get_distribucion_detalle_raw($idDetalle);
        if (! $detalle) {
            return ApiResponse::error('No se encontró la carga de despacho.', 404);
        }

        $update = [
            'peso_tara' => round($pesoTara, 6),
            'fecha_hora_peso_tara' => now()->toDateTimeString(),
            'peso_tara_confirmado' => 1,
        ];

        if ($observaciones !== null) {
            $update['observaciones'] = trim($observaciones) !== '' ? trim($observaciones) : null;
        }

        // Si ya había un peso bruto registrado, recalcular o resetear según validez.
        $brutoActual = $detalle->peso_bruto !== null ? (float) $detalle->peso_bruto : 0.0;
        if ($brutoActual > 0) {
            if ($brutoActual > $pesoTara && (bool) $detalle->peso_bruto_confirmado) {
                $neto = round($brutoActual - $pesoTara, 6);
                $update['peso_neto'] = $neto;
                $update['peso_tomado'] = $neto;
            } elseif ($brutoActual <= $pesoTara) {
                $update['peso_bruto'] = 0;
                $update['fecha_hora_peso_bruto'] = null;
                $update['peso_bruto_confirmado'] = 0;
                $update['peso_neto'] = 0;
            }
        }

        DB::transaction(static function () use ($idDetalle, $update): void {
            RecepcionMineralData::actualizar_distribucion_detalle($idDetalle, $update);
            self::liberar_balanza();
        });

        $actualizado = RecepcionMineralData::get_distribucion_detalle_by_id($idDetalle);

        return ApiResponse::success($actualizado, 'Peso tara confirmado correctamente.');
    }

    /**
     * Registrar y confirmar el peso bruto de una carga de despacho en balanza.
     * Calcula `peso_neto = peso_bruto - peso_tara`, genera `ticket_balanza` si
     * no tiene, confirma `peso_tomado = peso_neto` y libera la balanza.
     */
    public static function registrar_peso_bruto_despacho(
        int $idDetalle,
        float $pesoBruto,
        ?string $observaciones = null,
    ): array {
        if ($pesoBruto <= 0) {
            return ApiResponse::error('El peso bruto debe ser mayor a cero.', 422);
        }

        $detalle = RecepcionMineralData::get_distribucion_detalle_raw($idDetalle);
        if (! $detalle) {
            return ApiResponse::error('No se encontró la carga de despacho.', 404);
        }

        $pesoTara = $detalle->peso_tara !== null ? (float) $detalle->peso_tara : 0.0;
        if ($pesoTara <= 0 || ! (bool) $detalle->peso_tara_confirmado) {
            return ApiResponse::error('Debe registrar y confirmar primero el peso tara.', 422);
        }

        if ($pesoBruto <= $pesoTara) {
            return ApiResponse::error('El peso bruto debe ser mayor que el peso tara.', 422);
        }

        $pesoNeto = round($pesoBruto - $pesoTara, 6);

        DB::transaction(static function () use ($idDetalle, $detalle, $pesoBruto, $pesoNeto, $observaciones): void {
            $update = [
                'peso_bruto' => round($pesoBruto, 6),
                'fecha_hora_peso_bruto' => now()->toDateTimeString(),
                'peso_bruto_confirmado' => 1,
                'peso_neto' => $pesoNeto,
                'peso_tomado' => $pesoNeto,
            ];

            if ($observaciones !== null) {
                $update['observaciones'] = trim($observaciones) !== '' ? trim($observaciones) : null;
            }

            if (! TicketBalanzaData::exists_activo_distribucion_detalle($idDetalle)) {
                RecepcionMineralData::crear_ticket_balanza(
                    idDistribucionDetalle: $idDetalle,
                );
            }

            RecepcionMineralData::actualizar_distribucion_detalle($idDetalle, $update);
            self::liberar_balanza();
        });

        $actualizado = RecepcionMineralData::get_distribucion_detalle_by_id($idDetalle);

        return ApiResponse::success($actualizado, 'Peso bruto confirmado y peso neto calculado correctamente.');
    }
}
