<?php

namespace App\Modules\CuentasBancariasEmpresa\Controllers;

use App\Modules\CuentasBancariasEmpresa\Services\CuentasBancariasEmpresaService;
use App\Shared\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class CuentasBancariasEmpresaController extends Controller
{
    public function get_cuentas_bancarias(Request $request, int $id_empresa): JsonResponse
    {
        return response()->json(CuentasBancariasEmpresaService::get_cuentas_bancarias($id_empresa));
    }

    public function crear_cuenta_bancaria(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'id_empresa' => 'required|integer',
            'id_banco' => 'required|integer',
            'moneda' => 'required|string',
            'numero_cuenta' => ['required', 'string', 'max:50', 'regex:/^[0-9]+$/'],
            'cci' => ['nullable', 'string', 'max:50', 'regex:/^[0-9]+$/'],
            'es_para_detraccion' => 'required|boolean',
        ], [
            'numero_cuenta.required' => 'El número de cuenta es obligatorio.',
            'numero_cuenta.regex' => 'El número de cuenta debe contener solo dígitos.',
            'numero_cuenta.max' => 'El número de cuenta no debe exceder los 50 dígitos.',
            'cci.regex' => 'El CCI debe contener solo dígitos.',
            'cci.max' => 'El CCI no debe exceder los 50 dígitos.',
        ]);

        if ($validator->fails()) {
            return response()->json(ApiResponse::error($validator->errors()->first()), 422);
        }

        $result = CuentasBancariasEmpresaService::crear_cuenta_bancaria(
            (int) $request->id_empresa,
            (int) $request->id_banco,
            $request->moneda,
            $request->numero_cuenta,
            $request->cci,
            (int) $request->es_para_detraccion
        );

        return response()->json($result, ($result['success'] ?? false) ? 200 : 422);
    }

    public function editar_cuenta_bancaria(Request $request, int $id): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'id_banco' => 'required|integer',
            'moneda' => 'required|string',
            'numero_cuenta' => ['required', 'string', 'max:50', 'regex:/^[0-9]+$/'],
            'cci' => ['nullable', 'string', 'max:50', 'regex:/^[0-9]+$/'],
            'es_para_detraccion' => 'required|boolean',
        ], [
            'numero_cuenta.required' => 'El número de cuenta es obligatorio.',
            'numero_cuenta.regex' => 'El número de cuenta debe contener solo dígitos.',
            'numero_cuenta.max' => 'El número de cuenta no debe exceder los 50 dígitos.',
            'cci.regex' => 'El CCI debe contener solo dígitos.',
            'cci.max' => 'El CCI no debe exceder los 50 dígitos.',
        ]);

        if ($validator->fails()) {
            return response()->json(ApiResponse::error($validator->errors()->first()), 422);
        }

        $result = CuentasBancariasEmpresaService::editar_cuenta_bancaria(
            $id,
            (int) $request->id_banco,
            $request->moneda,
            $request->numero_cuenta,
            $request->cci,
            (int) $request->es_para_detraccion
        );

        return response()->json($result, ($result['success'] ?? false) ? 200 : 422);
    }

    public function eliminar_cuenta_bancaria(Request $request, int $id): JsonResponse
    {
        return response()->json(CuentasBancariasEmpresaService::eliminar_cuenta_bancaria($id));
    }

    public function cambiar_estado_cuenta_bancaria(Request $request, int $id): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'estado' => ['required', 'string', Rule::in(['Activo', 'Inactivo'])],
        ]);

        if ($validator->fails()) {
            return response()->json(ApiResponse::error($validator->errors()->first()), 422);
        }

        return response()->json(CuentasBancariasEmpresaService::cambiar_estado_cuenta_bancaria(
            $id,
            $request->estado
        ));
    }
}
