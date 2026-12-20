<?php

namespace App\Modules\ContabilidadCompra\Controllers;

use App\Modules\ContabilidadCompra\Services\ComprobanteNotaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

class ComprobanteNotaController extends Controller
{
    /**
     * Listar las notas de crédito / débito de un comprobante.
     */
    public function listar_notas(int $id): JsonResponse
    {
        return response()->json(ComprobanteNotaService::listar_notas($id));
    }

    /**
     * Registrar una nota de crédito o débito sobre un comprobante.
     */
    public function registrar_nota(Request $request, int $id): JsonResponse
    {
        $request->validate([
            'tipo' => 'required|string|in:Credito,Debito',
            'monto' => 'nullable|numeric|min:0',
            'codigo_nota' => 'nullable|string|max:50',
            'motivo' => 'required|string|max:50',
            'sentido' => 'nullable|string|in:Aumento en el valor,Descuento en el valor',
            'fecha_emision' => 'required|date_format:Y-m-d',
            'serie' => 'nullable|string|max:10',
            'numero' => 'nullable|string|max:20',
            'fecha_emision_comprobante' => 'nullable|date_format:Y-m-d',
            'tipo_cambio_venta' => 'nullable|numeric|gt:0',
            'motivo_refacturacion' => 'nullable|string|max:500',
            'documentos' => 'nullable|array',
            'documentos.*' => 'file',
        ]);

        $authUser = $request->attributes->get('auth_user');
        $idEmpleado = $authUser ? ($authUser->id_empleado ?? $authUser->id_usuario) : 1;

        $payload = [
            'tipo' => (string) $request->input('tipo'),
            'monto' => $request->filled('monto') ? (float) $request->input('monto') : 0.0,
            'codigo_nota' => $request->input('codigo_nota'),
            'motivo' => (string) $request->input('motivo'),
            'sentido' => $request->input('sentido'),
            'fecha_emision' => (string) $request->input('fecha_emision'),
            'serie' => $request->input('serie'),
            'numero' => $request->input('numero'),
            'fecha_emision_comprobante' => $request->input('fecha_emision_comprobante'),
            'tipo_cambio_venta' => $request->filled('tipo_cambio_venta') ? (float) $request->input('tipo_cambio_venta') : null,
            'motivo_refacturacion' => $request->input('motivo_refacturacion'),
            'id_empleado_registro' => (int) $idEmpleado,
        ];

        $archivos = [];
        if ($request->hasFile('documentos')) {
            $archivos = $request->file('documentos');
            if (! is_array($archivos)) {
                $archivos = [$archivos];
            }
        }

        $res = ComprobanteNotaService::registrar_nota($id, $payload, $archivos);
        $status = ($res['success'] ?? false) ? 201 : 400;

        return response()->json($res, $status);
    }

    /**
     * Anular una nota de crédito o débito.
     */
    public function anular_nota(Request $request, int $id): JsonResponse
    {
        $request->validate([
            'motivo' => 'required|string|min:3|max:500',
        ]);

        $authUser = $request->attributes->get('auth_user');
        $idEmpleado = $authUser ? ($authUser->id_empleado ?? $authUser->id_usuario) : 1;

        $payload = [
            'motivo' => (string) $request->input('motivo'),
            'id_empleado_anulacion' => (int) $idEmpleado,
        ];

        $res = ComprobanteNotaService::anular_nota($id, $payload);
        $status = ($res['success'] ?? false) ? 200 : 400;

        return response()->json($res, $status);
    }
}
