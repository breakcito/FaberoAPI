<?php

namespace App\Modules\Sucursales\Controller;

use App\Modules\Sucursales\Service\SucursalesService;
use App\Shared\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Validator;

class SucursalesController extends Controller
{
    /**
     * Obtener listado de todas las sucursales
     */
    public function get_sucursales(): JsonResponse
    {
        $result = SucursalesService::get_sucursales();

        return response()->json($result);
    }

    /**
     * Registrar una nueva sucursal
     */
    public function crear_sucursal(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'id_departamento' => 'nullable|integer',
            'id_provincia' => 'nullable|integer',
            'id_distrito' => 'nullable|integer',
            //
            'nombre' => 'required|string|max:256',
            'direccion' => 'nullable|string|max:512',
            'telefono' => 'nullable|string|max:64',
        ], [
            'id_departamento.integer' => 'El departamento debe ser un número entero.',
            'id_provincia.integer' => 'La provincia debe ser un número entero.',
            'id_distrito.integer' => 'El distrito debe ser un número entero.',
            //
            'nombre.required' => 'El nombre de la sucursal es obligatorio.',
            'nombre.string' => 'El nombre de la sucursal debe ser una cadena de texto.',
            'nombre.max' => 'El nombre de la sucursal no puede exceder los 256 caracteres.',
            //
            'direccion.string' => 'La dirección debe ser una cadena de texto.',
            'direccion.max' => 'La dirección no puede exceder los 512 caracteres.',
            //
            'telefono.string' => 'El teléfono debe ser una cadena de texto.',
            'telefono.max' => 'El teléfono no puede exceder los 64 caracteres.',
        ]);

        if ($validator->fails()) {
            return response()->json(ApiResponse::error($validator->errors()->first()));
        }

        $result = SucursalesService::crear_sucursal(
            nombre: $request->input('nombre'),
            id_departamento: $request->input('id_departamento') ? (int) $request->input('id_departamento') : null,
            id_provincia: $request->input('id_provincia') ? (int) $request->input('id_provincia') : null,
            id_distrito: $request->input('id_distrito') ? (int) $request->input('id_distrito') : null,
            direccion: $request->input('direccion'),
            telefono: $request->input('telefono')
        );

        return response()->json($result);
    }

    /**
     * Actualizar los datos de una sucursal
     */
    public function actualizar_sucursal(Request $request, int $id): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'id_departamento' => 'nullable|integer',
            'id_provincia' => 'nullable|integer',
            'id_distrito' => 'nullable|integer',
            //
            'nombre' => 'sometimes|required|string|max:256',
            'direccion' => 'sometimes|nullable|string|max:512',
            'telefono' => 'sometimes|nullable|string|max:64',
        ], [
            'id_departamento.integer' => 'El departamento debe ser un número entero.',
            'id_provincia.integer' => 'La provincia debe ser un número entero.',
            'id_distrito.integer' => 'El distrito debe ser un número entero.',
            //
            'nombre.required' => 'El nombre de la sucursal es obligatorio.',
            'nombre.string' => 'El nombre de la sucursal debe ser una cadena de texto.',
            'nombre.max' => 'El nombre de la sucursal no puede exceder los 256 caracteres.',
            //
            'direccion.string' => 'La dirección debe ser una cadena de texto.',
            'direccion.max' => 'La dirección no puede exceder los 512 caracteres.',
            //
            'telefono.string' => 'El teléfono debe ser una cadena de texto.',
            'telefono.max' => 'El teléfono no puede exceder los 64 caracteres.',
        ]);

        if ($validator->fails()) {
            return response()->json(ApiResponse::error($validator->errors()->first()));
        }

        $data = [];
        foreach (['nombre', 'direccion', 'telefono'] as $campo) {
            if ($request->has($campo)) {
                $data[$campo] = $request->input($campo) ?: null;
            }
        }
        foreach ([
            'id_departamento',
            'id_provincia',
            'id_distrito',
        ] as $campo) {
            if ($request->has($campo)) {
                $data[$campo] = $request->input($campo)
                    ? (int) $request->input($campo)
                    : null;
            }
        }

        $result = SucursalesService::actualizar_sucursal($id, $data);

        return response()->json($result);
    }
}
