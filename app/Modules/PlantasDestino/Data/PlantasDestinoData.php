<?php

namespace App\Modules\PlantasDestino\Data;

use App\Models\Cliente;
use App\Models\PuntoGuia;
use App\Shared\Enums\_Generic\EstadoBase;
use App\Shared\Enums\_Generic\TipoPuntoGuia;
use Illuminate\Support\Facades\DB;

class PlantasDestinoData
{
    /**
     * Listar clientes con contadores de cuentas y puntos de llegada activos
     */
    public static function get_plantas(?int $id_planta = null, ?bool $para_venta_mineral = null): array|object
    {
        $sql = '
        SELECT
            c.id,
            c.ruc,
            c.razon_social,
            c.direccion,
            c.telefono,
            c.correo,
            c.para_venta_mineral,
            c.estado,
            (SELECT COUNT(*) FROM cuenta_bancaria_cliente cb WHERE cb.id_cliente = c.id AND cb.estado = "Activo") as cantidad_cuentas,
            (SELECT COUNT(*) FROM punto_guia pg WHERE pg.id_cliente = c.id AND pg.tipo = "Llegada" AND pg.estado = "Activo") as cantidad_puntos_llegada
        FROM
            cliente c
        ';

        $params = [];
        $conditions = [];

        if ($id_planta !== null) {
            $conditions[] = 'c.id = :id_planta';
            $params['id_planta'] = $id_planta;
        }

        if ($para_venta_mineral !== null) {
            $conditions[] = 'c.para_venta_mineral = :para_venta_mineral';
            $params['para_venta_mineral'] = $para_venta_mineral ? 1 : 0;
        }

        if (! empty($conditions)) {
            $sql .= ' WHERE '.implode(' AND ', $conditions);
        }

        if ($id_planta !== null) {
            $row = DB::selectOne($sql, $params);
            if ($row === null) {
                return (object) [];
            }
            $row->para_venta_mineral = (bool) $row->para_venta_mineral;

            return $row;
        }

        $sql .= ' ORDER BY c.razon_social ASC';

        $rows = DB::select($sql, $params);
        foreach ($rows as $row) {
            $row->para_venta_mineral = (bool) $row->para_venta_mineral;
        }

        return $rows;
    }

