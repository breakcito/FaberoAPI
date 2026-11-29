<?php

namespace App\Modules\Sucursales\Data;

use App\Models\Sucursal;
use App\Shared\Enums\_Generic\EstadoBase;
use Illuminate\Support\Facades\DB;

class SucursalesData
{
    /**
     * Obtener listado de sucursales o una sucursal específica
     *
     * Con `$id_sucursal` devuelve la fila (objeto) o `null` si no existe;
     * sin él, devuelve el listado completo.
     */
    public static function get_sucursales(?int $id_sucursal = null)
    {
        $sql = '
        SELECT
            sc.id AS id_sucursal,
            sc.nombre,
            -- Datos de su ubicacion
            sc.id_departamento,
            dep.nombre as departamento,
            sc.id_provincia,
            prv.nombre as provincia,
            sc.id_distrito,
            dist.nombre as distrito,
            sc.direccion,
            
            sc.telefono,
            sc.estado
        FROM
            sucursal sc
        LEFT JOIN departamento dep on dep.id = sc.id_departamento
        LEFT JOIN provincia prv on prv.id = sc.id_provincia
        LEFT JOIN distrito dist on dist.id = sc.id_distrito
        WHERE 1=1
        ';

        $params = [];
        if ($id_sucursal) {
            $sql .= ' AND sc.id = :id_sucursal';
            $params['id_sucursal'] = $id_sucursal;

            return DB::selectOne($sql, $params);
        }

        $sql .= ' ORDER BY sc.nombre ASC;';

        return DB::select($sql, $params);
    }

    /**
     * Insertar un nuevo registro de sucursal en la base de datos
     */
    public static function crear_sucursal(
        string $nombre,
        //
        ?int $id_departamento = null,
        ?int $id_provincia = null,
        ?int $id_distrito = null,
        ?string $direccion = null,
        ?string $telefono = null
    ): int {
        return Sucursal::insertGetId([
            'id_departamento' => $id_departamento,
            'id_provincia' => $id_provincia,
            'id_distrito' => $id_distrito,
            //
            'nombre' => $nombre,
            'direccion' => $direccion,
            'telefono' => $telefono,
            'estado' => EstadoBase::Activo->value,
        ]);
    }

    /**
     * Verificar si existe una sucursal con el mismo nombre
     *
     * @param  int|null  $excluirId  Sucursal a excluir (para updates).
     */
    public static function existe_sucursal(string $nombre, ?int $excluirId = null)
    {
        $query = Sucursal::where('nombre', $nombre);

        if ($excluirId !== null) {
            $query->where('id', '!=', $excluirId);
        }

        return $query->exists();
    }

    /**
     * Actualizar los datos de una sucursal.
     *
     * Sólo se escriben los campos enviados: los que no vienen en `$data`
     * se quedan como estaban.
     *
     * @param  array<string, mixed>  $data
     */
    public static function actualizar_sucursal(int $idSucursal, array $data): bool
    {
        $campos = [];

        foreach ([
            'nombre',
            'id_departamento',
            'id_provincia',
            'id_distrito',
            'direccion',
            'telefono',
        ] as $campo) {
            if (array_key_exists($campo, $data)) {
                $campos[$campo] = $data[$campo];
            }
        }

        if (empty($campos)) {
            return false;
        }

        return (bool) Sucursal::where('id', $idSucursal)->update($campos);
    }
}
