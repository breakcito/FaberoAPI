<?php

namespace App\Modules\Perfil;

use App\Modules\Perfil\Data\PerfilData;
use App\Shared\Responses\ApiResponse;

class PerfilService
{
    /**
     * Obtener la información del perfil del usuario
     */
    public static function get_perfil(?int $id_usuario): array
    {
        if (! $id_usuario) {
            return ApiResponse::error('Usuario no autenticado.');
        }

        $info = PerfilData::get_info_perfil($id_usuario);

        if (! $info) {
            return ApiResponse::error('No se pudo encontrar la información del perfil.');
        }

        if ($info->path_foto) {
            $info->path_foto = asset('storage/'.$info->path_foto);
        }

        // El usuario Cliente no tiene empleado: su identidad es el cliente.
        if ($info->nombre_cliente) {
            $info->nombre = $info->nombre_cliente;
            $info->apellido = '';
        }

        return ApiResponse::success($info);
    }
}
