<?php

namespace App\Modules\RecepcionUnidades\Services;

use App\Models\RecepcionUnidad;
use App\Modules\RecepcionUnidades\Data\RecepcionUnidadesData;
use App\Modules\RecepcionVisitas\Services\RecepcionVisitasService;
use App\Shared\Enums\_Generic\EstadoSalida;
use App\Shared\Enums\_Generic\EstadoUnidad;
use App\Shared\Helpers\ArchivoHelper;
use App\Shared\Helpers\CamposBloqueadosHelper;
use App\Shared\Responses\_Generic\RES_CambiosLog;
use App\Shared\Responses\ApiResponse;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

class RecepcionUnidadesService
{
    /**
     * Campos que ya no son columnas de `recepcion_unidad`.
     *
     * @var array<int, string>
     */
    private const CAMPOS_RETIRADOS = [
        'id_proveedor_minero',
        'guia_remitente',
        'guia_transportista',
    ];

    /**
     * Campos que se pueden editar desde vigilancia mediante `actualizar_campos`.
     * `tipo_ingreso` queda EXPLÍCITAMENTE excluido para preservar el valor
     * existente (null si vino de vigilancia, o el fijado por programación/balanza).
     *
     * @var array<int, string>
     */
    private const CAMPOS_EDITABLES = [
        'id_empresa_transporte',
        'id_vehiculo',
        'id_vehiculo_carreta',
        'id_conductor',
        'id_tipo_vehiculo',
        'observacion',
        'observacion_salida',
        'estado_ingreso',
        'estado_salida',
        'fecha_hora_ingreso',
        'fecha_hora_salida',
        'proveedores',
        'clientes',
    ];

    /**
     * Campos estructurales que se bloquean una vez iniciado el pesaje en balanza.
     *
     * @var array<int, string>
     */
    private const CAMPOS_BLOQUEADOS_TRAS_PESAJE = [
        'id_empresa_transporte',
        'id_vehiculo',
        'id_vehiculo_carreta',
        'id_conductor',
        'id_tipo_vehiculo',
        'estado_ingreso',
        'fecha_hora_ingreso',
        'proveedores',
        'clientes',
    ];

    /**
     * Campos de texto plano en `actualizar_campos`.
     *
     * @var array<int, string>
     */
    private const CAMPOS_TEXTO = [
        'observacion',
        'observacion_salida',
        'estado_ingreso',
        'estado_salida',
    ];

    /**
     * Campos de fecha/hora en `actualizar_campos`.
     *
     * @var array<int, string>
     */
    private const CAMPOS_FECHA = [
        'fecha_hora_ingreso',
        'fecha_hora_salida',
    ];

    /**
     * Etiquetas legibles para `log_cambios` y mensajes de error.
     *
     * @var array<string, string>
     */
    private const ETIQUETAS = [
        'id_empresa_transporte' => 'Empresa de transporte',
        'id_vehiculo' => 'Vehículo',
        'id_vehiculo_carreta' => 'Vehículo carreta',
        'id_conductor' => 'Conductor',
        'id_tipo_vehiculo' => 'Tipo de vehículo',
        'observacion' => 'Observación de ingreso',
        'observacion_salida' => 'Observación de salida',
        'estado_ingreso' => 'Estado de ingreso',
        'estado_salida' => 'Estado de salida',
        'fecha_hora_ingreso' => 'Fecha y hora de ingreso',
        'fecha_hora_salida' => 'Fecha y hora de salida',
        'proveedores' => 'Proveedores',
        'clientes' => 'Clientes',
    ];

    /**
     * Tablas de referencia para validación de existencia.
     *
     * @var array<string, string>
     */
    private const TABLAS_FK = [
        'id_vehiculo' => 'vehiculo',
        'id_vehiculo_carreta' => 'vehiculo',
        'id_tipo_vehiculo' => 'tipo_vehiculo',
        'id_empresa_transporte' => 'empresa_transporte',
        'id_conductor' => 'conductor',
    ];

    /**
     * Obtener listado de recepciones filtradas.
     */
    public static function get_recepciones(array $filters): array
    {
        $data = RecepcionUnidadesData::get_recepciones($filters);

        return ApiResponse::success($data, 'Recepciones obtenidas correctamente');
    }

    /**
     * Obtener una recepción puntual (incluye sus lotes).
     */
    public static function get_recepcion(int $id): array
    {
        $recepcion = RecepcionUnidadesData::get_recepcion_by_id($id);
        if (! $recepcion) {
            return ApiResponse::error('No se encontró el registro de recepción.', 404);
        }

        $recepcion['lotes'] = RecepcionUnidadesData::get_lotes($id);

        return ApiResponse::success($recepcion, 'Recepción obtenida correctamente');
    }

    /**
     * Obtener los datos estructurados para el Ticket de Ingreso de Vehículos con Carga.
     */
    public static function get_ticket_ingreso(int $id, ?int $idGuia = null, ?int $idProveedor = null, ?int $idCliente = null): array
    {
        $ticketInfo = RecepcionUnidadesData::get_ticket_ingreso_info($id, $idGuia, $idProveedor, $idCliente);
        if (! $ticketInfo) {
            return ApiResponse::error('No se encontró la recepción de unidad o no se pudo generar el ticket.', 404);
        }

        return ApiResponse::success($ticketInfo, 'Ticket de ingreso obtenido correctamente');
    }

    /**
     * Listar los tickets de ingreso disponibles de una recepción de unidad.
     */
    public static function get_tickets_ingreso(int $id): array
    {
        if (! RecepcionUnidad::find($id)) {
            return ApiResponse::error('No se encontró el registro de recepción.', 404);
        }

        $tickets = RecepcionUnidadesData::get_tickets_ingreso($id);

        return ApiResponse::success($tickets, 'Tickets de ingreso obtenidos correctamente');
    }

    /**
     * Obtener las guías asociadas a la recepción desde la tabla unificada `guia`.
     */
    public static function get_guias_recepcion(int $id, ?string $momento = null): array
    {
        if (! RecepcionUnidad::find($id)) {
            return ApiResponse::error('No se encontró el registro de recepción.', 404);
        }

        $guias = RecepcionUnidadesData::get_guias_recepcion($id, $momento);

        return ApiResponse::success($guias, 'Guías de la recepción obtenidas correctamente');
    }

