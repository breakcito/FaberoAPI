<?php

namespace App\Modules\Muestreo\Data;

use App\Shared\Enums\_Generic\EstadoBase;
use App\Shared\Enums\_Generic\EstadoPesaje;
use Illuminate\Support\Facades\DB;

class MuestreoData
{
    /**
     * Lotes pendientes de muestreo.
     *
     * Se lista el LOTE PADRE: cuando tiene particiones, estas van englobadas
     * en la fila del padre (columna "Particiones") y se confirman junto con él.
     *
     * Un lote entra al muestreo mientras no se le haya confirmado:
     *  - `con_codigo_temporal = 1` (nace así en TODOS los lotes: significa
     *    "pendiente de muestreo"), o
     *  - `muestreo_confirmado = 0`.
     *
     * Se listan todos los lotes activos que cumplan el filtro de fechas.
     *
     * @param  array{fecha_inicio?: string|null, fecha_fin?: string|null}  $filtros
     * @return array<int, object>
     */
    public static function get_lotes_pendientes(array $filtros): array
    {
        $params = [
            'estado' => EstadoBase::Activo->value,
        ];

        $filtroFechas = '';
        if (! empty($filtros['fecha_inicio'])) {
            $filtroFechas .= ' AND DATE(%columna_fecha%) >= :fecha_inicio';
            $params['fecha_inicio'] = $filtros['fecha_inicio'];
        }
        if (! empty($filtros['fecha_fin'])) {
            $filtroFechas .= ' AND DATE(%columna_fecha%) <= :fecha_fin';
            $params['fecha_fin'] = $filtros['fecha_fin'];
        }
        $filtroFechas = str_replace('%columna_fecha%', 'lm.created_at', $filtroFechas);

        $sql = self::baseSelectLote().'
        WHERE lm.estado = :estado
        '.$filtroFechas." ORDER BY (CASE WHEN COALESCE(lm.muestreo_confirmado, 0) = 1 AND NOT EXISTS (
            SELECT 1 FROM particion_lote_mineral pp
            INNER JOIN recepcion_unidad ru_pp ON ru_pp.id = pp.id_recepcion_unidad
            WHERE pp.id_lote_mineral = lm.id
              AND pp.estado = 'Activo'
              AND ru_pp.estado_pesaje = 'Pesado'
              AND COALESCE(pp.muestreo_confirmado, 0) = 0
        ) THEN 1 ELSE 0 END) ASC, lm.created_at DESC";

        $candidatos = DB::select($sql, $params);

        // Particiones activas de cada lote (con el estado de pesaje de SU unidad).
        $particionesPorLote = self::get_particiones_por_lote(
            array_map(static fn ($r) => (int) $r->id, $candidatos)
        );

        $results = [];

        foreach ($candidatos as $lote) {
            $particiones = $particionesPorLote[(int) $lote->id] ?? [];

            if (! self::cumpleCriterioMuestreo($lote, $particiones)) {
                continue;
            }

            $results[] = self::hidratarLote($lote, $particiones);
        }

        return $results;
    }

    /**
     * Obtener un lote por id con exactamente el mismo formato que el listado.
     */
    public static function get_lote_by_id(int $idLote): ?object
    {
        $row = DB::selectOne(
            self::baseSelectLote().' WHERE lm.id = :id LIMIT 1',
            ['id' => $idLote]
        );

        if (! $row) {
            return null;
        }

        $particiones = self::get_particiones_de_lote($idLote);

        return self::hidratarLote($row, $particiones);
    }

    private static function baseSelectLote(): string
    {
        return "
        SELECT
            'LOTE' AS tipo_registro,
            lm.id,
            NULL AS id_particion,
            NULL AS particion,
            lm.correlativo,
            lm.correlativo AS correlativo_padre,
            lm.numero_correlativo,
            lm.tipo_producto,
            lm.tipo_mineral,
            lm.con_codigo_temporal,
            lm.muestreo_confirmado,
            lm.peso_inicial,
            lm.peso_final,
            lm.peso_neto,
            lm.estado,
            lm.tiene_particion,
            lm.particionado_desde_balanza,
            lm.id_recepcion_unidad,
            lm.id_proveedor_minero,
            ge.id_punto_origen,
            lm.fecha_muestreo,
            lm.created_at,
            ru.estado_pesaje AS unidad_estado_pesaje,
            ru.tipo_ingreso AS unidad_tipo_ingreso,
            ru.fecha_hora_ingreso,
            v.placa AS vehiculo_placa,
            COALESCE(pr.razon_social, cl.razon_social) AS proveedor_razon_social,
            pg.direccion AS punto_origen_direccion
        FROM lote_mineral lm
        LEFT JOIN recepcion_unidad ru ON ru.id = lm.id_recepcion_unidad
        LEFT JOIN vehiculo v ON v.id = ru.id_vehiculo
        LEFT JOIN proveedor pr ON pr.id = lm.id_proveedor_minero
        LEFT JOIN cliente cl ON cl.id = lm.id_cliente
        LEFT JOIN guia ge ON ge.id = (
            SELECT g2.id
            FROM guia g2
            WHERE g2.id_recepcion_unidad = lm.id_recepcion_unidad
              AND g2.momento = 'Entrada'
              AND (g2.estado IS NULL OR g2.estado != 'Eliminado')
              AND (
                  (lm.id_proveedor_minero IS NOT NULL AND g2.id_proveedor_emisor = lm.id_proveedor_minero)
                  OR (lm.id_cliente IS NOT NULL AND g2.id_cliente_emisor = lm.id_cliente)
                  OR (lm.id_proveedor_minero IS NULL AND lm.id_cliente IS NULL)
                  OR (g2.id_proveedor_emisor IS NULL AND g2.id_cliente_emisor IS NULL)
              )
            ORDER BY
                CASE
                    WHEN lm.id_proveedor_minero IS NOT NULL AND g2.id_proveedor_emisor = lm.id_proveedor_minero THEN 0
                    WHEN lm.id_cliente IS NOT NULL AND g2.id_cliente_emisor = lm.id_cliente THEN 0
                    ELSE 1
                END,
                g2.id ASC
            LIMIT 1
        )
        LEFT JOIN punto_guia pg ON pg.id = ge.id_punto_origen";
    }

    /**
     * Normaliza un lote de mineral al formato expuesto por el módulo de Muestreo.
     *
     * @param  array<int, object>  $particiones
     */
    private static function hidratarLote(object $lote, array $particiones): object
    {
        $lote->tipo_registro = 'LOTE';
        $lote->id_particion = null;
        $lote->particion = null;
        $lote->tipo_ingreso = $lote->unidad_tipo_ingreso ?? ($particiones[0]->unidad_tipo_ingreso ?? null);
        $lote->con_codigo_temporal = (bool) $lote->con_codigo_temporal;
        $lote->muestreo_confirmado = (bool) $lote->muestreo_confirmado;
        $lote->tiene_particion = (bool) $lote->tiene_particion;
        $lote->particionado_desde_balanza = (bool) $lote->particionado_desde_balanza;
        $lote->numero_correlativo = $lote->numero_correlativo !== null
            ? (int) $lote->numero_correlativo
            : null;
        $lote->id_punto_origen = $lote->id_punto_origen !== null
            ? (int) $lote->id_punto_origen
            : null;
        $lote->fecha_muestreo = $lote->fecha_muestreo !== null
            ? (string) $lote->fecha_muestreo
            : null;
        $lote->peso_inicial = $lote->peso_inicial !== null ? (float) $lote->peso_inicial : null;
        $lote->peso_final = $lote->peso_final !== null ? (float) $lote->peso_final : null;
        $lote->peso_neto = $lote->peso_neto !== null ? (float) $lote->peso_neto : null;
        $lote->particiones = $particiones;
        $lote->total_particiones = count($particiones);
        $lote->particiones_pendientes = count(array_filter(
            $particiones,
            static fn ($p) => ! $p->muestreo_confirmado
        ));

        return $lote;
    }

    /**
     * Un lote entra a muestreo cuando:
     *  - ya tiene `muestreo_confirmado = true` (no desaparece aunque se agreguen
     *    nuevas particiones pendientes de pesaje), o
     *  - tiene unidad propia (`id_recepcion_unidad !== null`, con o sin particiones
     *    fuera de balanza) y su unidad está 'Pesado', o
     *  - no tiene unidad propia (particionado desde balanza), tiene particiones
     *    activas y al menos una tiene `estado_pesaje = 'Pesado'`.
     *
     * @param  array<int, object>  $particiones
     */
    private static function cumpleCriterioMuestreo(object $lote, array $particiones): bool
    {
        if ((bool) ($lote->muestreo_confirmado ?? false)) {
            return true;
        }

        if ($lote->id_recepcion_unidad !== null) {
            return ($lote->unidad_estado_pesaje ?? null) === EstadoPesaje::Pesado->value;
        }

        if (empty($particiones)) {
            return false;
        }

        foreach ($particiones as $particion) {
            if (($particion->unidad_estado_pesaje ?? null) === EstadoPesaje::Pesado->value) {
                return true;
            }
        }

        return false;
    }

    /**
     * Particiones activas de varios lotes, indexadas por id de lote.
     *
     * @param  array<int, int>  $idLotes
     * @return array<int, array<int, object>>
     */
    public static function get_particiones_por_lote(array $idLotes): array
    {
        if (empty($idLotes)) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($idLotes), '?'));
        $rows = DB::select(
            "
            SELECT
                plm.id,
                plm.id_lote_mineral,
                plm.particion,
                plm.correlativo,
                plm.peso_inicial,
                plm.peso_neto,
                plm.estado,
                plm.con_codigo_temporal,
                plm.muestreo_confirmado,
                ru.estado_pesaje AS unidad_estado_pesaje,
                ru.tipo_ingreso AS unidad_tipo_ingreso
            FROM particion_lote_mineral plm
            INNER JOIN recepcion_unidad ru ON ru.id = plm.id_recepcion_unidad
            WHERE plm.id_lote_mineral IN ($placeholders)
              AND plm.estado = ?
              AND ru.estado_pesaje = ?
            ORDER BY plm.id_lote_mineral, plm.particion
            ",
            [...$idLotes, EstadoBase::Activo->value, EstadoPesaje::Pesado->value]
        );

        $out = [];
        foreach ($rows as $row) {
            $row->con_codigo_temporal = (bool) $row->con_codigo_temporal;
            $row->muestreo_confirmado = (bool) $row->muestreo_confirmado;
            $row->peso_inicial = $row->peso_inicial !== null ? (float) $row->peso_inicial : null;
            $row->peso_neto = $row->peso_neto !== null ? (float) $row->peso_neto : null;
            $out[(int) $row->id_lote_mineral][] = $row;
        }

        return $out;
    }

    /**
     * Particiones activas de un lote.
     *
     * @return array<int, object>
     */
    public static function get_particiones_de_lote(int $idLote): array
    {
        return self::get_particiones_por_lote([$idLote])[$idLote] ?? [];
    }

    /**
     * Verificar si un correlativo ya está en uso por otro lote (o por las
     * particiones de otro lote). Evita correlativos duplicados al confirmar
     * el muestreo.
     */
    public static function existe_correlativo(string $correlativo, int $idLoteExcluir): bool
    {
        $lote = DB::table('lote_mineral')
            ->where('correlativo', $correlativo)
            ->where('id', '!=', $idLoteExcluir)
            ->where('estado', EstadoBase::Activo->value)
            ->exists();

        if ($lote) {
            return true;
        }

        return DB::table('particion_lote_mineral')
            ->where('correlativo', $correlativo)
            ->whereNotIn('id_lote_mineral', [$idLoteExcluir])
            ->where('estado', EstadoBase::Activo->value)
            ->exists();
    }

    /**
     * Actualizar campos de un lote de mineral.
     *
     * @param  array<string, mixed>  $campos
     */
    public static function actualizar_lote(int $idLote, array $campos): void
    {
        DB::table('lote_mineral')
            ->where('id', $idLote)
            ->update($campos);
    }

    /**
     * Actualizar el correlativo de una partición.
     */
    public static function actualizar_correlativo_particion(int $idParticion, string $correlativo): void
    {
        DB::table('particion_lote_mineral')
            ->where('id', $idParticion)
            ->update([
                'correlativo' => $correlativo,
            ]);
    }

    /**
     * Realinear el correlativo de TODAS las particiones activas de un lote
     * (incluidas las aún no pesadas) al correlativo del padre.
     */
    public static function actualizar_correlativos_particiones(int $idLote, string $correlativoPadre): void
    {
        $particiones = DB::table('particion_lote_mineral')
            ->where('id_lote_mineral', $idLote)
            ->where('estado', EstadoBase::Activo->value)
            ->get(['id', 'particion']);

        foreach ($particiones as $p) {
            self::actualizar_correlativo_particion((int) $p->id, $correlativoPadre.'-'.$p->particion);
        }
    }

    /**
     * Marcar una partición específica como muestreada y sin código temporal.
     */
    public static function confirmar_particion(int $idParticion): void
    {
        DB::table('particion_lote_mineral')
            ->where('id', $idParticion)
            ->update([
                'con_codigo_temporal' => false,
                'muestreo_confirmado' => true,
            ]);
    }

    /**
     * Marcar como muestreadas las particiones activas de un lote cuya unidad
     * ya tenga `estado_pesaje = 'Pesado'`.
     */
    public static function confirmar_todas_particiones(int $idLote): void
    {
        DB::table('particion_lote_mineral')
            ->join('recepcion_unidad as ru', 'ru.id', '=', 'particion_lote_mineral.id_recepcion_unidad')
            ->where('particion_lote_mineral.id_lote_mineral', $idLote)
            ->where('particion_lote_mineral.estado', EstadoBase::Activo->value)
            ->where('ru.estado_pesaje', EstadoPesaje::Pesado->value)
            ->update([
                'particion_lote_mineral.con_codigo_temporal' => false,
                'particion_lote_mineral.muestreo_confirmado' => true,
            ]);
    }

    /**
     * Contar particiones activas de un lote aún pendientes de confirmación.
     */
    public static function contar_particiones_pendientes(int $idLote): int
    {
        return DB::table('particion_lote_mineral')
            ->where('id_lote_mineral', $idLote)
            ->where('estado', EstadoBase::Activo->value)
            ->where('muestreo_confirmado', false)
            ->count();
    }
}
