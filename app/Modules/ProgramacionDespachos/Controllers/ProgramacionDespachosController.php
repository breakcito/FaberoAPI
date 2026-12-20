<?php

namespace App\Modules\ProgramacionDespachos\Controllers;

use App\Modules\ProgramacionDespachos\Services\ProgramacionDespachosService;
use App\Shared\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Validator;

class ProgramacionDespachosController extends Controller
{
    /**
     * Listar despachos (filtros: id_cliente, id_empresa, fecha_inicio, fecha_fin).
     */
    public function get_despachos(Request $request): JsonResponse
    {
        $idCliente = $request->query('id_cliente') ? (int) $request->query('id_cliente') : null;
        $idEmpresa = $request->query('id_empresa') ? (int) $request->query('id_empresa') : null;
        $fechaInicio = $request->query('fecha_inicio') ?: null;
        $fechaFin = $request->query('fecha_fin') ?: null;

        return response()->json(
            ProgramacionDespachosService::get_despachos($idCliente, $idEmpresa, $fechaInicio, $fechaFin)
        );
    }

    /**
     * Items (lotes completos y blendings confirmados completos) disponibles para despachar.
     */
    public function get_items_disponibles(Request $request): JsonResponse
    {
        $idEmpresa = $request->query('id_empresa') ? (int) $request->query('id_empresa') : null;

        return response()->json(ProgramacionDespachosService::get_items_disponibles($idEmpresa));
    }

    /**
     * Detalle completo de un despacho.
     */
    public function get_despacho(Request $request, int $id): JsonResponse
    {
        $resultado = ProgramacionDespachosService::get_despacho($id);

        return response()->json($resultado, ($resultado['success'] ?? false) ? 200 : 404);
    }