    /**
     * Crear recepción directa desde vigilancia.
     *
     * Reglas aplicadas:
     *  - `tipo_ingreso` queda SIEMPRE `null` (ignora cualquier valor recibido).
     *  - Soporta `estado_ingreso`, `fecha_hora_ingreso`, `ya_salio`,
     *    `fecha_hora_salida`, `estado_salida`, `observacion_salida`.
     *  - Guarda guías de ingreso en la tabla unificada `guia` (`momento = 'Entrada'`).
     */
    public static function crear_recepcion(array $data, array $archivos, ?array $visitaData = null): array
    {
        $data = self::resolver_contrato_guias($data);

        $tiposValidos = ['Recepción de Mineral', 'Despacho de Mineral', 'Otros Servicios'];
        $tipoIngreso = isset($data['tipo_ingreso']) ? trim((string) $data['tipo_ingreso']) : '';
        if (! in_array($tipoIngreso, $tiposValidos, true)) {
            $tipoIngreso = '';
            $hayGuiaProveedor = false;
            $hayGuiaCliente = false;
            $hayGuiaEmpresa = false;
            foreach ($data['guias'] as $guia) {
                $emisor = (string) ($guia['emisor'] ?? '');
                if ($emisor === 'Proveedor' || (int) ($guia['id_proveedor_emisor'] ?? $guia['id_proveedor'] ?? 0) > 0) {
                    $hayGuiaProveedor = true;
                } elseif ($emisor === 'Cliente' || (int) ($guia['id_cliente_emisor'] ?? 0) > 0) {
                    $hayGuiaCliente = true;
                } elseif ($emisor === 'Empresa') {
                    $hayGuiaEmpresa = true;
                }
            }

            if (! empty($data['proveedores']) || $hayGuiaProveedor) {
                $tipoIngreso = 'Recepción de Mineral';
            } elseif (! empty($data['clientes']) || $hayGuiaCliente) {
                $tipoIngreso = 'Otros Servicios';
            } elseif ($hayGuiaEmpresa) {
                $tipoIngreso = 'Despacho de Mineral';
            }
        }
        $data['tipo_ingreso'] = $tipoIngreso !== '' ? $tipoIngreso : null;

        // Validar estructura y entidades de guías antes de guardar archivos / BD.
        $guiasConDatos = array_values(array_filter(
            $data['guias'],
            static function (array $g): bool {
                return trim((string) ($g['guia_remitente'] ?? '')) !== ''
                    || trim((string) ($g['guia_transportista'] ?? '')) !== ''
                    || ! empty($g['guia_remitente_archivo'])
                    || ! empty($g['guia_transportista_archivo']);
            }
        ));

        if (! empty($guiasConDatos)) {
            try {
                $guiasNormalizadas = RecepcionUnidadesData::preparar_guias($guiasConDatos, 'Entrada');
            } catch (\InvalidArgumentException $e) {
                return ApiResponse::error($e->getMessage(), 422);
            }

            foreach ($guiasNormalizadas as $guia) {
                $idProveedor = (int) ($guia['id_proveedor_emisor'] ?? 0);
                if ($idProveedor > 0) {
                    $errorGuia = RecepcionUnidadesData::validar_unicidad_guia_proveedor(
                        $idProveedor,
                        $guia['guia_remitente'] ?? null,
                        $guia['guia_transportista'] ?? null,
                        null,
                    );

                    if ($errorGuia !== null) {
                        return ApiResponse::error($errorGuia, 409);
                    }
                }
            }

            $data['guias'] = $guiasNormalizadas;
        } else {
            $data['guias'] = [];
        }

        // Guías de salida opcionales al registrar el ingreso directo.
        $guiasSalidaCrudas = is_array($data['guias_salida'] ?? null) ? $data['guias_salida'] : [];
        $guiasSalidaArchivos = is_array($data['guias_salida_archivos'] ?? null) ? $data['guias_salida_archivos'] : [];
        $guiasSalidaResueltas = self::resolver_archivos_guias($guiasSalidaCrudas, $guiasSalidaArchivos);
        $guiasSalidaConDatos = array_values(array_filter(
            $guiasSalidaResueltas,
            static function (array $g): bool {
                return trim((string) ($g['guia_remitente'] ?? '')) !== ''
                    || trim((string) ($g['guia_transportista'] ?? '')) !== ''
                    || ! empty($g['guia_remitente_archivo'])
                    || ! empty($g['guia_transportista_archivo']);
            }
        ));
        $guiasSalidaNormalizadas = [];
        if (! empty($guiasSalidaConDatos)) {
            try {
                $guiasSalidaNormalizadas = RecepcionUnidadesData::preparar_guias($guiasSalidaConDatos, 'Salida');
            } catch (\InvalidArgumentException $e) {
                return ApiResponse::error($e->getMessage(), 422);
            }
        }

        $evidenciasGuardadas = [];
        if (! empty($archivos)) {
            $evidenciasGuardadas = ArchivoHelper::guardarArchivos('recepciones', $archivos);
        }
        $data['evidencias'] = $evidenciasGuardadas;

        try {
            $id = DB::transaction(function () use ($data, $visitaData, $guiasSalidaNormalizadas): int {
                $recepcionId = RecepcionUnidadesData::crear_recepcion($data);

                if (! empty($guiasSalidaNormalizadas)) {
                    RecepcionUnidadesData::reemplazar_guias_salida(
                        $recepcionId,
                        $guiasSalidaNormalizadas,
                        (int) $data['id_empleado_registro'],
                    );
                }

                $visitantesValidos = array_filter($visitaData['visitantes'] ?? [], function ($v) {
                    $nombre = trim($v['nombre'] ?? '');
                    $dni = trim($v['dni'] ?? '');

                    return $nombre !== '' || $dni !== '' || ! empty($v['id_visitante']);
                });
                $hasVisitantes = ! empty($visitantesValidos);
                $hasVehiculos = ! empty($visitaData['vehiculos']);

                if ($visitaData && ! empty($visitaData['id_motivo_ingreso']) && ($hasVisitantes || $hasVehiculos)) {
                    RecepcionVisitasService::crear_recepcion_para_programacion(
                        $data['id_empleado_registro'],
                        $recepcionId,
                        (int) $visitaData['id_motivo_ingreso'],
                        $visitaData['observacion'] ?? null,
                        array_values($visitantesValidos),
                        $visitaData['archivosPorIndice'] ?? [],
                        $visitaData['vehiculos'] ?? [],
                        $visitaData['archivosVehiculos'] ?? []
                    );
                }

                return $recepcionId;
            });
        } catch (\InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(), 422);
        } catch (\Throwable $e) {
            return ApiResponse::error('Error al registrar la recepción: '.$e->getMessage(), 500);
        }

