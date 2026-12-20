<?php

namespace App\Modules\ProgramacionDespachos\Data;

use App\Shared\Enums\_Generic\TipoRemitente;
use Illuminate\Support\Facades\DB;

class GuiaSegundoTramoData
{
    /**
     * Obtener la guía de salida (tabla unificada `guia`) de una recepcion_unidad,
     * o null si no existe activa.
     *
     * @return array<string, mixed>|null
     */
    public static function get_by_distribucion(int $idRecepcionUnidad): ?array
    {
        $row = DB::selectOne(
            "SELECT g.*, CONCAT(emp.nombre, ' ', emp.apellido) AS empleado_registro_nombre,
                    pg.direccion AS punto_destino_direccion
             FROM guia g
             LEFT JOIN empleado emp ON emp.id = g.id_empleado_registro
             LEFT JOIN punto_guia pg ON pg.id = g.id_punto_destino
             WHERE g.id_recepcion_unidad = :id
               AND g.momento = 'Salida'
               AND g.estado NOT IN ('Eliminado', 'Anulado')
             ORDER BY g.id DESC
             LIMIT 1",
            ['id' => $idRecepcionUnidad],
        );

        if (! $row) {
            return null;
        }

        return self::hydrate($row);
    }

    /**
     * Obtener una guía de salida por su ID.
     *
     * @return array<string, mixed>|null
     */
    public static function get_by_id(int $id): ?array
    {
        $row = DB::selectOne(
            "SELECT g.*, CONCAT(emp.nombre, ' ', emp.apellido) AS empleado_registro_nombre,
                    pg.direccion AS punto_destino_direccion
             FROM guia g
             LEFT JOIN empleado emp ON emp.id = g.id_empleado_registro
             LEFT JOIN punto_guia pg ON pg.id = g.id_punto_destino
             WHERE g.id = :id
               AND g.momento = 'Salida'
             LIMIT 1",
            ['id' => $id],
        );

        if (! $row) {
            return null;
        }

        return self::hydrate($row);
    }

    /**
     * Obtener datos del despacho asociado a una recepcion_unidad (defaults de empresa emisora y punto destino).
     *
     * @return array{id_despacho: int, id_empresa: ?int, id_cliente: ?int, id_punto_destino: ?int}|null
     */
    public static function get_contexto_recepcion_unidad(int $idRecepcionUnidad): ?array
    {
        $row = DB::selectOne(
            'SELECT d.id AS id_despacho, d.id_empresa, d.id_cliente, d.id_punto_destino
             FROM recepcion_unidad ru
             INNER JOIN despacho d ON d.id = ru.id_despacho
             WHERE ru.id = :id
               AND ru.id_despacho IS NOT NULL
             LIMIT 1',
            ['id' => $idRecepcionUnidad],
        );

        if (! $row) {
            return null;
        }

        return [
            'id_despacho' => (int) $row->id_despacho,
            'id_empresa' => $row->id_empresa !== null ? (int) $row->id_empresa : null,
            'id_cliente' => $row->id_cliente !== null ? (int) $row->id_cliente : null,
            'id_punto_destino' => $row->id_punto_destino !== null ? (int) $row->id_punto_destino : null,
        ];
    }

    /**
     * Insertar una nueva guía de salida en la tabla unificada `guia`.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function insertar(array $payload): int
    {
        return (int) DB::table('guia')->insertGetId($payload);
    }

    /**
     * Actualizar campos de una guía de salida.
     *
     * @param  array<string, mixed>  $updates
     */
    public static function update(int $id, array $updates): bool
    {
        return DB::table('guia')->where('id', $id)->update($updates) >= 0;
    }

    /**
     * Cambiar el estado de una guía (usado para anular).
     */
    public static function update_estado(int $id, string $estado): bool
    {
        return DB::table('guia')
            ->where('id', $id)
            ->update(['estado' => $estado]) > 0;
    }

    /**
     * Normaliza los tipos del row y decodifica JSON.
     *
     * @return array<string, mixed>
     */
    private static function hydrate(object $row): array
    {
        $row->id = (int) $row->id;
        $row->id_recepcion_unidad = $row->id_recepcion_unidad !== null ? (int) $row->id_recepcion_unidad : null;
        $row->id_empleado_registro = $row->id_empleado_registro !== null ? (int) $row->id_empleado_registro : null;
        $row->id_punto_origen = $row->id_punto_origen !== null ? (int) $row->id_punto_origen : null;
        $row->id_punto_destino = $row->id_punto_destino !== null ? (int) $row->id_punto_destino : null;
        $row->id_empresa_emisora = $row->id_empresa_emisora !== null ? (int) $row->id_empresa_emisora : null;
        $row->id_cliente_emisor = $row->id_cliente_emisor !== null ? (int) $row->id_cliente_emisor : null;
        $row->id_proveedor_emisor = $row->id_proveedor_emisor !== null ? (int) $row->id_proveedor_emisor : null;
        $row->peso_guia_remision = $row->peso_guia_remision !== null ? (float) $row->peso_guia_remision : 0.0;
        $row->peso_vehicular_total = $row->peso_vehicular_total !== null ? (float) $row->peso_vehicular_total : 0.0;
        $row->con_no_conformidad = (bool) ($row->con_no_conformidad ?? false);
        $row->sin_guia_transportista = (bool) ($row->sin_guia_transportista ?? false);

        // Campos derivados para compatibilidad con el modal del frontend.
        $row->id_remitente = $row->id_cliente_emisor ?? $row->id_empresa_emisora ?? null;
        $row->tipo_remitente = $row->id_cliente_emisor !== null
            ? TipoRemitente::PlantaDestino->value
            : ($row->id_empresa_emisora !== null ? TipoRemitente::Empresa->value : null);

        $documentosRaw = $row->documentos ?? null;
        $row->documentos = is_string($documentosRaw) && $documentosRaw !== ''
            ? (json_decode($documentosRaw, true) ?: null)
            : (is_array($documentosRaw) ? $documentosRaw : null);

        // La tabla unificada `guia` no posee columna `log_cambios`.
        $row->log_cambios = [];

        return (array) $row;
    }
}
