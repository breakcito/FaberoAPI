<?php

namespace App\Modules\Login\Data;

use App\Models\Usuario;

class LoginData
{
    /**
     * Obtener usuario en base a su username y tipo de cuenta.
     *
     * Separa estrictamente las cuentas `Interno` (incluye filas legadas sin
     * `tipo`) de las cuentas `Cliente` para no mezclar ambos portales de login.
     */
    public static function get_usuario_by_username(string $username, string $tipo)
    {
        $query = Usuario::where('username', $username);

        if ($tipo === 'Cliente') {
            $query->where('tipo', 'Cliente');
        } else {
            $query->where(function ($q) {
                $q->where('tipo', 'Interno')
                    ->orWhereNull('tipo');
            });
        }

        return $query->first(['id', 'password', 'tipo']);
    }

    /**
     * Obtener información del usuario
     */
    public static function getInfoUsuarioById(int $id_usuario)
    {
        return Usuario::getInfoUsuarioById($id_usuario);
    }
}
