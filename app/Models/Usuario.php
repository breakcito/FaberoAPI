<?php

namespace App\Models;

use App\Shared\Enums\_Generic\CodigoPermiso;
use Illuminate\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use PHPOpenSourceSaver\JWTAuth\Contracts\JWTSubject;

class Usuario extends Model implements AuthenticatableContract, JWTSubject
{
    use Authenticatable;

    protected $table = 'usuario';

    public $timestamps = false;

    protected $fillable = [
        'id_rol',
        //
        'id_empleado',
        'id_cliente',
        //
        'tipo', // enum: Interno | Cliente
        //
        'codigo', // identificador del trabajador (solo usuarios Internos)
        //
        'username',
        'password',
        'password_plano', // clave en claro (solo usuarios Cliente)
        'estado',
        //
        'permisos', // json: ["ver_dashboard"]
    ];

    protected $hidden = ['password', 'password_plano'];

    // Obtener el identificador para JWT.
    public function getJWTIdentifier(): mixed
    {
        return $this->getKey();
    }

    // Array con los valores personalizados para el JWT.
    public function getJWTCustomClaims(): array
    {
        return [];
    }

    /**
     * Información del usuario para la sesión.
     *
     * El empleado y el cliente son opcionales: un usuario tipo `Interno` se
     * vincula a `empleado` y uno tipo `Cliente` a `planta_destino`.
     */
    public static function getInfoUsuarioById(int $id_usuario)
    {
        $sql = '
        SELECT
            usu.id as id_usuario,
            usu.id_rol,
            usu.id_empleado,
            usu.id_cliente,
            usu.tipo,
            usu.codigo,
            emp.nombre,
            emp.apellido,
            emp.dni,
            emp.ruc,
            emp.carnet_extranjeria,
            emp.pasaporte,
            emp.fecha_nacimiento,
            emp.path_foto,
            emp.estado as estado_empleado,
            usu.estado as estado_usuario,
            usu.permisos,
            pd.razon_social as nombre_cliente,
            pd.ruc as ruc_cliente
        FROM
            usuario usu
        LEFT JOIN empleado emp on emp.id = usu.id_empleado
        LEFT JOIN planta_destino pd on pd.id = usu.id_cliente
        WHERE
            usu.id = :id_usuario
        ';

        $info = DB::selectOne($sql, [
            'id_usuario' => $id_usuario,
        ]);

        if (! $info) {
            return null;
        }

        $info->permisos = CodigoPermiso::decodificar($info->permisos);

        // Las cuentas creadas antes del campo `tipo` son internas.
        $info->tipo = $info->tipo ?? 'Interno';

        // El usuario Cliente no tiene empleado: su identidad es la razón
        // social del cliente al que pertenece.
        if ($info->nombre_cliente) {
            $info->nombre = $info->nombre_cliente;
            $info->apellido = '';
        }

        return $info;
    }
}
