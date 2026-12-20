<?php

namespace App\Modules\ValorizacionCompra\Controllers;

use App\Modules\ValorizacionCompra\Services\ValorizacionCompraService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

class ValorizacionCompraController extends Controller
{
    /**
     * Listar valorizaciones de compra con filtro opcional por proveedor
     */
    public function listar_valorizaciones(Request $request): JsonResponse
    {
        $idProveedor = $request->query('id_proveedor') ? (int) $request->query('id_proveedor') : null;
        $res = ValorizacionCompraService::listar_valorizaciones($idProveedor);

        return response()->json($res);
    }

    /**
     * Obtener una valorización por su ID
     */
    public function obtener_valorizacion(int $id): JsonResponse
    {
        $res = ValorizacionCompraService::obtener_valorizacion($id);
        $status = ($res['success'] ?? false) ? 200 : 404;

        return response()->json($res, $status);
    }

    /**
     * Registrar una nueva valorización en estado Pendiente
     */
    public function crear_valorizacion(Request $request): JsonResponse
    {
        if ($request->has('detalles') && is_string($request->input('detalles'))) {
            $decoded = json_decode($request->input('detalles'), true);
            if (is_array($decoded)) {
                $request->merge(['detalles' => $decoded]);
            }
        }

        if ($request->has('anticipos') && is_string($request->input('anticipos'))) {
            $decoded = json_decode($request->input('anticipos'), true);
            if (is_array($decoded)) {
                $request->merge(['anticipos' => $decoded]);
            }
        }

        $request->validate([
            'id_proveedor_minero' => 'required|integer|exists:proveedor,id',
            'id_contacto_proveedor' => 'nullable|integer|exists:contacto_proveedor,id',
            'id_concesion' => 'required|integer|exists:concesion,id',
            'id_cuenta_bancaria' => 'nullable|integer|exists:cuenta_bancaria_proveedor,id',
            'id_cuenta_detraccion' => 'nullable|integer|exists:cuenta_bancaria_proveedor,id',
            'tipo_pago' => 'nullable|string|in:transferencia,anticipo,mixto',
            'porcentaje_igv' => 'nullable|numeric|min:0',
            'porcentaje_detraccion' => 'nullable|numeric|min:0',
            'detalles' => 'required|array|min:1|max:20',
            'detalles.*.id_lote_mineral' => 'required|integer|exists:lote_mineral,id',
            'detalles.*.id_grupo_analisis' => 'required|integer|exists:grupo_analisis,id',
            'detalles.*.elemento_quimico' => 'required|string|in:Oro,Plata',
            'detalles.*.id_condicion_comercial' => 'nullable|integer',
            'detalles.*.id_valor_elemento_quimico' => 'nullable|integer',
            'detalles.*.ley' => 'nullable|numeric|min:0',
            'detalles.*.inter' => 'required|numeric|min:0',
            'detalles.*.des_inter' => 'required|numeric|min:0',
            'detalles.*.recuperacion' => 'required|numeric|min:0|max:100',
            'detalles.*.maquila' => 'required|numeric|min:0',
            'detalles.*.consumo' => 'required|numeric|min:0',
            'detalles.*.factor' => 'nullable|numeric|min:0',
            'detalles.*.monto_penalidad' => 'nullable|numeric|min:0',
            'detalles.*.monto_flete' => 'nullable|numeric|min:0',
            'detalles.*.fecha_documento' => 'nullable|date',
            'anticipos' => 'nullable|array',
            'anticipos.*.id_anticipo_proveedor' => 'required|integer|exists:anticipo_proveedor,id',
            'anticipos.*.monto_retirado' => 'required|numeric|gt:0',
            'evidencias' => 'nullable|array',
            'evidencias.*' => 'file',
            'fecha_hora_valorizacion' => 'required|date',
        ]);

        $authUser = $request->attributes->get('auth_user');
        $idEmpleado = $authUser ? ($authUser->id_empleado ?? $authUser->id_usuario) : 1;

        $payload = [
            'id_proveedor_minero' => (int) $request->input('id_proveedor_minero'),
            'id_contacto_proveedor' => $request->input('id_contacto_proveedor') ? (int) $request->input('id_contacto_proveedor') : null,
            'id_concesion' => (int) $request->input('id_concesion'),
            'id_cuenta_bancaria' => $request->input('id_cuenta_bancaria') ? (int) $request->input('id_cuenta_bancaria') : null,
            'id_cuenta_detraccion' => $request->input('id_cuenta_detraccion') ? (int) $request->input('id_cuenta_detraccion') : null,
            'id_empleado_registro' => (int) $idEmpleado,
            'tipo_pago' => $request->input('tipo_pago') ?? 'transferencia',
            'porcentaje_igv' => $request->input('porcentaje_igv'),
            'porcentaje_detraccion' => $request->input('porcentaje_detraccion'),
            'detalles' => $request->input('detalles'),
            'anticipos' => $request->input('anticipos', []),
            'fecha_hora_valorizacion' => $request->input('fecha_hora_valorizacion') ?: null,
        ];

        $archivos = [];
        if ($request->hasFile('evidencias')) {
            $archivos = $request->file('evidencias');
            if (! is_array($archivos)) {
                $archivos = [$archivos];
            }
        }

        $res = ValorizacionCompraService::crear_valorizacion($payload, $archivos);
        $status = ($res['success'] ?? false) ? 201 : 400;

        return response()->json($res, $status);
    }

