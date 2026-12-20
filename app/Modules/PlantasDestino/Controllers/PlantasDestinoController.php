<?php

namespace App\Modules\PlantasDestino\Controllers;

use App\Modules\PlantasDestino\Services\PlantasDestinoService;
use App\Shared\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class PlantasDestinoController
{
    public function get_plantas(Request $request): JsonResponse
    {
        $paraVentaMineral = null;
        if ($request->has('para_venta_mineral') && $request->query('para_venta_mineral') !== '' && $request->query('para_venta_mineral') !== null) {
            $parsed = filter_var($request->query('para_venta_mineral'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($parsed === null) {
                return response()->json(ApiResponse::error('El filtro para_venta_mineral debe ser booleano'));
            }
            $paraVentaMineral = $parsed;
        }

        return response()->json(PlantasDestinoService::get_plantas($paraVentaMineral));
    }

    public function get_planta(Request $request, int|string $id): JsonResponse
    {
        return response()->json(PlantasDestinoService::get_planta((int) $id));
    }

    public function crear_planta(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'ruc' => 'required|string|size:11',
            'razon_social' => 'required|string|max:255',
            'direccion' => 'nullable|string|max:255',
            'telefono' => 'nullable|string|max:50',
            'correo' => 'nullable|string|email|max:100',
            'para_venta_mineral' => 'nullable|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json(ApiResponse::error($validator->errors()->first()));
        }

        $v = $validator->validated();

        return response()->json(PlantasDestinoService::crear_planta(
            ruc: $v['ruc'],
            razon_social: $v['razon_social'],
            direccion: $v['direccion'] ?? null,
            telefono: $v['telefono'] ?? null,
            correo: $v['correo'] ?? null,
            para_venta_mineral: (bool) ($v['para_venta_mineral'] ?? false)
        ));
    }

    public function editar_planta(Request $request, int|string $id): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'ruc' => 'required|string|size:11',
            'razon_social' => 'required|string|max:255',
            'direccion' => 'nullable|string|max:255',
            'telefono' => 'nullable|string|max:50',
            'correo' => 'nullable|string|email|max:100',
            'para_venta_mineral' => 'nullable|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json(ApiResponse::error($validator->errors()->first()));
        }

        $v = $validator->validated();

        return response()->json(PlantasDestinoService::editar_planta(
            id: (int) $id,
            ruc: $v['ruc'],
            razon_social: $v['razon_social'],
            direccion: $v['direccion'] ?? null,
            telefono: $v['telefono'] ?? null,
            correo: $v['correo'] ?? null,
            para_venta_mineral: array_key_exists('para_venta_mineral', $v) && $v['para_venta_mineral'] !== null
                ? (bool) $v['para_venta_mineral']
                : null
        ));
    }

    public function cambiar_estado_planta(Request $request, int|string $id): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'estado' => ['required', 'string', Rule::in(['Activo', 'Inactivo'])],
        ]);

        if ($validator->fails()) {
            return response()->json(ApiResponse::error($validator->errors()->first()));
        }

        return response()->json(PlantasDestinoService::cambiar_estado_planta(
            (int) $id,
            $request->estado
        ));
    }

    public function get_puntos_llegada(Request $request, int|string $id): JsonResponse
    {
        return response()->json(PlantasDestinoService::get_puntos_llegada((int) $id));
    }

    public function crear_punto_llegada(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'id_cliente' => 'required|integer|exists:cliente,id',
            'id_departamento' => 'required|integer|exists:departamento,id',
            'id_provincia' => 'required|integer|exists:provincia,id',
            'id_distrito' => 'required|integer|exists:distrito,id',
            'direccion' => 'required|string|max:500',
        ]);

        if ($validator->fails()) {
            return response()->json(ApiResponse::error($validator->errors()->first()));
        }

        $v = $validator->validated();

        return response()->json(PlantasDestinoService::crear_punto_llegada(
            id_cliente: (int) $v['id_cliente'],
            id_departamento: (int) $v['id_departamento'],
            id_provincia: (int) $v['id_provincia'],
            id_distrito: (int) $v['id_distrito'],
            direccion: trim((string) $v['direccion'])
        ));
    }

    public function editar_punto_llegada(Request $request, int|string $id): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'id_departamento' => 'required|integer|exists:departamento,id',
            'id_provincia' => 'required|integer|exists:provincia,id',
            'id_distrito' => 'required|integer|exists:distrito,id',
            'direccion' => 'required|string|max:500',
        ]);

        if ($validator->fails()) {
            return response()->json(ApiResponse::error($validator->errors()->first()));
        }

        $v = $validator->validated();

        return response()->json(PlantasDestinoService::editar_punto_llegada(
            id: (int) $id,
            id_departamento: (int) $v['id_departamento'],
            id_provincia: (int) $v['id_provincia'],
            id_distrito: (int) $v['id_distrito'],
            direccion: trim((string) $v['direccion'])
        ));
    }

    public function cambiar_estado_punto_llegada(Request $request, int|string $id): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'estado' => ['required', 'string', Rule::in(['Activo', 'Inactivo'])],
        ]);

        if ($validator->fails()) {
            return response()->json(ApiResponse::error($validator->errors()->first()));
        }

        return response()->json(PlantasDestinoService::cambiar_estado_punto_llegada(
            (int) $id,
            (string) $request->estado
        ));
    }
}
