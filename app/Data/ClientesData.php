<?php

namespace App\Data;

use App\Models\Cliente;
use App\Shared\Enums\_Generic\EstadoBase;
use App\Shared\Enums\_Generic\TipoPuntoGuia;
use Illuminate\Support\Facades\DB;

class ClientesData
{
    /**
     * Listado auxiliar de clientes con filtros opcionales.
     *
     * @return array<int, object>
     */
    public static function get_clientes(
        ?int $id_cliente = null,
        ?EstadoBase $estado = null,
        ?bool $para_venta_mineral = null,
        ?string $busqueda = null,
        ?bool $con_cuentas = null,
        ?bool $con_puntos_llegada = null
    ): array {
        $sql = '
        SELECT
            c.id AS id_cliente,
            c.id,
            c.ruc,
            c.razon_social,
            c.direccion,
            c.telefono,
            c.correo,
            c.para_venta_mineral,
            c.estado
        FROM cliente c
        WHERE 1 = 1
        ';

        $params = [];

        if ($id_cliente !== null) {
            $sql .= ' AND c.id = :id_cliente';
            $params['id_cliente'] = $id_cliente;

            $row = DB::selectOne($sql, $params);
            if (! $row) {
                return [];
            }
            $row->id_cliente = (int) $row->id_cliente;
            $row->id = (int) $row->id;
            $row->para_venta_mineral = (bool) $row->para_venta_mineral;

            return [$row];
        }

        if ($estado !== null) {
            $sql .= ' AND c.estado = :estado';
            $params['estado'] = $estado->value;
        }

        if ($para_venta_mineral !== null) {
            $sql .= ' AND c.para_venta_mineral = :para_venta_mineral';
            $params['para_venta_mineral'] = $para_venta_mineral ? 1 : 0;
        }

        if ($busqueda !== null && trim($busqueda) !== '') {
            $sql .= ' AND (c.razon_social LIKE :busqueda_rs OR c.ruc LIKE :busqueda_ruc)';
            $term = '%'.trim($busqueda).'%';
            $params['busqueda_rs'] = $term;
            $params['busqueda_ruc'] = $term;
        }

        if ($con_cuentas !== null) {
            $subCuentas = 'SELECT 1 FROM cuenta_bancaria_cliente cb WHERE cb.id_cliente = c.id AND cb.estado = :estado_cb';
            $sql .= $con_cuentas ? " AND EXISTS ({$subCuentas})" : " AND NOT EXISTS ({$subCuentas})";
            $params['estado_cb'] = EstadoBase::Activo->value;
        }

        if ($con_puntos_llegada !== null) {
            $subPuntos = 'SELECT 1 FROM punto_guia pg WHERE pg.id_cliente = c.id AND pg.tipo = :tipo_llegada AND pg.estado = :estado_pg';
            $sql .= $con_puntos_llegada ? " AND EXISTS ({$subPuntos})" : " AND NOT EXISTS ({$subPuntos})";
            $params['tipo_llegada'] = TipoPuntoGuia::Llegada->value;
            $params['estado_pg'] = EstadoBase::Activo->value;
        }

        $sql .= ' ORDER BY c.razon_social ASC';

        $rows = DB::select($sql, $params);
        foreach ($rows as $row) {
            $row->id_cliente = (int) $row->id_cliente;
            $row->id = (int) $row->id;
            $row->para_venta_mineral = (bool) $row->para_venta_mineral;
        }

        return $rows;
    }

    /**
     * Verificar si ya existe un cliente registrado con el RUC indicado.
     */
    public static function existe_ruc(string $ruc): bool
    {
        return Cliente::where('ruc', $ruc)->exists();
    }

    /**
     * Registrar un nuevo cliente.
     *
     * @param  array{
     *   ruc: string,
     *   razon_social: string,
     *   direccion?: string|null,
     *   telefono?: string|null,
     *   correo?: string|null,
     *   para_venta_mineral?: bool|null
     * }  $data
     */
    public static function crear_cliente(array $data): int
    {
        return Cliente::insertGetId([
            'ruc' => $data['ruc'],
            'razon_social' => $data['razon_social'],
            'direccion' => $data['direccion'] ?? null,
            'telefono' => $data['telefono'] ?? null,
            'correo' => $data['correo'] ?? null,
            'para_venta_mineral' => ! empty($data['para_venta_mineral']) ? 1 : 0,
            'estado' => EstadoBase::Activo->value,
        ]);
    }
}