        $nuevaRecepcion = RecepcionUnidadesData::get_recepcion_by_id($id);

        // Solo avisar a balanza si la unidad quedó "En Planta".
        if (empty($data['ya_salio'])) {
            UnidadesParaPesarNotifier::notificar($id);
        }

        return ApiResponse::success($nuevaRecepcion, 'Recepción de unidad registrada correctamente');
    }

    /**
     * Resolver el contrato de proveedores, clientes y guías en la creación.
     */
    private static function resolver_contrato_guias(array $data): array
    {
        $guias = [];
        foreach (($data['guias'] ?? []) as $entrada) {
            if (is_array($entrada)) {
                $guias[] = $entrada;
            }
        }

        $archivosPorIndice = is_array($data['guias_archivos'] ?? null)
            ? $data['guias_archivos']
            : [];
        $guias = self::resolver_archivos_guias($guias, $archivosPorIndice);

        $proveedores = self::limpiar_ids_positivos($data['proveedores'] ?? []);
        $idProveedorLegacy = isset($data['id_proveedor_minero']) ? (int) $data['id_proveedor_minero'] : 0;
        if ($idProveedorLegacy > 0 && ! in_array($idProveedorLegacy, $proveedores, true)) {
            $proveedores[] = $idProveedorLegacy;
        }

        if (empty($guias) && ($idProveedorLegacy > 0 || ! empty($data['guia_remitente']) || ! empty($data['guia_transportista']))) {
            $guias[] = [
                'emisor' => $idProveedorLegacy > 0 ? 'Proveedor' : 'Proveedor',
                'id_proveedor' => $idProveedorLegacy,
                'id_proveedor_emisor' => $idProveedorLegacy > 0 ? $idProveedorLegacy : null,
                'guia_remitente' => $data['guia_remitente'] ?? '',
                'guia_transportista' => $data['guia_transportista'] ?? '',
            ];
        }

        $guiaRemitenteFile = $data['guia_remitente_file'] ?? null;
        $guiaTransportistaFile = $data['guia_transportista_file'] ?? null;
        $existentes = is_array($data['documentos_programacion_existentes'] ?? null)
            ? $data['documentos_programacion_existentes']
            : null;

        $hayArchivoNuevo = ($guiaRemitenteFile instanceof UploadedFile && $guiaRemitenteFile->isValid())
            || ($guiaTransportistaFile instanceof UploadedFile && $guiaTransportistaFile->isValid());

        if (($hayArchivoNuevo || $existentes !== null) && empty($guias)) {
            $guias[] = [
                'emisor' => 'Proveedor',
                'id_proveedor' => 0,
                'guia_remitente' => '',
                'guia_transportista' => '',
            ];
        }

        if (($hayArchivoNuevo || $existentes !== null) && ! empty($guias)) {
            $indice = count($guias) - 1;

            if ($existentes !== null) {
                $guias[$indice]['guia_remitente_archivo'] = $existentes['guia_remitente'] ?? null;
                $guias[$indice]['guia_transportista_archivo'] = $existentes['guia_transportista'] ?? null;
            }

            if ($guiaRemitenteFile instanceof UploadedFile && $guiaRemitenteFile->isValid()) {
                $subidos = ArchivoHelper::guardarArchivos('guias-recepcion', [$guiaRemitenteFile]);
                $guias[$indice]['guia_remitente_archivo'] = $subidos[0] ?? null;
            }
            if ($guiaTransportistaFile instanceof UploadedFile && $guiaTransportistaFile->isValid()) {
                $subidos = ArchivoHelper::guardarArchivos('guias-recepcion', [$guiaTransportistaFile]);
                $guias[$indice]['guia_transportista_archivo'] = $subidos[0] ?? null;
            }
        }

        $data['proveedores'] = array_values(array_unique(array_merge(
            $proveedores,
            self::proveedores_de_guias($guias)
        )));
        $data['clientes'] = self::limpiar_ids_positivos($data['clientes'] ?? []);
        $data['guias'] = $guias;

        unset(
            $data['guia_remitente_file'],
            $data['guia_transportista_file'],
            $data['documentos_programacion_existentes'],
            $data['guias_archivos'],
        );

        return $data;
    }

    /**
     * IDs de proveedores presentes en una lista de guías.
     *
     * @param  array<int, array<string, mixed>>  $guias
     * @return array<int, int>
     */
    private static function proveedores_de_guias(array $guias): array
    {
        $ids = [];
        foreach ($guias as $guia) {
            if (! is_array($guia)) {
                continue;
            }
            $idProveedor = (int) ($guia['id_proveedor_emisor'] ?? $guia['id_proveedor'] ?? 0);
            if ($idProveedor > 0 && ! in_array($idProveedor, $ids, true)) {
                $ids[] = $idProveedor;
            }
        }

        return $ids;
    }

    /**
     * Listar los proveedores de una recepción de unidad.
     */
    public static function get_proveedores(int $id): array
    {
        if (! RecepcionUnidad::find($id)) {
            return ApiResponse::error('No se encontró el registro de recepción.', 404);
        }

        return ApiResponse::success(
            RecepcionUnidadesData::get_proveedores_recepcion($id),
            'Proveedores de la recepción obtenidos correctamente'
        );
    }

    /**
     * Sincronizar la lista de proveedores de una recepción de unidad.
     *
     * @param  array<int, int>  $idsProveedor
     */
    public static function set_proveedores(int $id, array $idsProveedor, int $idEmpleado): array
    {
        $recepcion = RecepcionUnidad::find($id);
        if (! $recepcion) {
            return ApiResponse::error('No se encontró el registro de recepción.', 404);
        }

        $estadoPesaje = RecepcionUnidadesData::esta_pesada_en_balanza($id);
        if ($estadoPesaje['bloqueada']) {
            return ApiResponse::error($estadoPesaje['motivo'] ?? 'La unidad ya fue pesada en balanza.', 422);
        }

        $anteriores = RecepcionUnidadesData::get_proveedores_recepcion($id);
        $nuevosIds = self::limpiar_ids_positivos($idsProveedor);

        foreach ($anteriores as $proveedor) {
            $idProveedor = (int) $proveedor['id_proveedor'];
            if (in_array($idProveedor, $nuevosIds, true)) {
                continue;
            }

            $cargas = RecepcionUnidadesData::cargas_de_proveedor($id, $idProveedor);
            if (! empty($cargas)) {
                return ApiResponse::error(
                    'No se puede quitar '.$proveedor['razon_social'].' porque la unidad ya tiene '
                    .implode(' y ', $cargas).' con ese proveedor.',
                    422
                );
            }
        }

        try {
            $proveedores = DB::transaction(function () use ($id, $nuevosIds, $idEmpleado): array {
                $lista = RecepcionUnidadesData::sync_proveedores_recepcion($id, $nuevosIds);
                RecepcionUnidadesData::asegurar_guias_entidades($id, $nuevosIds, [], $idEmpleado);

                return $lista;
            });
        } catch (\InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(), 422);
        }

        $cambios = self::diff_proveedores($anteriores, $proveedores);
        if (! empty($cambios)) {
            self::registrar_log_cambios(
                $recepcion,
                $idEmpleado,
                'Edición de proveedores de la recepción',
                $cambios
            );
        }

        return ApiResponse::success($proveedores, 'Proveedores de la recepción actualizados correctamente');
    }

    /**
     * Listar los clientes asociados a una recepción de unidad.
     */
    public static function get_clientes(int $id): array
    {
        if (! RecepcionUnidad::find($id)) {
            return ApiResponse::error('No se encontró el registro de recepción.', 404);
        }

        return ApiResponse::success(
            RecepcionUnidadesData::get_clientes_recepcion($id),
            'Clientes de la recepción obtenidos correctamente'
        );
    }

    /**
     * Sincronizar los clientes asociados a una recepción de unidad.
     *
     * @param  array<int, int>  $idsCliente
     */
    public static function set_clientes(int $id, array $idsCliente, int $idEmpleado): array
    {
        $recepcion = RecepcionUnidad::find($id);
        if (! $recepcion) {
            return ApiResponse::error('No se encontró el registro de recepción.', 404);
        }

        $estadoPesaje = RecepcionUnidadesData::esta_pesada_en_balanza($id);
        if ($estadoPesaje['bloqueada']) {
            return ApiResponse::error($estadoPesaje['motivo'] ?? 'La unidad ya fue pesada en balanza.', 422);
        }

        $anteriores = RecepcionUnidadesData::get_clientes_recepcion($id);
        $nuevosIds = self::limpiar_ids_positivos($idsCliente);

        try {
            $clientes = DB::transaction(function () use ($id, $nuevosIds, $idEmpleado): array {
                $lista = RecepcionUnidadesData::sync_clientes_recepcion($id, $nuevosIds);
                RecepcionUnidadesData::asegurar_guias_entidades($id, [], $nuevosIds, $idEmpleado);

                return $lista;
            });
        } catch (\InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(), 422);
        }

        $cambios = self::diff_clientes($anteriores, $clientes);
        if (! empty($cambios)) {
            self::registrar_log_cambios(
                $recepcion,
                $idEmpleado,
                'Edición de clientes de la recepción',
                $cambios
            );
        }

        return ApiResponse::success($clientes, 'Clientes de la recepción actualizados correctamente');
    }

    /**
     * Obtener las guías de una recepción desde la tabla unificada `guia`.
     * Si `$momento` es `null` retorna las de Entrada (compatibilidad por defecto);
     * si se pasa `'Entrada'`, `'Salida'` o `'todos'` retorna según corresponda.
     */
    public static function get_guias(int $id, ?string $momento = 'Entrada'): array
    {
        if (! RecepcionUnidad::find($id)) {
            return ApiResponse::error('No se encontró el registro de recepción.', 404);
        }

        $momentoFiltro = ($momento === 'todos' || $momento === '') ? null : $momento;
        $guias = RecepcionUnidadesData::get_guias($id, $momentoFiltro);

        return ApiResponse::success($guias, 'Guías de la recepción obtenidas correctamente');
    }

    /**
     * Reemplazar las guías de ENTRADA (`momento = 'Entrada'`) en la tabla unificada `guia`.
     */
    public static function set_guias(int $id, array $guias, int $idEmpleado, array $archivosPorIndice = []): array
    {
        $recepcion = RecepcionUnidad::find($id);
        if (! $recepcion) {
            return ApiResponse::error('No se encontró el registro de recepción.', 404);
        }

        $guias = self::resolver_archivos_guias($guias, $archivosPorIndice);
        $anteriores = RecepcionUnidadesData::get_guias($id, 'Entrada');

        try {
            $normalizadas = RecepcionUnidadesData::preparar_guias($guias, 'Entrada');
        } catch (\InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(), 422);
        }

        $errorLimite = RecepcionUnidadesData::validar_limite_guias_entidad($id, $normalizadas, 'Entrada');
        if ($errorLimite !== null) {
            return ApiResponse::error($errorLimite, 422);
        }

        $errorBloqueo = self::validar_guias_bloqueadas(
            $anteriores,
            $normalizadas,
            CamposBloqueadosHelper::normalizar($recepcion->campos_bloqueados),
        );
        if ($errorBloqueo !== null) {
            return ApiResponse::error($errorBloqueo, 422);
        }

        foreach ($normalizadas as $guia) {
            $idProveedor = (int) ($guia['id_proveedor_emisor'] ?? 0);
            if ($idProveedor > 0) {
                $errorGuia = RecepcionUnidadesData::validar_unicidad_guia_proveedor(
                    $idProveedor,
                    $guia['guia_remitente'],
                    $guia['guia_transportista'],
                    $id,
                );

                if ($errorGuia !== null) {
                    return ApiResponse::error($errorGuia, 409);
                }
            }
        }

        $idsDesdeGuias = self::proveedores_de_guias($normalizadas);
        $errorCarga = self::validar_proveedores_con_cargas(
            $id,
            $idsDesdeGuias,
            RecepcionUnidadesData::get_proveedores_recepcion($id)
        );
        if ($errorCarga !== null) {
            return ApiResponse::error($errorCarga, 422);
        }

        try {
            $guardadas = DB::transaction(function () use ($id, $guias, $idEmpleado, $idsDesdeGuias): array {
                $res = RecepcionUnidadesData::reemplazar_guias($id, $guias, $idEmpleado, 'Entrada');
                if (! empty($idsDesdeGuias)) {
                    RecepcionUnidadesData::sync_proveedores_recepcion($id, $idsDesdeGuias);
                }

                return $res;
            });
        } catch (\InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(), 422);
        }

        $cambios = self::diff_guias($anteriores, $guardadas, 'guia.entrada');
        if (! empty($cambios)) {
            self::registrar_log_cambios(
                $recepcion,
                $idEmpleado,
                'Edición de guías de ingreso de la recepción',
                $cambios
            );
        }

        return ApiResponse::success($guardadas, 'Guías de la recepción actualizadas correctamente');
    }

    /**
     * Reemplazar las guías de SALIDA (`momento = 'Salida'`) en la tabla unificada `guia`.
     */
    public static function set_guias_salida(int $id, array $guias, int $idEmpleado, array $archivosPorIndice = []): array
    {
        $recepcion = RecepcionUnidad::find($id);
        if (! $recepcion) {
            return ApiResponse::error('No se encontró el registro de recepción.', 404);
        }

        $anteriores = RecepcionUnidadesData::get_guias_salida($id);
        $guias = self::resolver_archivos_guias($guias, $archivosPorIndice);

        try {
            $normalizadas = RecepcionUnidadesData::preparar_guias($guias, 'Salida');
        } catch (\InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(), 422);
        }

        $errorLimite = RecepcionUnidadesData::validar_limite_guias_entidad($id, $normalizadas, 'Salida');
        if ($errorLimite !== null) {
            return ApiResponse::error($errorLimite, 422);
        }

        try {
            $guardadas = DB::transaction(function () use ($id, $guias, $idEmpleado): array {
                return RecepcionUnidadesData::reemplazar_guias_salida($id, $guias, $idEmpleado);
            });
        } catch (\InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(), 422);
        }

        $cambios = self::diff_guias($anteriores, $guardadas, 'guia.salida');
        if (! empty($cambios)) {
            self::registrar_log_cambios(
                $recepcion,
                $idEmpleado,
                'Edición de guías de salida de la recepción',
                $cambios
            );
        }

        return ApiResponse::success($guardadas, 'Guías de salida actualizadas correctamente');
    }

    /**
     * Editar campos de una recepción de unidad.
     *
     * Reglas:
     *  - `tipo_ingreso` NUNCA se modifica desde vigilancia.
     *  - Mientras `estado_pesaje === 'Sin Pesar'` y no existan lotes ni
     *    distribuciones pesados en balanza, permite actualizar: vehículo,
     *    carreta, conductor, empresa transporte, tipo_vehiculo, observación,
     *    estado_ingreso, fecha_hora_ingreso, fecha_hora_salida, estado_salida,
     *    proveedores y clientes.
     *  - Una vez iniciado el pesaje en balanza, solo se permite actualizar
     *    observaciones, fecha_hora_salida y estado_salida.
     */
    public static function actualizar_campos(int $id, array $campos, int $idEmpleado, ?string $motivo = null): array
    {
        $recepcion = RecepcionUnidad::find($id);
        if (! $recepcion) {
            return ApiResponse::error('No se encontró el registro de recepción.', 404);
        }

        if (empty($campos)) {
            return ApiResponse::error('No se envió ningún campo a actualizar.', 422);
        }

        $llegadaPendiente = (bool) $recepcion->es_programacion
            && empty($recepcion->id_empleado_recepcion);

        if ($llegadaPendiente) {
            return ApiResponse::error(
                'No se puede editar: primero debe confirmar la llegada de la unidad.',
                422
            );
        }

        // Nunca permitir editar `tipo_ingreso` desde vigilancia.
        if (array_key_exists('tipo_ingreso', $campos)) {
            unset($campos['tipo_ingreso']);
            if (empty($campos)) {
                return ApiResponse::error('El campo tipo_ingreso no puede modificarse desde vigilancia.', 422);
            }
        }

        $estadoPesaje = RecepcionUnidadesData::esta_pesada_en_balanza($id);

        foreach ($campos as $campo => $valor) {
            if (in_array($campo, self::CAMPOS_RETIRADOS, true)) {
                return ApiResponse::error(
                    'El campo "'.CamposBloqueadosHelper::etiqueta($campo).'" ya no se edita aquí: '
                    .'usa los endpoints de proveedores y guías de la recepción.',
                    422
                );
            }

            if (! in_array($campo, self::CAMPOS_EDITABLES, true)) {
                return ApiResponse::error('El campo "'.$campo.'" no se puede editar.', 422);
            }

            if ($estadoPesaje['bloqueada'] && in_array($campo, self::CAMPOS_BLOQUEADOS_TRAS_PESAJE, true)) {
                return ApiResponse::error(
                    $estadoPesaje['motivo'] ?? 'No se puede editar el campo "'.self::etiqueta($campo).'" porque la unidad ya fue pesada.',
                    422
                );
            }
        }

        // Validar valores de catálogo, enums y fechas antes de abrir transacción.
        $estadosSalidaValidos = array_column(EstadoSalida::cases(), 'value');
        foreach ($campos as $campo => $valor) {
            if ($campo === 'proveedores' || $campo === 'clientes') {
                if (! is_array($valor)) {
                    return ApiResponse::error('El campo "'.self::etiqueta($campo).'" debe ser una lista de IDs.', 422);
                }

                continue;
            }

            if ($valor === null || $valor === '') {
                continue;
            }

            if ($campo === 'estado_ingreso' || $campo === 'estado_salida') {
                if (! in_array((string) $valor, $estadosSalidaValidos, true)) {
                    return ApiResponse::error(
                        'El valor indicado para "'.self::etiqueta($campo).'" no es válido.',
                        422
                    );
                }

                continue;
            }

            if (in_array($campo, self::CAMPOS_FECHA, true)) {
                try {
                    $fecha = Carbon::parse((string) $valor);
                    if (! $fecha->isValid()) {
                        return ApiResponse::error(
                            'El valor indicado para "'.self::etiqueta($campo).'" no es una fecha válida.',
                            422
                        );
                    }
                } catch (\Throwable) {
                    return ApiResponse::error(
                        'El valor indicado para "'.self::etiqueta($campo).'" no es una fecha válida.',
                        422
                    );
                }

                continue;
            }

            $tabla = self::TABLAS_FK[$campo] ?? null;
            if ($tabla !== null && ! RecepcionUnidadesData::existe_en_tabla($tabla, (int) $valor)) {
                return ApiResponse::error(
                    'El valor indicado para "'.self::etiqueta($campo).'" no existe.',
                    422
                );
            }
        }

        try {
            DB::transaction(function () use ($id, $recepcion, $campos, $idEmpleado, $motivo) {
                $cambios = [];

                foreach ($campos as $campo => $valor) {
                    if ($campo === 'proveedores') {
                        $anteriores = RecepcionUnidadesData::get_proveedores_recepcion($id);
                        $nuevos = RecepcionUnidadesData::sync_proveedores_recepcion($id, self::limpiar_ids_positivos($valor));
                        $cambios = array_merge($cambios, self::diff_proveedores($anteriores, $nuevos));

                        continue;
                    }

                    if ($campo === 'clientes') {
                        $anteriores = RecepcionUnidadesData::get_clientes_recepcion($id);
                        $nuevos = RecepcionUnidadesData::sync_clientes_recepcion($id, self::limpiar_ids_positivos($valor));
                        $cambios = array_merge($cambios, self::diff_clientes($anteriores, $nuevos));

                        continue;
                    }

                    $valorAnterior = $recepcion->{$campo};
                    $esTexto = in_array($campo, self::CAMPOS_TEXTO, true);
                    $esFecha = in_array($campo, self::CAMPOS_FECHA, true);

                    if ($valor === null || $valor === '') {
                        $valorNuevo = null;
                    } elseif ($esFecha) {
                        $valorNuevo = Carbon::parse((string) $valor)->toDateTimeString();
                    } elseif ($esTexto) {
                        $valorNuevo = trim((string) $valor);
                    } else {
                        $valorNuevo = (int) $valor;
                    }

                    $sinCambio = ($esTexto || $esFecha)
                        ? (string) ($valorAnterior ?? '') === (string) ($valorNuevo ?? '')
                        : (int) ($valorAnterior ?? 0) === (int) ($valorNuevo ?? 0);

                    if ($sinCambio) {
                        continue;
                    }

                    $cambios[] = [
                        'campo_bd' => $campo,
                        'campo' => self::etiqueta($campo),
                        'valor_anterior' => ($esTexto || $esFecha)
                            ? ($valorAnterior !== null && $valorAnterior !== '' ? (string) $valorAnterior : '— (vacío)')
                            : RecepcionUnidadesData::nombre_legible_campo($campo, $valorAnterior),
                        'valor_nuevo' => ($esTexto || $esFecha)
                            ? ($valorNuevo !== null && $valorNuevo !== '' ? (string) $valorNuevo : '— (vacío)')
                            : RecepcionUnidadesData::nombre_legible_campo($campo, $valorNuevo),
                    ];

                    $recepcion->{$campo} = $valorNuevo;

                    if ($campo === 'fecha_hora_salida') {
                        $recepcion->estado = $valorNuevo !== null
                            ? EstadoUnidad::FueraDePlanta->value
                            : EstadoUnidad::EnPlanta->value;
                    }
                }

                if (empty($cambios)) {
                    return;
                }

                $log = $recepcion->log_cambios ?? [];
                if (is_string($log)) {
                    $log = json_decode($log, true) ?? [];
                }
                if (! is_array($log)) {
                    $log = [];
                }
                $log[] = RES_CambiosLog::crear(
                    $idEmpleado,
                    $motivo ?: 'Edición de datos de la recepción de unidad',
                    $cambios
                );
                $recepcion->log_cambios = json_encode($log);
                $recepcion->save();
            });
        } catch (\InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(), 422);
        } catch (\Throwable $e) {
            return ApiResponse::error('Error al actualizar la recepción: '.$e->getMessage(), 500);
        }

        $actualizada = RecepcionUnidadesData::get_recepcion_by_id($id);

        return ApiResponse::success($actualizada, 'Recepción actualizada correctamente.');
    }

    /**
     * Registrar la salida de una unidad y sus guías de salida en `guia`.
     */
    public static function registrar_salida(
        int $id,
        string $estadoSalida,
        ?string $observacionSalida,
        array $evidencias,
        int $idEmpleadoOperador,
        array $guiasSalida = [],
        array $guiasArchivos = []
    ): array {
        $recepcion = RecepcionUnidad::find($id);
        if (! $recepcion) {
            return ApiResponse::error('No se encontró el registro de recepción.', 404);
        }

        $guiasSalidaNormalizadas = [];
        if (! empty($guiasSalida)) {
            try {
                $guiasSalida = self::resolver_archivos_guias($guiasSalida, $guiasArchivos);
                $guiasSalidaNormalizadas = RecepcionUnidadesData::preparar_guias($guiasSalida, 'Salida');
            } catch (\InvalidArgumentException $e) {
                return ApiResponse::error($e->getMessage(), 422);
            }

            $errorLimite = RecepcionUnidadesData::validar_limite_guias_entidad($id, $guiasSalidaNormalizadas, 'Salida');
            if ($errorLimite !== null) {
                return ApiResponse::error($errorLimite, 422);
            }
        }

        $guiasSalidaAnteriores = RecepcionUnidadesData::get_guias_salida($id);
        $nowStr = now()->toDateTimeString();

        $uploaded = [];
        $uploadedUrls = [];
        if (! empty($evidencias)) {
            $uploaded = ArchivoHelper::guardarArchivos('evidencias/salida', $evidencias);
            if (! empty($uploaded)) {
                $uploadedUrls = array_map(fn ($f) => $f['url'], $uploaded);
            }
        }

        try {
            DB::transaction(function () use (
                $id,
                $recepcion,
                $estadoSalida,
                $observacionSalida,
                $uploaded,
                $uploadedUrls,
                $nowStr,
                $guiasSalida,
                $guiasSalidaAnteriores,
                $idEmpleadoOperador
            ): void {
                if (! empty($uploaded)) {
                    $rawEv = $recepcion->evidencias;
                    $existingEv = is_array($rawEv)
                        ? $rawEv
                        : (is_string($rawEv) ? (json_decode($rawEv, true) ?? []) : []);

                    $normalizedExisting = array_map(function ($item) {
                        if (is_string($item)) {
                            $nombre = pathinfo(parse_url($item, PHP_URL_PATH) ?? '', PATHINFO_FILENAME);
                            $ext = pathinfo(parse_url($item, PHP_URL_PATH) ?? '', PATHINFO_EXTENSION);

                            return [
                                'url' => $item,
                                'path_relativo' => str_replace(asset('storage/').'/', '', $item),
                                'nombre_original' => $nombre ?: 'archivo',
                                'extension' => $ext ?: 'bin',
                            ];
                        }

                        return $item;
                    }, $existingEv);

                    $recepcion->evidencias = json_encode(array_merge($normalizedExisting, $uploaded));
                }

                $recepcion->estado_salida = $estadoSalida;
                $recepcion->observacion_salida = $observacionSalida;
                $recepcion->fecha_hora_salida = $nowStr;
                $recepcion->estado = EstadoUnidad::FueraDePlanta->value;
                if (! empty($recepcion->id_despacho)) {
                    $recepcion->estado_despacho = 'Salió de Planta';
                }
                $recepcion->save();

                if (! empty($guiasSalida)) {
                    $guardadas = RecepcionUnidadesData::reemplazar_guias_salida(
                        $id,
                        $guiasSalida,
                        $idEmpleadoOperador
                    );

                    $cambiosGuiasSalida = self::diff_guias(
                        $guiasSalidaAnteriores,
                        $guardadas,
                        'guia.salida'
                    );
                    if (! empty($cambiosGuiasSalida)) {
                        self::registrar_log_cambios(
                            $recepcion,
                            $idEmpleadoOperador,
                            'Registro de salida de unidad',
                            $cambiosGuiasSalida
                        );
                    }
                }

                RecepcionUnidadesData::actualizar_visitas_salida(
                    $id,
                    $nowStr,
                    $observacionSalida,
                    $uploadedUrls
                );
            });
        } catch (\InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(), 422);
        } catch (\Throwable $e) {
            return ApiResponse::error('Error al registrar la salida: '.$e->getMessage(), 500);
        }

        $updated = RecepcionUnidadesData::get_recepcion_by_id($id);

        return ApiResponse::success($updated, 'Salida de unidad registrada correctamente');
    }

    /**
     * Listar lotes de una recepción de unidad.
     */
    public static function get_lotes(int $id): array
    {
        return ApiResponse::success(RecepcionUnidadesData::get_lotes($id), 'Lotes obtenidos correctamente');
    }

    /**
     * Generar un nuevo lote para la recepción indicada.
     */
    public static function crear_lote(int $id, int $idEmpleado): array
    {
        $recepcion = RecepcionUnidad::find($id);
        if (! $recepcion) {
            return ApiResponse::error('No se encontró el registro de recepción.', 404);
        }

        $lote = RecepcionUnidadesData::crear_lote($id, $idEmpleado);

        return ApiResponse::success($lote, 'Lote generado correctamente');
    }

    /**
     * Eliminar un lote.
     */
    public static function eliminar_lote(int $loteId): array
    {
        $deleted = RecepcionUnidadesData::eliminar_lote($loteId);
        if (! $deleted) {
            return ApiResponse::error('No se encontró el lote a eliminar.', 404);
        }

        return ApiResponse::success(null, 'Lote eliminado correctamente');
    }

    private static function validar_proveedores_con_cargas(
        int $idRecepcion,
        array $idsResultantes,
        array $proveedoresActuales
    ): ?string {
        foreach ($proveedoresActuales as $proveedor) {
            $idProveedor = (int) $proveedor['id_proveedor'];
            if (in_array($idProveedor, $idsResultantes, true)) {
                continue;
            }

            $cargas = RecepcionUnidadesData::cargas_de_proveedor($idRecepcion, $idProveedor);
            if (! empty($cargas)) {
                return 'No se puede quitar la guía de '.$proveedor['razon_social'].' porque la unidad ya tiene '
                    .implode(' y ', $cargas).' con ese proveedor.';
            }
        }

        return null;
    }

    private static function resolver_archivos_guias(array $guias, array $archivosPorIndice): array
    {
        if (empty($archivosPorIndice)) {
            return $guias;
        }

        foreach ($guias as $indice => $guia) {
            if (! is_array($guia)) {
                continue;
            }

            $archivos = $archivosPorIndice[$indice] ?? null;
            if (! is_array($archivos)) {
                continue;
            }

            $guia['guia_remitente_archivo'] = self::resolver_archivo_guia(
                $guia['guia_remitente_archivo'] ?? null,
                $archivos['guia_remitente'] ?? null,
            );
            $guia['guia_transportista_archivo'] = self::resolver_archivo_guia(
                $guia['guia_transportista_archivo'] ?? null,
                $archivos['guia_transportista'] ?? null,
            );

            $guias[$indice] = $guia;
        }

        return $guias;
    }

    private static function resolver_archivo_guia(mixed $existente, mixed $nuevo): mixed
    {
        if ($nuevo instanceof UploadedFile && $nuevo->isValid()) {
            $subidos = ArchivoHelper::guardarArchivos('guias-recepcion', [$nuevo]);

            return $subidos[0] ?? null;
        }

        return $existente;
    }

    private static function validar_guias_bloqueadas(array $anteriores, array $nuevas, array $bloqueadosRecepcion): ?string
    {
        $archivoId = static function (mixed $archivo): string {
            if (! is_array($archivo)) {
                return '';
            }

            return trim((string) ($archivo['path_relativo'] ?? $archivo['url'] ?? ''));
        };

        $mapaAnterior = [];
        $mapaNuevo = [];
        foreach ($anteriores as $guia) {
            $mapaAnterior[self::clave_entidad_guia($guia)] = $guia;
        }
        foreach ($nuevas as $guia) {
            $mapaNuevo[self::clave_entidad_guia($guia)] = $guia;
        }

        // Impedir eliminar guías que llegaron con campos bloqueados desde programación.
        foreach ($mapaAnterior as $clave => $anterior) {
            $bloqueadosGuia = CamposBloqueadosHelper::normalizar($anterior['campos_bloqueados'] ?? []);
            if (! empty($bloqueadosGuia) && ! isset($mapaNuevo[$clave])) {
                return 'No se puede eliminar una guía que tiene campos registrados en la programación.';
            }
        }

        foreach ($mapaNuevo as $clave => $guia) {
            $anterior = $mapaAnterior[$clave] ?? null;
            if ($anterior === null) {
                continue;
            }

            $bloqueados = array_values(array_unique(array_merge(
                $bloqueadosRecepcion,
                CamposBloqueadosHelper::normalizar($anterior['campos_bloqueados'] ?? []),
            )));

            if (empty($bloqueados)) {
                continue;
            }

            if (
                in_array('guia_remitente', $bloqueados, true)
                && (string) ($anterior['guia_remitente'] ?? '') !== (string) ($guia['guia_remitente'] ?? '')
            ) {
                return 'La guía remitente se registró en la programación y no se puede modificar.';
            }

            if (
                in_array('guia_transportista', $bloqueados, true)
                && (string) ($anterior['guia_transportista'] ?? '') !== (string) ($guia['guia_transportista'] ?? '')
            ) {
                return 'La guía transportista se registró en la programación y no se puede modificar.';
            }

            if (
                in_array('guia_remitente_archivo', $bloqueados, true)
                && $archivoId($anterior['guia_remitente_archivo'] ?? null) !== $archivoId($guia['guia_remitente_archivo'] ?? null)
            ) {
                return 'El archivo de la guía remitente se registró en la programación y no se puede modificar.';
            }

            if (
                in_array('guia_transportista_archivo', $bloqueados, true)
                && $archivoId($anterior['guia_transportista_archivo'] ?? null) !== $archivoId($guia['guia_transportista_archivo'] ?? null)
            ) {
                return 'El archivo de la guía transportista se registró en la programación y no se puede modificar.';
            }
        }

        return null;
    }

    private static function diff_proveedores(array $anteriores, array $nuevos): array
    {
        $mapaAnterior = [];
        foreach ($anteriores as $proveedor) {
            $mapaAnterior[$proveedor['id_proveedor']] = $proveedor['razon_social'];
        }

        $mapaNuevo = [];
        foreach ($nuevos as $proveedor) {
            $mapaNuevo[$proveedor['id_proveedor']] = $proveedor['razon_social'];
        }

        $cambios = [];
        foreach (array_diff_key($mapaNuevo, $mapaAnterior) as $razonSocial) {
            $cambios[] = [
                'campo_bd' => 'proveedor_recepcion',
                'campo' => 'Proveedor agregado',
                'valor_anterior' => null,
                'valor_nuevo' => $razonSocial,
            ];
        }
        foreach (array_diff_key($mapaAnterior, $mapaNuevo) as $razonSocial) {
            $cambios[] = [
                'campo_bd' => 'proveedor_recepcion',
                'campo' => 'Proveedor eliminado',
                'valor_anterior' => $razonSocial,
                'valor_nuevo' => null,
            ];
        }

        return $cambios;
    }

    private static function diff_clientes(array $anteriores, array $nuevos): array
    {
        $mapaAnterior = [];
        foreach ($anteriores as $cliente) {
            $mapaAnterior[$cliente['id_cliente']] = $cliente['razon_social'];
        }

        $mapaNuevo = [];
        foreach ($nuevos as $cliente) {
            $mapaNuevo[$cliente['id_cliente']] = $cliente['razon_social'];
        }

        $cambios = [];
        foreach (array_diff_key($mapaNuevo, $mapaAnterior) as $razonSocial) {
            $cambios[] = [
                'campo_bd' => 'cliente_recepcion',
                'campo' => 'Cliente agregado',
                'valor_anterior' => null,
                'valor_nuevo' => $razonSocial,
            ];
        }
        foreach (array_diff_key($mapaAnterior, $mapaNuevo) as $razonSocial) {
            $cambios[] = [
                'campo_bd' => 'cliente_recepcion',
                'campo' => 'Cliente eliminado',
                'valor_anterior' => $razonSocial,
                'valor_nuevo' => null,
            ];
        }

        return $cambios;
    }

    private static function diff_guias(array $anteriores, array $nuevas, string $campoBd = 'guia'): array
    {
        $mapaAnterior = [];
        foreach ($anteriores as $guia) {
            $mapaAnterior[self::clave_entidad_guia($guia)] = $guia;
        }

        $mapaNuevo = [];
        foreach ($nuevas as $guia) {
            $mapaNuevo[self::clave_entidad_guia($guia)] = $guia;
        }

        $cambios = [];
        foreach ($mapaNuevo as $clave => $guia) {
            $anterior = $mapaAnterior[$clave] ?? null;
            if ($anterior === null) {
                $cambios[] = [
                    'campo_bd' => $campoBd,
                    'campo' => 'Guía agregada',
                    'valor_anterior' => null,
                    'valor_nuevo' => self::resumen_guia($guia),
                ];

                continue;
            }

            if ((string) ($anterior['guia_remitente'] ?? '') !== (string) ($guia['guia_remitente'] ?? '')) {
                $cambios[] = [
                    'campo_bd' => $campoBd.'.guia_remitente',
                    'campo' => 'Guía remitente',
                    'valor_anterior' => $anterior['guia_remitente'] ?? '',
                    'valor_nuevo' => $guia['guia_remitente'] ?? '',
                ];
            }
            if ((string) ($anterior['guia_transportista'] ?? '') !== (string) ($guia['guia_transportista'] ?? '')) {
                $cambios[] = [
                    'campo_bd' => $campoBd.'.guia_transportista',
                    'campo' => 'Guía transportista',
                    'valor_anterior' => $anterior['guia_transportista'] ?? '',
                    'valor_nuevo' => $guia['guia_transportista'] ?? '',
                ];
            }
        }

        foreach ($mapaAnterior as $clave => $guia) {
            if (! isset($mapaNuevo[$clave])) {
                $cambios[] = [
                    'campo_bd' => $campoBd,
                    'campo' => 'Guía eliminada',
                    'valor_anterior' => self::resumen_guia($guia),
                    'valor_nuevo' => null,
                ];
            }
        }

        return $cambios;
    }

    private static function clave_entidad_guia(array $guia): string
    {
        $emisor = (string) ($guia['emisor'] ?? 'Proveedor');
        if ($emisor === 'Cliente') {
            return 'C:'.(int) ($guia['id_cliente_emisor'] ?? 0);
        }
        if ($emisor === 'Empresa') {
            return 'E:'.(int) ($guia['id'] ?? $guia['id_empresa_emisora'] ?? 0);
        }

        return 'P:'.(int) ($guia['id_proveedor_emisor'] ?? $guia['id_proveedor'] ?? 0);
    }

    private static function resumen_guia(array $guia): string
    {
        $remitente = (string) ($guia['guia_remitente'] ?? '');
        $transportista = (string) ($guia['guia_transportista'] ?? '');

        return 'Remitente: '.($remitente !== '' ? $remitente : '—')
            .' | Transportista: '.($transportista !== '' ? $transportista : '—');
    }

    private static function registrar_log_cambios(
        RecepcionUnidad $recepcion,
        int $idEmpleado,
        string $motivo,
        array $cambios
    ): void {
        $log = $recepcion->log_cambios ?? [];
        if (is_string($log)) {
            $log = json_decode($log, true) ?? [];
        }
        if (! is_array($log)) {
            $log = [];
        }

        $log[] = RES_CambiosLog::crear($idEmpleado, $motivo, $cambios);

        RecepcionUnidadesData::actualizar_log_cambios((int) $recepcion->id, $log);
    }

    private static function etiqueta(string $campo): string
    {
        return self::ETIQUETAS[$campo] ?? CamposBloqueadosHelper::etiqueta($campo);
    }

    /**
     * @param  array<int, mixed>  $lista
     * @return array<int, int>
     */
    private static function limpiar_ids_positivos(array $lista): array
    {
        $ids = [];
        foreach ($lista as $item) {
            $n = (int) $item;
            if ($n > 0 && ! in_array($n, $ids, true)) {
                $ids[] = $n;
            }
        }

        return $ids;
    }
}