    /**
     * Listar clientes activos habilitados para venta de mineral (dropdowns de despacho,
     * valorización venta, contabilidad venta, etc.).
     */
    public static function get_plantas_despachable(): array
    {
        $rows = DB::select('
            SELECT id, ruc, razon_social, para_venta_mineral
            FROM cliente
            WHERE estado = :estado
              AND para_venta_mineral = 1
            ORDER BY razon_social ASC
        ', ['estado' => EstadoBase::Activo->value]);

        foreach ($rows as $row) {
            $row->para_venta_mineral = (bool) $row->para_venta_mineral;
        }

        return $rows;
    }

    public static function get_planta_by_id(int $id_planta): array|object
    {
        return self::get_plantas($id_planta);
    }

    public static function existe_ruc(string $ruc, ?int $excluirId = null): bool
    {
        $query = Cliente::where('ruc', $ruc);
        if ($excluirId !== null) {
            $query->where('id', '!=', $excluirId);
        }

        return $query->exists();
    }

    public static function crear_planta(
        string $ruc,
        string $razon_social,
        ?string $direccion,
        ?string $telefono,
        ?string $correo,
        bool $para_venta_mineral = false
    ): int {
        return Cliente::insertGetId([
            'ruc' => $ruc,
            'razon_social' => $razon_social,
            'direccion' => $direccion,
            'telefono' => $telefono,
            'correo' => $correo,
            'para_venta_mineral' => $para_venta_mineral ? 1 : 0,
            'estado' => EstadoBase::Activo->value,
        ]);
    }

    public static function editar_planta(
        int $id,
        string $ruc,
        string $razon_social,
        ?string $direccion,
        ?string $telefono,
        ?string $correo,
        ?bool $para_venta_mineral = null
    ): bool {
        $data = [
            'ruc' => $ruc,
            'razon_social' => $razon_social,
            'direccion' => $direccion,
            'telefono' => $telefono,
            'correo' => $correo,
        ];

        if ($para_venta_mineral !== null) {
            $data['para_venta_mineral'] = $para_venta_mineral ? 1 : 0;
        }

        return Cliente::where('id', $id)->update($data) >= 0;
    }

    public static function cambiar_estado_planta(int $id, string $estado): bool
    {
        return Cliente::where('id', $id)->update(['estado' => $estado]) >= 0;
    }

    /* --- Puntos de llegada --- */

    public static function get_puntos_llegada(int $id_cliente): array
    {
        return DB::select('
            SELECT
                pg.id,
                pg.id_cliente,
                pg.id_departamento,
                dep.nombre AS departamento,
                pg.id_provincia,
                prov.nombre AS provincia,
                pg.id_distrito,
                dist.nombre AS distrito,
                pg.tipo,
                pg.direccion,
                pg.estado
            FROM
                punto_guia pg
            LEFT JOIN departamento dep ON dep.id = pg.id_departamento
            LEFT JOIN provincia prov ON prov.id = pg.id_provincia
            LEFT JOIN distrito dist ON dist.id = pg.id_distrito
            WHERE
                pg.id_cliente = :id_cliente
                AND pg.tipo = :tipo
                AND pg.estado != :eliminado
            ORDER BY pg.id DESC
        ', [
            'id_cliente' => $id_cliente,
            'tipo' => TipoPuntoGuia::Llegada->value,
            'eliminado' => EstadoBase::Eliminado->value,
        ]);
    }

    public static function get_punto_llegada_por_id(int $id): ?object
    {
        return DB::selectOne('
            SELECT
                pg.id,
                pg.id_cliente,
                pg.id_departamento,
                dep.nombre AS departamento,
                pg.id_provincia,
                prov.nombre AS provincia,
                pg.id_distrito,
                dist.nombre AS distrito,
                pg.tipo,
                pg.direccion,
                pg.estado
            FROM
                punto_guia pg
            LEFT JOIN departamento dep ON dep.id = pg.id_departamento
            LEFT JOIN provincia prov ON prov.id = pg.id_provincia
            LEFT JOIN distrito dist ON dist.id = pg.id_distrito
            WHERE
                pg.id = :id
                AND pg.tipo = :tipo
        ', [
            'id' => $id,
            'tipo' => TipoPuntoGuia::Llegada->value,
        ]);
    }

    public static function crear_punto_llegada(
        int $idCliente,
        int $idDepartamento,
        int $idProvincia,
        int $idDistrito,
        string $direccion
    ): int {
        return PuntoGuia::insertGetId([
            'id_departamento' => $idDepartamento,
            'id_provincia' => $idProvincia,
            'id_distrito' => $idDistrito,
            'id_proveedor' => null,
            'id_cliente' => $idCliente,
            'tipo' => TipoPuntoGuia::Llegada->value,
            'direccion' => $direccion,
            'estado' => EstadoBase::Activo->value,
        ]);
    }

    public static function editar_punto_llegada(
        int $id,
        int $idDepartamento,
        int $idProvincia,
        int $idDistrito,
        string $direccion
    ): bool {
        return PuntoGuia::where('id', $id)
            ->where('tipo', TipoPuntoGuia::Llegada->value)
            ->update([
                'id_departamento' => $idDepartamento,
                'id_provincia' => $idProvincia,
                'id_distrito' => $idDistrito,
                'direccion' => $direccion,
            ]) >= 0;
    }

    public static function cambiar_estado_punto_llegada(int $id, string $estado): bool
    {
        return PuntoGuia::where('id', $id)
            ->where('tipo', TipoPuntoGuia::Llegada->value)
            ->update(['estado' => $estado]) >= 0;
    }
}
