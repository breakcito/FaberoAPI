<?php

namespace App\Modules\ProgramarRecepcion\Controllers;

use App\Modules\ProgramarRecepcion\Data\ProgramarRecepcionData;
use App\Modules\ProgramarRecepcion\Services\ProgramarRecepcionService;
use App\Shared\Enums\_Generic\EstadoSalida;
use App\Shared\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class ProgramarRecepcionController extends Controller
{
    public function get_programaciones(Request $request): JsonResponse
    {
        $estadoConfirmacion = $request->query('estado_confirmacion');
        $soloPendientes = null;
        if ($request->has('solo_pendientes')) {
            $soloPendientes = filter_var($request->query('solo_pendientes'), FILTER_VALIDATE_BOOLEAN);
        }

        $filtros = [
            'estado_confirmacion' => $estadoConfirmacion,
            'solo_pendientes' => $soloPendientes,
            'fecha_inicio' => $request->query('fecha_inicio'),
            'fecha_fin' => $request->query('fecha_fin'),
        ];

        return response()->json(ProgramarRecepcionService::get_programaciones($filtros));
    }

    public function get_programacion(int $id): JsonResponse
    {
        return response()->json(ProgramarRecepcionService::get_programacion($id));
    }

    public function get_despachos_activos(): JsonResponse
    {
        return response()->json(ProgramarRecepcionService::get_despachos_activos());
    }

    public function get_clientes(): JsonResponse
    {
        return response()->json(ProgramarRecepcionService::get_clientes());
    }

    public function get_puntos_origen_proveedor(int $id): JsonResponse
    {
        return response()->json(ProgramarRecepcionService::get_puntos_origen_proveedor($id));
    }

    public function get_puntos_destino_cliente(int $id): JsonResponse
    {
        return response()->json(ProgramarRecepcionService::get_puntos_destino_cliente($id));
    }

    public function get_concesiones_proveedor(int $id): JsonResponse
    {
        return response()->json(ProgramarRecepcionService::get_concesiones_proveedor($id));
    }

    public function crear_programacion(Request $request): JsonResponse
    {
        $authUser = $request->attributes->get('auth_user');
        if (! $authUser || empty($authUser->id_empleado)) {
            return response()->json(ApiResponse::error('No se pudo determinar el empleado logueado para autorizar la programación.'), 401);
        }

        $data = $this->contrato_creacion($request);

        $validator = Validator::make($data, self::reglas_contrato());
        if ($validator->fails()) {
            return response()->json(ApiResponse::error($validator->errors()->first()), 400);
        }

        $data['id_empleado_autoriza'] = (int) $authUser->id_empleado;

        return response()->json(ProgramarRecepcionService::crear_programacion($data));
    }

    public function actualizar_programacion(Request $request, int $id): JsonResponse
    {
        $authUser = $request->attributes->get('auth_user');
        if (! $authUser || empty($authUser->id_empleado)) {
            return response()->json(ApiResponse::error('No se pudo determinar el empleado logueado para registrar la edición.'), 401);
        }

        $data = $this->contrato_creacion($request);

        $validator = Validator::make($data, self::reglas_contrato());
        if ($validator->fails()) {
            return response()->json(ApiResponse::error($validator->errors()->first()), 400);
        }

        return response()->json(ProgramarRecepcionService::actualizar_programacion(
            $id,
            $data,
            (int) $authUser->id_empleado,
        ));
    }

    public function confirmar_programacion(Request $request, int $id): JsonResponse
    {
        $authUser = $request->attributes->get('auth_user');
        if (! $authUser || empty($authUser->id_empleado)) {
            return response()->json(ApiResponse::error('No se pudo determinar el empleado logueado para confirmar la programación.'), 401);
        }

        $request->validate([
            'observacion' => 'nullable|string',
            'estado_ingreso' => ['nullable', 'string', Rule::in(array_column(EstadoSalida::cases(), 'value'))],
            'tipo_ingreso' => ['nullable', 'string', Rule::in(['Recepción de Mineral', 'Despacho de Mineral', 'Otros Servicios'])],
            'evidencias' => 'nullable|array',
            'evidencias.*' => 'file',
        ]);

        $overrides = [];
        if ($request->input('id_vehiculo')) {
            $overrides['id_vehiculo'] = (int) $request->input('id_vehiculo');
        }
        if ($request->input('id_tipo_vehiculo')) {
            $overrides['id_tipo_vehiculo'] = (int) $request->input('id_tipo_vehiculo');
        }
        if ($request->input('id_sucursal')) {
            $overrides['id_sucursal'] = (int) $request->input('id_sucursal');
        }
        if ($request->input('id_conductor')) {
            $overrides['id_conductor'] = (int) $request->input('id_conductor');
        }
        if ($request->input('id_empresa_transporte')) {
            $overrides['id_empresa_transporte'] = (int) $request->input('id_empresa_transporte');
        }
        if ($request->filled('id_vehiculo_carreta')) {
            $overrides['id_vehiculo_carreta'] = (int) $request->input('id_vehiculo_carreta');
        }
        if ($request->filled('estado_ingreso')) {
            $overrides['estado_ingreso'] = (string) $request->input('estado_ingreso');
        }
        if ($request->filled('tipo_ingreso')) {
            $overrides['tipo_ingreso'] = (string) $request->input('tipo_ingreso');
        }

        $observacion = $request->input('observacion');
        $archivos = [];
        if ($request->hasFile('evidencias')) {
            $archivos = $request->file('evidencias');
            if (! is_array($archivos)) {
                $archivos = [$archivos];
            }
        }

        $proveedores = $request->has('proveedores')
            ? self::decodificar_lista_int($request->input('proveedores'))
            : null;
        $clientes = $request->has('clientes')
            ? self::decodificar_lista_int($request->input('clientes'))
            : null;

        $guias = $request->has('guias') ? self::decodificar_guias($request->input('guias')) : null;
        $guiasArchivos = $request->file('guias_archivos', []);
        if (! is_array($guiasArchivos)) {
            $guiasArchivos = [];
        }

        $guiasSalida = $request->has('guias_salida') ? self::decodificar_guias($request->input('guias_salida')) : null;
        $guiasSalidaArchivos = $request->file('guias_salida_archivos', []);
        if (! is_array($guiasSalidaArchivos)) {
            $guiasSalidaArchivos = [];
        }

        return response()->json(ProgramarRecepcionService::confirmar_programacion(
            $id,
            (int) $authUser->id_empleado,
            $overrides,
            $observacion,
            $archivos,
            $guias,
            $guiasArchivos,
            $proveedores,
            $clientes,
            $guiasSalida,
            $guiasSalidaArchivos,
        ));
    }

    public function actualizar_observacion_evidencias(Request $request, int $id): JsonResponse
    {
        $authUser = $request->attributes->get('auth_user');
        if (! $authUser || empty($authUser->id_empleado)) {
            return response()->json(ApiResponse::error('No se pudo determinar el empleado logueado para registrar los cambios.'), 401);
        }

        $request->validate([
            'observacion' => 'nullable|string',
            'observacion_salida' => 'nullable|string',
            'evidencias_existentes' => 'nullable|string',
            'evidencias' => 'nullable|array',
            'evidencias.*' => 'file',
            'motivo' => 'nullable|string|max:500',
        ]);

        $evidenciasExistentes = [];
        if ($request->filled('evidencias_existentes')) {
            $decoded = json_decode($request->input('evidencias_existentes'), true);
            if (json_last_error() !== JSON_ERROR_NONE || ! is_array($decoded)) {
                return response()->json(ApiResponse::error('El campo evidencias_existentes no es un JSON válido.'), 422);
            }
            $evidenciasExistentes = $decoded;
        }

        $archivosNuevos = [];
        if ($request->hasFile('evidencias')) {
            $archivosNuevos = $request->file('evidencias');
            if (! is_array($archivosNuevos)) {
                $archivosNuevos = [$archivosNuevos];
            }
        }

        return response()->json(ProgramarRecepcionService::actualizar_observacion_evidencias(
            $id,
            $request->input('observacion'),
            $request->input('observacion_salida'),
            $evidenciasExistentes,
            $archivosNuevos,
            (int) $authUser->id_empleado,
            $request->input('motivo'),
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private static function reglas_contrato(): array
    {
        return [
            'id_empresa_transporte' => 'required|integer|exists:empresa_transporte,id',
            'id_vehiculo' => 'nullable|integer|exists:vehiculo,id',
            'id_tipo_vehiculo' => 'nullable|integer|exists:tipo_vehiculo,id',
            'id_conductor' => 'nullable|integer|exists:conductor,id',
            'id_sucursal' => 'nullable|integer|exists:sucursal,id',
            'id_vehiculo_carreta' => 'nullable|integer|exists:vehiculo,id',
            'fecha_estimada_llegada' => 'nullable|date',
            'observacion' => 'nullable|string',
            'tipo_ingreso' => [
                'nullable',
                'string',
                Rule::in([
                    ProgramarRecepcionData::TIPO_RECEPCION_MINERAL,
                    ProgramarRecepcionData::TIPO_DESPACHO_MINERAL,
                    ProgramarRecepcionData::TIPO_OTROS_SERVICIOS,
                ]),
            ],
            'id_despacho' => [
                'nullable',
                'integer',
                'exists:despacho,id',
                'required_if:tipo_ingreso,'.ProgramarRecepcionData::TIPO_DESPACHO_MINERAL,
            ],
            'proveedores' => 'nullable|array',
            'proveedores.*' => 'integer|exists:proveedor,id',
            'clientes' => 'nullable|array',
            'clientes.*' => 'integer|exists:cliente,id',
            'guias' => 'nullable|array',
            'guias.*.id' => 'nullable|integer',
            'guias.*.momento' => ['nullable', 'string', Rule::in(['Entrada', 'Salida'])],
            'guias.*.id_proveedor' => 'nullable|integer|exists:proveedor,id',
            'guias.*.id_proveedor_emisor' => 'nullable|integer|exists:proveedor,id',
            'guias.*.id_cliente' => 'nullable|integer|exists:cliente,id',
            'guias.*.id_cliente_emisor' => 'nullable|integer|exists:cliente,id',
            'guias.*.id_punto_origen' => 'nullable|integer|exists:punto_guia,id',
            'guias.*.id_punto_destino' => 'nullable|integer|exists:punto_guia,id',
            'guias.*.id_concesion' => 'nullable|integer|exists:concesion,id',
            'guias.*.peso_guia_remision' => 'nullable|numeric|min:0',
            'guias.*.fecha_emision' => 'nullable|date',
            'guias.*.fecha_inicio_traslado' => 'nullable|date',
            'guias.*.guia_remitente' => 'nullable|string|max:20',
            'guias.*.guia_transportista' => 'nullable|string|max:20',
            'guias.*.guia_remitente_archivo' => 'nullable|array',
            'guias.*.guia_remitente_archivo.url' => 'nullable|string|max:255',
            'guias.*.guia_remitente_archivo.path_relativo' => 'nullable|string|max:255',
            'guias.*.guia_remitente_archivo.nombre_original' => 'nullable|string|max:255',
            'guias.*.guia_remitente_archivo.extension' => 'nullable|string|max:20',
            'guias.*.guia_transportista_archivo' => 'nullable|array',
            'guias.*.guia_transportista_archivo.url' => 'nullable|string|max:255',
            'guias.*.guia_transportista_archivo.path_relativo' => 'nullable|string|max:255',
            'guias.*.guia_transportista_archivo.nombre_original' => 'nullable|string|max:255',
            'guias.*.guia_transportista_archivo.extension' => 'nullable|string|max:20',
            'guias.*.documentos' => 'nullable|array',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function contrato_creacion(Request $request): array
    {
        $data = $request->all();

        if (isset($data['tipo_ingreso']) && $data['tipo_ingreso'] === '') {
            $data['tipo_ingreso'] = null;
        }
        if (isset($data['id_despacho']) && $data['id_despacho'] === '') {
            $data['id_despacho'] = null;
        }

        $data['proveedores'] = self::decodificar_lista_int($request->input('proveedores'));
        $data['clientes'] = self::decodificar_lista_int($request->input('clientes'));
        $data['guias'] = self::decodificar_guias($request->input('guias'));
        $data['guias_archivos'] = $request->file('guias_archivos', []);

        return $data;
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