    /**
     * Registrar un nuevo despacho con sus detalles (lotes / blendings completos).
     */
    public function crear_despacho(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'id_cliente' => 'required|integer|exists:cliente,id',
            'id_punto_destino' => 'nullable|integer|exists:punto_guia,id',
            'id_empresa' => 'required|integer',
            'detalles' => 'required|array|min:1',
            'detalles.*.id_lote_mineral' => 'nullable|integer',
            'detalles.*.id_blending' => 'nullable|integer',
            'detalles.*.peso_tomado' => 'required|numeric|gt:0',
            'detalles.*.codigo_preliminar' => 'nullable|string|max:20',
        ]);

        if ($validator->fails()) {
            return response()->json(ApiResponse::error($validator->errors()->first(), $validator->errors()->toArray()), 400);
        }

        $authUser = $request->attributes->get('auth_user');
        if (! $authUser || empty($authUser->id_empleado)) {
            return response()->json(ApiResponse::error('No se pudo determinar el empleado logueado.'), 401);
        }

        $resultado = ProgramacionDespachosService::crear_despacho(
            $validator->validated(),
            (int) $authUser->id_empleado,
        );

        return response()->json($resultado, ($resultado['success'] ?? false) ? 200 : 400);
    }

    /**
     * Anular un despacho (solo si todas las unidades están en "En Espera").
     */
    public function anular_despacho(Request $request, int $id): JsonResponse
    {
        $authUser = $request->attributes->get('auth_user');
        if (! $authUser || empty($authUser->id_empleado)) {
            return response()->json(ApiResponse::error('No se pudo determinar el empleado logueado.'), 401);
        }

        $resultado = ProgramacionDespachosService::anular_despacho($id, (int) $authUser->id_empleado);

        return response()->json($resultado, ($resultado['success'] ?? false) ? 200 : 400);
    }

    /**
     * Finalizar un despacho (`esta_finalizado = 1`, `id_empleado_fin`, `fecha_hora_fin`).
     */
    public function finalizar_despacho(Request $request, int $id): JsonResponse
    {
        $authUser = $request->attributes->get('auth_user');
        if (! $authUser || empty($authUser->id_empleado)) {
            return response()->json(ApiResponse::error('No se pudo determinar el empleado logueado.'), 401);
        }

        $resultado = ProgramacionDespachosService::finalizar_despacho($id, (int) $authUser->id_empleado);

        return response()->json($resultado, ($resultado['success'] ?? false) ? 200 : 400);
    }

    /**
     * Crear una programación/unidad de despacho (`recepcion_unidad`).
     */
    public function crear_distribucion(Request $request, int $id): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'id_sucursal' => 'nullable|integer',
            'id_empresa_transporte' => 'required|integer',
            'id_vehiculo' => 'required|integer',
            'id_vehiculo_carreta' => 'nullable|integer',
            'id_tipo_vehiculo' => 'required|integer',
            'id_conductor' => 'required|integer',
            'fecha_estimada_llegada' => 'nullable|date',
            'detalles' => 'nullable|array',
            'detalles.*.id_despacho_detalle' => 'required_with:detalles|integer',
            'detalles.*.peso_tomado' => 'required_with:detalles|numeric|gt:0',
        ]);

        if ($validator->fails()) {
            return response()->json(ApiResponse::error($validator->errors()->first(), $validator->errors()->toArray()), 400);
        }

        $authUser = $request->attributes->get('auth_user');
        if (! $authUser || empty($authUser->id_empleado)) {
            return response()->json(ApiResponse::error('No se pudo determinar el empleado logueado.'), 401);
        }

        $resultado = ProgramacionDespachosService::crear_distribucion(
            $id,
            $validator->validated(),
            (int) $authUser->id_empleado
        );

        return response()->json($resultado, ($resultado['success'] ?? false) ? 200 : 400);
    }

    /**
     * Agregar un detalle (carga) a una unidad de despacho (`recepcion_unidad`).
     */
    public function agregar_detalle_distribucion(Request $request, int $id): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'id_despacho_detalle' => 'required|integer',
            'peso_tomado' => 'required|numeric|gt:0',
        ]);

        if ($validator->fails()) {
            return response()->json(ApiResponse::error($validator->errors()->first(), $validator->errors()->toArray()), 400);
        }

        $authUser = $request->attributes->get('auth_user');
        if (! $authUser || empty($authUser->id_empleado)) {
            return response()->json(ApiResponse::error('No se pudo determinar el empleado logueado.'), 401);
        }

        $resultado = ProgramacionDespachosService::agregar_detalle_distribucion(
            $id,
            $validator->validated(),
            (int) $authUser->id_empleado
        );

        return response()->json($resultado, ($resultado['success'] ?? false) ? 200 : 422);
    }

    /**
     * Listar los despacho_detalle aún NO asignados a esta unidad de despacho.
     */
    public function get_lotes_disponibles_para_distribucion(Request $request, int $id): JsonResponse
    {
        return response()->json(
            ApiResponse::success(
                ProgramacionDespachosService::get_lotes_disponibles_para_distribucion($id)
            )
        );
    }

    /**
     * Confirmar una unidad de despacho (En Espera → En Planta).
     */
    public function confirmar_distribucion(Request $request, int $id): JsonResponse
    {
        $authUser = $request->attributes->get('auth_user');
        if (! $authUser || empty($authUser->id_empleado)) {
            return response()->json(ApiResponse::error('No se pudo determinar el empleado logueado.'), 401);
        }

        $resultado = ProgramacionDespachosService::confirmar_distribucion($id, (int) $authUser->id_empleado);

        return response()->json($resultado, ($resultado['success'] ?? false) ? 200 : 400);
    }

    /**
     * Registrar salida de planta (En Planta → Salió de Planta).
     */
    public function registrar_salida(Request $request, int $id): JsonResponse
    {
        $authUser = $request->attributes->get('auth_user');
        if (! $authUser || empty($authUser->id_empleado)) {
            return response()->json(ApiResponse::error('No se pudo determinar el empleado logueado.'), 401);
        }

        $observacion = $request->input('observacion');
        $observacion = is_string($observacion) && $observacion !== '' ? $observacion : null;

        $resultado = ProgramacionDespachosService::registrar_salida($id, (int) $authUser->id_empleado, $observacion);

        return response()->json($resultado, ($resultado['success'] ?? false) ? 200 : 400);
    }

    /**
     * Registrar llegada al cliente (Salió de Planta → Llegó al Cliente).
     */
    public function registrar_llegada(Request $request, int $id): JsonResponse
    {
        $authUser = $request->attributes->get('auth_user');
        if (! $authUser || empty($authUser->id_empleado)) {
            return response()->json(ApiResponse::error('No se pudo determinar el empleado logueado.'), 401);
        }

        $resultado = ProgramacionDespachosService::registrar_llegada($id, (int) $authUser->id_empleado);

        return response()->json($resultado, ($resultado['success'] ?? false) ? 200 : 400);
    }

    /**
     * Registrar pesaje (tara/bruto/neto) de un detalle de `distribucion_detalle`.
     */
    public function pesar_distribucion_detalle(Request $request, int $id, int $idDetalle): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'peso_tara' => 'nullable|numeric|gt:0',
            'peso_bruto' => 'nullable|numeric|gt:0',
            'confirmar_tara' => 'nullable|boolean',
            'confirmar_bruto' => 'nullable|boolean',
            'observaciones' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json(ApiResponse::error($validator->errors()->first(), $validator->errors()->toArray()), 400);
        }

        $authUser = $request->attributes->get('auth_user');
        if (! $authUser || empty($authUser->id_empleado)) {
            return response()->json(ApiResponse::error('No se pudo determinar el empleado logueado.'), 401);
        }

        $validated = $validator->validated();
        $payload = [];
        foreach (['peso_tara', 'peso_bruto', 'confirmar_tara', 'confirmar_bruto', 'observaciones'] as $key) {
            if (array_key_exists($key, $validated)) {
                $payload[$key] = $validated[$key];
            }
        }

        $resultado = ProgramacionDespachosService::pesar_distribucion_detalle(
            $id,
            $idDetalle,
            $payload,
            (int) $authUser->id_empleado
        );

        return response()->json($resultado, ($resultado['success'] ?? false) ? 200 : 400);
    }

    /**
     * Persistir los datos reportados por el cliente.
     */
    public function actualizar_datos_cliente(Request $request, int $id): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'fecha_llegada_cliente' => 'required|date_format:Y-m-d',
            'detalles' => 'present|array',
            'detalles.*.id_detalle' => 'required|integer',
            'detalles.*.peso_neto_cliente' => 'nullable|numeric|min:0',
            'detalles.*.codigo_cliente' => 'nullable|string|max:50',
            'detalles.*.ley_oro_cliente' => 'nullable|numeric|min:0',
            'detalles.*.ley_plata_cliente' => 'nullable|numeric|min:0',
            'detalles.*.ley_humedad_cliente' => 'nullable|numeric|min:0|max:100',
        ]);

        if ($validator->fails()) {
            return response()->json(ApiResponse::error($validator->errors()->first(), $validator->errors()->toArray()), 400);
        }

        $authUser = $request->attributes->get('auth_user');
        if (! $authUser || empty($authUser->id_empleado)) {
            return response()->json(ApiResponse::error('No se pudo determinar el empleado logueado.'), 401);
        }

        $resultado = ProgramacionDespachosService::actualizar_datos_cliente(
            $id,
            $validator->validated(),
            (int) $authUser->id_empleado,
        );

        return response()->json($resultado, ($resultado['success'] ?? false) ? 200 : 400);
    }

    /**
     * Actualizar ley final (Oro o Plata) y su estado de confirmación.
     */
    public function actualizar_ley_final(Request $request, int $idDetalle): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'elemento' => 'required|string|in:oro,plata,Oro,Plata',
            'ley_final' => 'required|numeric|min:0',
            'confirmada' => 'required|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json(
                ApiResponse::error('Datos inválidos.', $validator->errors()->toArray()),
                422
            );
        }

        $elemento = ucfirst(strtolower((string) $request->input('elemento')));
        $leyFinal = (float) $request->input('ley_final');
        $confirmada = (bool) $request->input('confirmada');

        $result = ProgramacionDespachosService::actualizar_ley_final($idDetalle, $elemento, $leyFinal, $confirmada);

        return response()->json($result, ($result['success'] ?? false) ? 200 : 422);
    }

    public function actualizar_observaciones(Request $request, int $id, int $idDetalle): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'observaciones' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json(ApiResponse::error($validator->errors()->first(), $validator->errors()->toArray()), 400);
        }

        $resultado = ProgramacionDespachosService::actualizar_observaciones_detalle(
            $id,
            $idDetalle,
            $request->input('observaciones')
        );

        return response()->json($resultado, ($resultado['success'] ?? false) ? 200 : 400);
    }
}
