<?php

namespace App\Modules\Cuentas;

use App\Shared\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class CuentasController extends Controller
{
    /**
     * Listar todas las cuentas de usuario
     */
    public function get_cuentas(): JsonResponse
    {
        $result = CuentasService::get_cuentas();

        return response()->json($result);
    }

    /**
     * Listar empleados disponibles (sin cuenta) para el select de registro
     */
    public function get_empleados_sin_cuenta(): JsonResponse
    {
        $result = CuentasService::get_empleados_sin_cuenta();

        return response()->json($result);
    }

    /**
     * Obtener los roles disponibles para asignar
     */
    public function get_roles_disponibles(): JsonResponse
    {
        $result = CuentasService::get_roles_disponibles();

        return response()->json($result);
    }

    /**
     * Obtener el catálogo de permisos específicos por usuario
     */
    public function get_catalogo_permisos(): JsonResponse
    {
        $result = CuentasService::get_catalogo_permisos();

        return response()->json($result);
    }

    /**
     * Registrar una nueva cuenta de usuario
     */
    public function crear_cuenta(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'id_rol' => 'nullable|exists:rol,id',
            'tipo' => 'required|in:Interno,Cliente',
            'id_empleado' => 'nullable|required_if:tipo,Interno|exists:empleado,id|unique:usuario,id_empleado',
            'id_cliente' => 'nullable|required_if:tipo,Cliente|exists:planta_destino,id',
            'codigo' => 'nullable|string|max:64|unique:usuario,codigo',
            'username' => 'required|string|max:64|unique:usuario,username',
            'password' => 'required|string|min:6|max:512',
            'sucursales' => 'nullable|array',
            'sucursales.*' => 'integer|exists:sucursal,id',
            'permisos' => 'nullable|array',
            'permisos.*' => 'string|max:64',
            'accesos' => 'required_without:id_rol|array|min:1',
            'accesos.*.tipo' => 'required|in:menu,submenu,modulo',
            'accesos.*.id' => 'required|integer|min:1',
            'accesos.*.nivel_acceso' => 'required|in:Visor,Editor',
        ], [
            'id_empleado.required_if' => 'El empleado es obligatorio para usuarios internos.',
            'id_cliente.required_if' => 'El cliente es obligatorio para cuentas de tipo Cliente.',
            'id_empleado.unique' => 'Este empleado ya tiene una cuenta asignada.',
            'codigo.unique' => 'Este código ya está asignado a otro trabajador.',
            'username.unique' => 'El nombre de usuario ya está en uso.',
            'password.min' => 'La contraseña debe tener al menos 6 caracteres.',
            'accesos.required_without' => 'Debe asignar acceso al menos a una vista.',
            'accesos.min' => 'Debe asignar acceso al menos a una vista.',
        ]);

        if ($validator->fails()) {
            return response()->json(ApiResponse::error($validator->errors()->first()));
        }

        $v = $validator->validated();

        $result = CuentasService::crear_cuenta(
            id_rol: isset($v['id_rol']) ? (int) $v['id_rol'] : null,
            tipo: (string) $v['tipo'],
            id_empleado: isset($v['id_empleado']) ? (int) $v['id_empleado'] : null,
            id_cliente: isset($v['id_cliente']) ? (int) $v['id_cliente'] : null,
            codigo: isset($v['codigo']) && $v['codigo'] !== '' ? (string) $v['codigo'] : null,
            username: (string) $v['username'],
            password: (string) $v['password'],
            sucursales: isset($v['sucursales']) ? (array) $v['sucursales'] : [],
            permisos: isset($v['permisos']) ? (array) $v['permisos'] : [],
            accesos: isset($v['accesos']) ? (array) $v['accesos'] : []
        );

        return response()->json($result);
    }

    /**
     * Actualizar datos de una cuenta existente
     */
    public function actualizar_cuenta(Request $request, int $id_usuario): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'id_rol' => 'nullable|exists:rol,id',
            'id_cliente' => 'nullable|exists:planta_destino,id',
            'codigo' => [
                'nullable',
                'string',
                'max:64',
                Rule::unique('usuario', 'codigo')->ignore($id_usuario),
            ],
            'username' => [
                'required',
                'string',
                'max:64',
                Rule::unique('usuario', 'username')->ignore($id_usuario),
            ],
            'password' => 'nullable|string|min:6|max:512',
            'estado' => 'nullable|string',
            'sucursales' => 'nullable|array',
            'sucursales.*' => 'integer|exists:sucursal,id',
            'permisos' => 'nullable|array',
            'permisos.*' => 'string|max:64',
            'accesos' => 'nullable|array|min:1',
            'accesos.*.tipo' => 'required|in:menu,submenu,modulo',
            'accesos.*.id' => 'required|integer|min:1',
            'accesos.*.nivel_acceso' => 'required|in:Visor,Editor',
        ], [
            'codigo.unique' => 'Este código ya está asignado a otro trabajador.',
            'username.unique' => 'El nombre de usuario ya está en uso.',
            'password.min' => 'La nueva contraseña debe tener al menos 6 caracteres.',
            'accesos.min' => 'Debe asignar acceso al menos a una vista.',
        ]);

        if ($validator->fails()) {
            return response()->json(ApiResponse::error($validator->errors()->first()));
        }

        $v = $validator->validated();

        $result = CuentasService::actualizar_cuenta(
            id_usuario: $id_usuario,
            id_rol: isset($v['id_rol']) ? (int) $v['id_rol'] : null,
            id_cliente: isset($v['id_cliente']) ? (int) $v['id_cliente'] : null,
            codigo: isset($v['codigo']) && $v['codigo'] !== '' ? (string) $v['codigo'] : null,
            username: (string) $v['username'],
            password: isset($v['password']) ? (string) $v['password'] : null,
            estado: isset($v['estado']) ? (string) $v['estado'] : null,
            sucursales: isset($v['sucursales']) ? (array) $v['sucursales'] : null,
            permisos: isset($v['permisos']) ? (array) $v['permisos'] : null,
            accesos: isset($v['accesos']) ? (array) $v['accesos'] : null
        );

        return response()->json($result);
    }

    /**
     * Resetear la contraseña de una cuenta a la clave por defecto
     */
    public function resetear_clave(int $id_usuario): JsonResponse
    {
        $result = CuentasService::resetear_clave($id_usuario);

        return response()->json($result);
    }

    /**
     * Eliminar una cuenta (borrado lógico)
     */
    public function eliminar_cuenta(Request $request, int $id_usuario): JsonResponse
    {
        $authUser = $request->attributes->get('auth_user');

        $result = CuentasService::eliminar_cuenta(
            $id_usuario,
            (int) $authUser->id_usuario
        );

        return response()->json($result);
    }

    /**
     * Cambiar el estado de la cuenta (Activo | Inactivo | Eliminado)
     */
    public function cambiar_estado_cuenta(Request $request, int $id_usuario): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'estado' => ['required', 'string', Rule::in(['Activo', 'Inactivo', 'Eliminado'])],
        ]);

        if ($validator->fails()) {
            return response()->json(ApiResponse::error($validator->errors()->first()));
        }

        $result = CuentasService::cambiar_estado_cuenta(
            $id_usuario,
            (string) $request->input('estado')
        );

        return response()->json($result);
    }

    /**
     * Accesos (Visor/Editor) de un usuario por vista
     */
    public function get_accesos_usuario(int $id_usuario): JsonResponse
    {
        $result = CuentasService::get_accesos_usuario($id_usuario);

        return response()->json($result);
    }

    /**
     * Guardar los accesos (Visor/Editor) de un usuario por vista
     */
    public function guardar_accesos_usuario(Request $request, int $id_usuario): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'accesos' => 'present|array',
            'accesos.*.tipo' => 'required|in:menu,submenu,modulo',
            'accesos.*.id' => 'required|integer|min:1',
            'accesos.*.nivel_acceso' => 'required|in:Visor,Editor',
        ], [
            'accesos.present' => 'Debe enviar la lista de accesos.',
        ]);

        if ($validator->fails()) {
            return response()->json(ApiResponse::error($validator->errors()->first()));
        }

        $result = CuentasService::guardar_accesos_usuario(
            $id_usuario,
            (array) $request->input('accesos', [])
        );

        return response()->json($result);
    }

    /**
     * Actualizar la foto del empleado asociado a una cuenta
     */
    public function actualizar_foto_empleado(Request $request, int $id_empleado): JsonResponse
    {
        if (! $request->hasFile('foto')) {
            return response()->json(ApiResponse::error('No se ha enviado ninguna imagen.'));
        }

        $result = CuentasService::actualizar_foto_empleado($id_empleado, $request->file('foto'));

        return response()->json($result);
    }
}
