<?php

namespace App\Modules\Login;

use App\Data\AccesoUsuarioData;
use App\Modules\Login\Data\LoginData;
use App\Services\MenuNavService;
use App\Shared\Enums\_Generic\EstadoBase;
use App\Shared\Responses\ApiResponse;
use Illuminate\Support\Facades\Hash;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;

class LoginService
{
    /**
     * Autenticar usuario y generar token JWT.
     *
     * `$soloClientes` limita el acceso a las cuentas de tipo `Cliente`: es el
     * login del portal de clientes, que no admite cuentas de personal.
     */
    public static function login(string $username, string $password, bool $soloClientes = false): array
    {
        // Buscamos al usuario
        $user = LoginData::get_usuario_by_username($username);

        if (! $user) {
            return ApiResponse::error('Usuario incorreto');
        }

        if ($soloClientes && $user->tipo !== 'Cliente') {
            return ApiResponse::error('Esta cuenta no es de tipo Cliente. Ingresa por el acceso de personal.');
        }

        // Comparamos las contraseñas
        if (! Hash::check($password, $user->password)) {
            return ApiResponse::error('Contraseña incorrecta');
        }

        // Si todo salio bien, obtenemos su informacion
        $infoUsuario = LoginData::getInfoUsuarioById($user->id);
        if (! $infoUsuario) {
            return ApiResponse::error('Error al obtener información del usuario');
        }

        if ($infoUsuario->estado_usuario !== EstadoBase::Activo->value) {
            return ApiResponse::error('Su cuenta de usuario no se encuentra activa');
        }

        // El usuario Cliente no tiene empleado: su estado es el de la cuenta.
        if ($infoUsuario->tipo !== 'Cliente' && $infoUsuario->estado_empleado !== EstadoBase::Activo->value) {
            return ApiResponse::error('Su estado de empleado no se encuentra activo');
        }

        $token = JWTAuth::fromUser($user, [
            'id_usuario' => $infoUsuario->id_usuario,
            'id_rol' => $infoUsuario->id_rol,
            'id_empleado' => $infoUsuario->id_empleado,
        ]);

        return ApiResponse::success([
            'token' => $token,
            'usuario' => $infoUsuario,
            // Nivel de acceso (Visor/Editor) por vista: 'menu:1' => 'Visor'.
            'accesos' => AccesoUsuarioData::get_mapa_accesos((int) $infoUsuario->id_usuario),
            // Nivel de acceso por ruta: '/cuentas' => 'Editor'.
            'niveles' => MenuNavService::get_niveles_por_path(
                (int) $infoUsuario->id_rol,
                (int) $infoUsuario->id_usuario
            ),
        ]);
    }
}
