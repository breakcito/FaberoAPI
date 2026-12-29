<?php

namespace App\Data;

use App\Models\Proveedor;
use App\Shared\Enums\_Generic\EstadoBase;
use App\Shared\Enums\_Generic\TipoEntidad;
use Illuminate\Support\Facades\DB;

class ProveedoresData
{
    /**
     * Listado proveedores
     */
    public static function get_proveedores(
        ?int $id_proveedor = null,
        ?EstadoBase $estado = null,
        ?TipoEntidad $tipoEntidad = null
    ) {
        $sql = '
        SELECT 
            p.id AS id_proveedor,
            p.razon_social,
            p.direccion,
            p.telefono,
            IFNULL(p.ruc, p.dni) AS documento
        FROM proveedor p
        WHERE 1 = 1
        ';

        $params = [];

        if ($id_proveedor !== null) {
            $sql .= ' AND p.id = :id_proveedor';
            $params['id_proveedor'] = $id_proveedor;

            $row = DB::selectOne($sql, $params);

            return $row ? [$row] : [];
        }

        if ($estado !== null) {
            $sql .= ' AND p.estado = :estado';
            $params['estado'] = $estado->value;
        }

        if ($tipoEntidad !== null) {
            $sql .= ' AND p.tipo_entidad = :tipoEntidad';
            $params['tipoEntidad'] = $tipoEntidad->value;
        }

        $sql .= ' ORDER BY p.razon_social ASC';

        return DB::select($sql, $params);
    }

    /**
     * Registrar un nuevo proveedor.
     *
     * @param  array{
     *   tipo_entidad?: string|null,
     *   dni?: string|null,
     *   ruc?: string|null,
     *   razon_social: string,
     *   direccion?: string|null,
     *   telefono?: string|null,
     *   correo?: string|null
     * }  $data
     */
    public static function crear_proveedor(array $data): int
    {
        return Proveedor::insertGetId([
            'tipo_entidad' => ! empty($data['tipo_entidad']) ? $data['tipo_entidad'] : TipoEntidad::Juridica->value,
            'dni' => $data['dni'] ?? null,
            'ruc' => $data['ruc'] ?? null,
            'razon_social' => $data['razon_social'],
            'direccion' => $data['direccion'] ?? null,
            'telefono' => $data['telefono'] ?? null,
            'correo' => $data['correo'] ?? null,
            'estado' => EstadoBase::Activo->value,
        ]);
    }
}