    /**
     * Clonar una propuesta creando la siguiente versión dentro del mismo grupo
     */
    public function clonar_valorizacion(Request $request, int $id): JsonResponse
    {
        $authUser = $request->attributes->get('auth_user');
        $idEmpleado = $authUser ? ($authUser->id_empleado ?? $authUser->id_usuario) : 1;

        $res = ValorizacionCompraService::clonar_valorizacion($id, (int) $idEmpleado);
        $status = ($res['success'] ?? false) ? 201 : 400;

        return response()->json($res, $status);
    }

    /**
     * Editar una valorización existente en estado Propuesta
     */
    public function editar_valorizacion(Request $request, int $id): JsonResponse
    {
        if ($request->has('detalles') && is_string($request->input('detalles'))) {
            $decoded = json_decode($request->input('detalles'), true);
            if (is_array($decoded)) {
                $request->merge(['detalles' => $decoded]);
            }
        }

        if ($request->has('anticipos') && is_string($request->input('anticipos'))) {
            $decoded = json_decode($request->input('anticipos'), true);
            if (is_array($decoded)) {
                $request->merge(['anticipos' => $decoded]);
            }
        }

        $request->validate([
            'id_contacto_proveedor' => 'nullable|integer|exists:contacto_proveedor,id',
            'id_concesion' => 'required|integer|exists:concesion,id',
            'id_cuenta_bancaria' => 'nullable|integer|exists:cuenta_bancaria_proveedor,id',
            'id_cuenta_detraccion' => 'nullable|integer|exists:cuenta_bancaria_proveedor,id',
            'tipo_pago' => 'nullable|string|in:transferencia,anticipo,mixto',
            'porcentaje_igv' => 'nullable|numeric|min:0',
            'porcentaje_detraccion' => 'nullable|numeric|min:0',
            'detalles' => 'required|array|min:1|max:20',
            'detalles.*.id_lote_mineral' => 'required|integer|exists:lote_mineral,id',
            'detalles.*.id_grupo_analisis' => 'required|integer|exists:grupo_analisis,id',
            'detalles.*.elemento_quimico' => 'required|string|in:Oro,Plata',
            'detalles.*.id_condicion_comercial' => 'nullable|integer',
            'detalles.*.id_valor_elemento_quimico' => 'nullable|integer',
            'detalles.*.ley' => 'nullable|numeric|min:0',
            'detalles.*.inter' => 'required|numeric|min:0',
            'detalles.*.des_inter' => 'required|numeric|min:0',
            'detalles.*.recuperacion' => 'required|numeric|min:0|max:100',
            'detalles.*.maquila' => 'required|numeric|min:0',
            'detalles.*.consumo' => 'required|numeric|min:0',
            'detalles.*.factor' => 'nullable|numeric|min:0',
            'detalles.*.monto_penalidad' => 'nullable|numeric|min:0',
            'detalles.*.monto_flete' => 'nullable|numeric|min:0',
            'detalles.*.fecha_documento' => 'nullable|date',
            'anticipos' => 'nullable|array',
            'anticipos.*.id_anticipo_proveedor' => 'required|integer|exists:anticipo_proveedor,id',
            'anticipos.*.monto_retirado' => 'required|numeric|gt:0',
            'evidencias' => 'nullable|array',
            'evidencias.*' => 'file',
            'evidencias_existentes' => 'nullable|string',
            'motivo_edicion' => 'nullable|string|max:500',
            'fecha_hora_valorizacion' => 'required|date',
        ]);

        $authUser = $request->attributes->get('auth_user');
        $idEmpleado = $authUser ? ($authUser->id_empleado ?? $authUser->id_usuario) : 1;

        $payload = [
            'id_contacto_proveedor' => $request->input('id_contacto_proveedor') ? (int) $request->input('id_contacto_proveedor') : null,
            'id_concesion' => (int) $request->input('id_concesion'),
            'id_cuenta_bancaria' => $request->input('id_cuenta_bancaria') ? (int) $request->input('id_cuenta_bancaria') : null,
            'id_cuenta_detraccion' => $request->input('id_cuenta_detraccion') ? (int) $request->input('id_cuenta_detraccion') : null,
            'id_empleado_edicion' => (int) $idEmpleado,
            'tipo_pago' => $request->input('tipo_pago') ?? 'transferencia',
            'porcentaje_igv' => $request->input('porcentaje_igv'),
            'porcentaje_detraccion' => $request->input('porcentaje_detraccion'),
            'detalles' => $request->input('detalles'),
            'anticipos' => $request->input('anticipos', []),
            'evidencias_existentes' => $request->input('evidencias_existentes'),
            'motivo_edicion' => $request->input('motivo_edicion'),
            'fecha_hora_valorizacion' => $request->input('fecha_hora_valorizacion') ?: null,
        ];

        $archivos = [];
        if ($request->hasFile('evidencias')) {
            $archivos = $request->file('evidencias');
            if (! is_array($archivos)) {
                $archivos = [$archivos];
            }
        }

        $res = ValorizacionCompraService::editar_valorizacion($id, $payload, $archivos);
        $status = ($res['success'] ?? false) ? 200 : 400;

        return response()->json($res, $status);
    }

