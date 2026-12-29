<?php

namespace App\Modules\RecepcionUnidades\Controllers;

use App\Modules\RecepcionUnidades\Data\RecepcionUnidadesData;
use App\Modules\RecepcionUnidades\Services\RecepcionUnidadesService;
use App\Shared\Enums\_Generic\EstadoSalida;
use App\Shared\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class RecepcionUnidadesController extends Controller
{
    /**
     * Obtener listado de recepciones filtradas.
     */
    public function get_recepciones(Request $request): JsonResponse
    {
        $filters = [
            'fecha_inicio' => $request->query('fecha_inicio'),
            'fecha_fin' => $request->query('fecha_fin'),
            'placa' => $request->query('placa'),
            'id_empresa_transporte' => $request->query('id_empresa_transporte'),
            'tipo_ingreso' => $request->query('tipo_ingreso'),
        ];

        return response()->json(RecepcionUnidadesService::get_recepciones($filters));
    }

    /**
     * Obtener una recepción puntual con sus lotes asociados.
     */
    public function get_recepcion(int $id): JsonResponse
    {
        return response()->json(RecepcionUnidadesService::get_recepcion($id));
    }

    /**
     * Obtener datos estructurados para imprimir el Ticket de Ingreso de Vehículos con Carga.
     */
    public function get_ticket_ingreso(Request $request, int $id): JsonResponse
    {
        $idGuia = $request->query('id_guia') ? (int) $request->query('id_guia') : null;
        $idProveedor = $request->query('id_proveedor') ? (int) $request->query('id_proveedor') : null;
        $idCliente = $request->query('id_cliente') ? (int) $request->query('id_cliente') : null;

        return response()->json(RecepcionUnidadesService::get_ticket_ingreso($id, $idGuia, $idProveedor, $idCliente));
    }

    /**
     * Obtener los tickets de ingreso disponibles de una recepción de unidad.
     */
    public function get_tickets_ingreso(int $id): JsonResponse
    {
        return response()->json(RecepcionUnidadesService::get_tickets_ingreso($id));
    }

    /**
     * Obtener las guías asociadas a la recepción desde la tabla unificada `guia`.
     * Acepta `?momento=Entrada|Salida`.
     */
    public function get_guias(Request $request, int $id): JsonResponse
    {
        $momento = $request->query('momento');
        $momentoValido = in_array($momento, RecepcionUnidadesData::MOMENTOS_VALIDOS, true)
            ? $momento
            : null;

        return response()->json(RecepcionUnidadesService::get_guias_recepcion($id, $momentoValido));
    }

    /**
     * Obtener las guías (remitente/transportista + archivos) desde la tabla `guia`.
     * Acepta `?momento=Entrada|Salida|todos` (default: 'Entrada').
     */
    public function get_guias_recepcion(Request $request, int $id): JsonResponse
    {
        $momento = $request->query('momento', 'Entrada');

        return response()->json(RecepcionUnidadesService::get_guias($id, is_string($momento) ? $momento : 'Entrada'));
    }

    /**
     * Reemplazar las guías de ENTRADA en la tabla unificada `guia`.
     */
    public function set_guias_recepcion(Request $request, int $id): JsonResponse
    {
        $datos = $request->all();
        $datos['guias'] = self::decodificar_guias($request->input('guias'));

        $validator = Validator::make($datos, self::reglas_guias('guias'));
        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        $authUser = $request->attributes->get('auth_user');
        if (! $authUser || empty($authUser->id_empleado)) {
            return response()->json(ApiResponse::error('No se pudo determinar el empleado logueado.'), 401);
        }

        return response()->json(RecepcionUnidadesService::set_guias(
            $id,
            $datos['guias'],
            (int) $authUser->id_empleado,
            $request->file('guias_archivos', [])
        ));
    }

    /**
     * Reemplazar las guías de SALIDA en la tabla unificada `guia`.
     */
    public function set_guias_salida(Request $request, int $id): JsonResponse
    {
        $datos = $request->all();
        $datos['guias'] = self::decodificar_guias($request->input('guias'));

        $validator = Validator::make($datos, self::reglas_guias('guias'));
        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        $authUser = $request->attributes->get('auth_user');
        if (! $authUser || empty($authUser->id_empleado)) {
            return response()->json(ApiResponse::error('No se pudo determinar el empleado logueado.'), 401);
        }

        return response()->json(RecepcionUnidadesService::set_guias_salida(
            $id,
            $datos['guias'],
            (int) $authUser->id_empleado,
            $request->file('guias_archivos', [])
        ));
    }

    /**
     * Listar los proveedores de la carga de una recepción de unidad.
     */
    public function get_proveedores(int $id): JsonResponse
    {
        return response()->json(RecepcionUnidadesService::get_proveedores($id));
    }

    /**
     * Sincronizar la lista de proveedores de una recepción de unidad.
     */
    public function set_proveedores(Request $request, int $id): JsonResponse
    {
        $request->validate([
            'proveedores' => 'required|array',
            'proveedores.*' => 'required|integer|exists:proveedor,id',
        ]);

        $authUser = $request->attributes->get('auth_user');
        if (! $authUser || empty($authUser->id_empleado)) {
            return response()->json(ApiResponse::error('No se pudo determinar el empleado logueado.'), 401);
        }

        return response()->json(RecepcionUnidadesService::set_proveedores(
            $id,
            $request->input('proveedores', []),
            (int) $authUser->id_empleado
        ));
    }

    /**
     * Listar los clientes asociados a una recepción de unidad.
     */
    public function get_clientes(int $id): JsonResponse
    {
        return response()->json(RecepcionUnidadesService::get_clientes($id));
    }

    /**
     * Sincronizar los clientes asociados a una recepción de unidad.
     */
    public function set_clientes(Request $request, int $id): JsonResponse
    {
        $request->validate([
            'clientes' => 'required|array',
            'clientes.*' => 'required|integer|exists:cliente,id',
        ]);

        $authUser = $request->attributes->get('auth_user');
        if (! $authUser || empty($authUser->id_empleado)) {
            return response()->json(ApiResponse::error('No se pudo determinar el empleado logueado.'), 401);
        }

        return response()->json(RecepcionUnidadesService::set_clientes(
            $id,
            $request->input('clientes', []),
            (int) $authUser->id_empleado
        ));
    }

    /**
     * Registrar un nuevo ingreso/recepción directa desde vigilancia.
     * Acepta `tipo_ingreso` opcional (derivado de Proveedor/Cliente/Empresa) o lo deja `null` si no se define.
     */
    public function crear_recepcion(Request $request): JsonResponse
    {
        $datos = $request->all();
        $datos['proveedores'] = self::decodificar_lista_int($request->input('proveedores'));
        $datos['clientes'] = self::decodificar_lista_int($request->input('clientes'));
        $datos['guias'] = self::decodificar_guias($request->input('guias'));
        $datos['guias_salida'] = self::decodificar_guias($request->input('guias_salida'));

        if ($request->has('ya_salio')) {
            $datos['ya_salio'] = filter_var($request->input('ya_salio'), FILTER_VALIDATE_BOOLEAN);
        }

        $validator = Validator::make($datos, array_merge([
            'id_vehiculo' => 'nullable|integer|exists:vehiculo,id',
            'id_vehiculo_carreta' => 'nullable|integer|exists:vehiculo,id',
            'id_empresa_transporte' => 'required|integer|exists:empresa_transporte,id',
            'id_tipo_vehiculo' => 'required|integer|exists:tipo_vehiculo,id',
            'id_conductor' => 'required|integer|exists:conductor,id',
            'proveedores' => 'nullable|array',
            'proveedores.*' => 'integer|exists:proveedor,id',
            'clientes' => 'nullable|array',
            'clientes.*' => 'integer|exists:cliente,id',
            'tipo_ingreso' => ['nullable', 'string', Rule::in(['Recepción de Mineral', 'Despacho de Mineral', 'Otros Servicios'])],
            'estado_ingreso' => ['nullable', 'string', Rule::in(array_column(EstadoSalida::cases(), 'value'))],
            'fecha_hora_ingreso' => 'nullable|date',
            'ya_salio' => 'nullable|boolean',
            'fecha_hora_salida' => 'nullable|date',
            'estado_salida' => ['nullable', 'string', Rule::in(array_column(EstadoSalida::cases(), 'value'))],
            'observacion_salida' => 'nullable|string',
            'observacion' => 'nullable|string',
            'evidencias' => 'nullable|array',
            'evidencias.*' => 'file',
            'id_sucursal' => 'required|integer|exists:sucursal,id',
            'id_motivo_ingreso' => 'nullable|integer|exists:motivo_ingreso,id',
        ], self::reglas_guias('guias', false), self::reglas_guias('guias_salida', false)));

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        $authUser = $request->attributes->get('auth_user');
        if (! $authUser || empty($authUser->id_empleado)) {
            return response()->json(ApiResponse::error('No se pudo determinar el empleado logueado para registrar el ingreso.'), 401);
        }

        $documentosExistentes = null;
        if ($request->filled('documentos_programacion_existentes')) {
            $decoded = json_decode($request->input('documentos_programacion_existentes'), true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                $documentosExistentes = $decoded;
            }
        }

        $yaSalio = ! empty($datos['ya_salio']);

        $data = [
            'id_empleado_registro' => (int) $authUser->id_empleado,
            'id_vehiculo' => $request->input('id_vehiculo') ? (int) $request->input('id_vehiculo') : null,
            'id_vehiculo_carreta' => $request->input('id_vehiculo_carreta') ? (int) $request->input('id_vehiculo_carreta') : null,
            'id_empresa_transporte' => (int) $request->input('id_empresa_transporte'),
            'id_tipo_vehiculo' => (int) $request->input('id_tipo_vehiculo'),
            'id_conductor' => (int) $request->input('id_conductor'),
            'proveedores' => $datos['proveedores'],
            'clientes' => $datos['clientes'],
            'guias' => $datos['guias'],
            'guias_archivos' => $request->file('guias_archivos', []),
            'guias_salida' => $datos['guias_salida'],
            'guias_salida_archivos' => $request->file('guias_salida_archivos', []),
            'tipo_ingreso' => $request->input('tipo_ingreso') ?: null,
            'estado_ingreso' => $request->input('estado_ingreso'),
            'fecha_hora_ingreso' => $request->input('fecha_hora_ingreso'),
            'ya_salio' => $yaSalio,
            'fecha_hora_salida' => $yaSalio ? $request->input('fecha_hora_salida') : null,
            'estado_salida' => $yaSalio ? $request->input('estado_salida') : null,
            'observacion_salida' => $yaSalio ? $request->input('observacion_salida') : null,
            'observacion' => $request->input('observacion'),
            'id_sucursal' => (int) $request->input('id_sucursal'),
            'id_proveedor_minero' => $request->input('id_proveedor_minero') ? (int) $request->input('id_proveedor_minero') : null,
            'guia_remitente' => $request->input('guia_remitente'),
            'guia_transportista' => $request->input('guia_transportista'),
            'guia_remitente_file' => $request->file('guia_remitente_file'),
            'guia_transportista_file' => $request->file('guia_transportista_file'),
            'documentos_programacion_existentes' => $documentosExistentes,
        ];

        $archivos = [];
        if ($request->hasFile('evidencias')) {
            $archivos = $request->file('evidencias');
            if (! is_array($archivos)) {
                $archivos = [$archivos];
            }
        }

        $visitantes = $request->input('visitantes', []);
        $archivosPorIndice = [];
        foreach ($visitantes as $index => $v) {
            $fileKey = "visitantes.{$index}.foto_documento";
            if ($request->hasFile($fileKey)) {
                $files = $request->file($fileKey);
                $archivosPorIndice[$index] = is_array($files) ? $files : [$files];
            }
        }

        $vehiculos = $request->input('vehiculos', []);
        $archivosVehiculos = [];
        foreach ($vehiculos as $vIndex => $v) {
            $fileKey = "vehiculos.{$vIndex}.archivos";
            if ($request->hasFile($fileKey)) {
                $files = $request->file($fileKey);
                $archivosVehiculos[$vIndex] = is_array($files) ? $files : [$files];
            }
        }

        $visitaData = [
            'id_motivo_ingreso' => $request->input('id_motivo_ingreso'),
            'observacion' => $request->input('observacion'),
            'visitantes' => $visitantes,
            'archivosPorIndice' => $archivosPorIndice,
            'vehiculos' => $vehiculos,
            'archivosVehiculos' => $archivosVehiculos,
        ];

        return response()->json(RecepcionUnidadesService::crear_recepcion($data, $archivos, $visitaData));
    }

    /**
     * Registrar la salida de la unidad (estado, observación y guías de salida).
     */
    public function registrar_salida(Request $request, int $id): JsonResponse
    {
        $datos = $request->all();
        $datos['guias_salida'] = self::decodificar_guias($request->input('guias_salida'));

        $validator = Validator::make($datos, array_merge([
            'estado_salida' => ['required', 'string', Rule::in(array_column(EstadoSalida::cases(), 'value'))],
            'observacion_salida' => 'nullable|string',
        ], self::reglas_guias('guias_salida', false)));

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        $authUser = $request->attributes->get('auth_user');
        if (! $authUser || empty($authUser->id_empleado)) {
            return response()->json(ApiResponse::error('No se pudo determinar el empleado logueado.'), 401);
        }

        $evidencias = [];
        if ($request->hasFile('evidencias')) {
            $files = $request->file('evidencias');
            $evidencias = is_array($files) ? $files : [$files];
        } elseif ($request->hasFile('evidencias_salida')) {
            $files = $request->file('evidencias_salida');
            $evidencias = is_array($files) ? $files : [$files];
        }

        $result = RecepcionUnidadesService::registrar_salida(
            $id,
            $request->input('estado_salida'),
            $request->input('observacion_salida'),
            $evidencias,
            (int) $authUser->id_empleado,
            $datos['guias_salida'],
            $request->file('guias_archivos', [])
        );

        return response()->json($result);
    }

    /**
     * Editar campos de una recepción de unidad mientras no se haya pesado en balanza.
     */
    public function actualizar_campos(Request $request, int $id): JsonResponse
    {
        $request->validate([
            'campos' => 'required|array',
            'campos.id_vehiculo' => 'nullable|integer',
            'campos.id_tipo_vehiculo' => 'nullable|integer',
            'campos.id_vehiculo_carreta' => 'nullable|integer',
            'campos.id_empresa_transporte' => 'nullable|integer',
            'campos.id_conductor' => 'nullable|integer',
            'campos.observacion' => 'nullable|string',
            'campos.observacion_salida' => 'nullable|string',
            'campos.estado_ingreso' => ['nullable', 'string', Rule::in(array_column(EstadoSalida::cases(), 'value'))],
            'campos.estado_salida' => ['nullable', 'string', Rule::in(array_column(EstadoSalida::cases(), 'value'))],
            'campos.fecha_hora_ingreso' => 'nullable|date',
            'campos.fecha_hora_salida' => 'nullable|date',
            'campos.proveedores' => 'nullable|array',
            'campos.proveedores.*' => 'integer|exists:proveedor,id',
            'campos.clientes' => 'nullable|array',
            'campos.clientes.*' => 'integer|exists:cliente,id',
            'motivo' => 'nullable|string|max:255',
        ]);

        $authUser = $request->attributes->get('auth_user');
        if (! $authUser || empty($authUser->id_empleado)) {
            return response()->json(ApiResponse::error('No se pudo determinar el empleado logueado.'), 401);
        }

        $campos = $request->input('campos', []);
        if (! is_array($campos)) {
            $campos = [];
        }

        return response()->json(RecepcionUnidadesService::actualizar_campos(
            $id,
            $campos,
            (int) $authUser->id_empleado,
            $request->input('motivo')
        ));
    }

    /**
     * Listar los lotes asociados a una recepción de unidad.
     */
    public function get_lotes(int $id): JsonResponse
    {
        return response()->json(RecepcionUnidadesService::get_lotes($id));
    }

    /**
     * Generar un nuevo lote para la recepción de unidad indicada.
     */
    public function crear_lote(int $id): JsonResponse
    {
        $authUser = request()->attributes->get('auth_user');
        if (! $authUser || empty($authUser->id_empleado)) {
            return response()->json(ApiResponse::error('No se pudo determinar el empleado logueado para generar el lote.'), 401);
        }

        return response()->json(RecepcionUnidadesService::crear_lote($id, (int) $authUser->id_empleado));
    }

    /**
     * Eliminar un lote generado.
     */
    public function eliminar_lote(int $lote): JsonResponse
    {
        return response()->json(RecepcionUnidadesService::eliminar_lote($lote));
    }

    /**
     * Reglas de validación compartidas para arrays de guías unificadas.
     *
     * @return array<string, mixed>
     */
    private static function reglas_guias(string $campo, bool $requerido = true): array
    {
        return [
            $campo => $requerido ? 'required|array' : 'nullable|array',
            "{$campo}.*" => 'required|array',
            "{$campo}.*.id" => 'nullable|integer|min:1',
            "{$campo}.*.emisor" => ['nullable', 'string', Rule::in(RecepcionUnidadesData::EMISORES_VALIDOS)],
            "{$campo}.*.id_empresa_emisora" => 'nullable|integer|min:1',
            "{$campo}.*.id_cliente_emisor" => 'nullable|integer|min:1',
            "{$campo}.*.id_proveedor_emisor" => 'nullable|integer|min:1',
            "{$campo}.*.id_proveedor" => 'nullable|integer|min:0',
            "{$campo}.*.es_interno" => 'nullable|boolean',
            "{$campo}.*.guia_remitente" => 'nullable|string|max:20',
            "{$campo}.*.guia_transportista" => 'nullable|string|max:20',
            "{$campo}.*.guia_remitente_archivo" => 'nullable|array',
            "{$campo}.*.guia_remitente_archivo.url" => 'nullable|string|max:255',
            "{$campo}.*.guia_remitente_archivo.path_relativo" => 'nullable|string|max:255',
            "{$campo}.*.guia_remitente_archivo.nombre_original" => 'nullable|string|max:255',
            "{$campo}.*.guia_remitente_archivo.extension" => 'nullable|string|max:20',
            "{$campo}.*.guia_transportista_archivo" => 'nullable|array',
            "{$campo}.*.guia_transportista_archivo.url" => 'nullable|string|max:255',
            "{$campo}.*.guia_transportista_archivo.path_relativo" => 'nullable|string|max:255',
            "{$campo}.*.guia_transportista_archivo.nombre_original" => 'nullable|string|max:255',
            "{$campo}.*.guia_transportista_archivo.extension" => 'nullable|string|max:20',
            'guias_archivos' => 'nullable|array',
        ];
    }

    /**
     * @return array<int, int>
     */
    private static function decodificar_lista_int(mixed $valor): array
    {
        if (is_string($valor)) {
            $decoded = json_decode($valor, true);
            $valor = is_array($decoded) ? $decoded : [];
        }

        if (! is_array($valor)) {
            return [];
        }

        $ids = [];
        foreach ($valor as $item) {
            $id = (int) $item;
            if ($id > 0 && ! in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * @return array<int, mixed>
     */
    private static function decodificar_guias(mixed $valor): array
    {
        if (is_string($valor)) {
            $decoded = json_decode($valor, true);
            $valor = is_array($decoded) ? $decoded : [];
        }

        if (! is_array($valor)) {
            return [];
        }

        return array_values($valor);
    }
}