    /**
     * Aprobar valorización y efectuar descuentos sobre los anticipos asociados
     */
    public function aprobar_valorizacion(Request $request, int $id): JsonResponse
    {
        if ($request->has('anticipos') && is_string($request->input('anticipos'))) {
            $decoded = json_decode($request->input('anticipos'), true);
            if (is_array($decoded)) {
                $request->merge(['anticipos' => $decoded]);
            }
        }

        $request->validate([
            'id_cuenta_bancaria' => 'required|integer|exists:cuenta_bancaria_proveedor,id',
            'id_cuenta_detraccion' => 'required|integer|exists:cuenta_bancaria_proveedor,id',
            'tipo_pago' => 'required|string|in:transferencia,anticipo,mixto',
            'anticipos' => 'nullable|array',
            'anticipos.*.id_anticipo_proveedor' => 'required|integer|exists:anticipo_proveedor,id',
            'anticipos.*.monto_retirado' => 'required|numeric|gt:0',
        ]);

        $authUser = $request->attributes->get('auth_user');
        $idEmpleado = $authUser ? ($authUser->id_empleado ?? $authUser->id_usuario) : 1;

        $res = ValorizacionCompraService::aprobar_valorizacion($id, (int) $idEmpleado, $request->all());
        $status = ($res['success'] ?? false) ? 200 : 400;

        return response()->json($res, $status);
    }

    /**
     * Anular o eliminar una valorización
     */
    public function anular_valorizacion(Request $request, int $id): JsonResponse
    {
        $request->validate([
            'motivo_anulacion' => 'required|string|min:3',
            'tipo_eliminacion' => 'required|string|in:logica,fisica',
            'evidencias_anulacion' => 'nullable|array',
            'evidencias_anulacion.*' => 'file',
        ]);

        $authUser = $request->attributes->get('auth_user');
        $idEmpleado = $authUser ? ($authUser->id_empleado ?? $authUser->id_usuario) : 1;

        $motivoAnulacion = (string) $request->input('motivo_anulacion');
        $tipoEliminacion = (string) $request->input('tipo_eliminacion', 'logica');

        $archivos = [];
        if ($request->hasFile('evidencias_anulacion')) {
            $archivos = $request->file('evidencias_anulacion');
            if (! is_array($archivos)) {
                $archivos = [$archivos];
            }
        }

        $res = ValorizacionCompraService::anular_valorizacion(
            $id,
            (int) $idEmpleado,
            $motivoAnulacion,
            $tipoEliminacion,
            $archivos
        );
        $status = ($res['success'] ?? false) ? 200 : 400;

        return response()->json($res, $status);
    }

    /**
     * Solicitar Orden de Compra para una valorización
     */
    public function solicitar_oc(Request $request, int $id): JsonResponse
    {
        $authUser = $request->attributes->get('auth_user');
        $idEmpleado = $authUser ? ($authUser->id_empleado ?? $authUser->id_usuario) : 1;

        $res = ValorizacionCompraService::solicitar_oc($id, (int) $idEmpleado);
        $status = ($res['success'] ?? false) ? 200 : 400;

        return response()->json($res, $status);
    }
}
