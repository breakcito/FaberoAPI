<?php

namespace App\Modules\Blending\Data;

use App\Shared\Enums\_Generic\EstadoBase;
use App\Shared\Enums\ContabilidadCompra\EstadoComprobanteCompra;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class BlendingData
{
    /**
     * Verificar si la columna `blending.ley_recuperacion` existe en la BD actual.
     * Protege lecturas/escrituras mientras se ejecuta `ejecuta-tu.sql`.
     */
    public static function tiene_columna_ley_recuperacion(): bool
    {
        return Schema::hasColumn('blending', 'ley_recuperacion');
    }

    /**
     * Resolver el ID de la empresa Fabero por defecto (`id = 1` o búsqueda por `%Fabero%`).
     */
    public static function obtener_id_empresa_fabero(): ?int
    {
        $porId = DB::table('empresa')->where('id', 1)->first(['id', 'razon_social']);
        if ($porId && stripos((string) $porId->razon_social, 'fabero') !== false) {
            return (int) $porId->id;
        }

        $porNombre = DB::table('empresa')
            ->where('razon_social', 'LIKE', '%Fabero%')
            ->orderBy('id', 'asc')
            ->first(['id']);
        if ($porNombre) {
            return (int) $porNombre->id;
        }

        return $porId ? (int) $porId->id : null;
    }

    /**
     * Resolver el `id_empresa` de un lote o reblending.
     */
    public static function resolver_empresa_item(?int $idLoteMineral, ?int $idReblending): ?int
    {
        if ($idLoteMineral !== null && $idLoteMineral > 0) {
            $row = DB::table('lote_mineral')->where('id', $idLoteMineral)->first(['id_empresa']);
            if ($row && isset($row->id_empresa) && $row->id_empresa !== null) {
                return (int) $row->id_empresa;
            }

            return null;
        }

        if ($idReblending !== null && $idReblending > 0) {
            $blending = DB::table('blending')->where('id', $idReblending)->first(['id_empresa']);
            if ($blending && isset($blending->id_empresa) && $blending->id_empresa !== null) {
                return (int) $blending->id_empresa;
            }

            $primerDetalle = DB::table('blending_detalle')
                ->where('id_blending', $idReblending)
                ->whereNotNull('id_lote_mineral')
                ->orderBy('id', 'asc')
                ->first(['id_lote_mineral']);
            if ($primerDetalle && $primerDetalle->id_lote_mineral !== null) {
                $lote = DB::table('lote_mineral')->where('id', $primerDetalle->id_lote_mineral)->first(['id_empresa']);
                if ($lote && isset($lote->id_empresa) && $lote->id_empresa !== null) {
                    return (int) $lote->id_empresa;
                }
            }
        }

        return null;
    }

    /**
     * Obtener el máximo `numero_particion` registrado para un lote o reblending.
     */
    public static function get_max_numero_particion(?int $idLoteMineral, ?int $idReblending): ?int
    {
        $query = DB::table('blending_detalle');
        if ($idLoteMineral !== null) {
            $query->where('id_lote_mineral', $idLoteMineral);
        } else {
            $query->where('id_reblending', $idReblending);
        }

        $max = $query->max('numero_particion');

        return $max !== null ? (int) $max : null;
    }

    /**
     * Verificar si un blending está referenciado en algún despacho no anulado.
     */
    public static function esta_usado_en_despacho(int $idBlending): bool
    {
        return DB::table('despacho_detalle as dd')
            ->join('despacho as d', 'd.id', '=', 'dd.id_despacho')
            ->where('dd.id_blending', $idBlending)
            ->where('d.es_anulado', 0)
            ->exists();
    }

    /**
     * Obtener mapa de IDs de blendings usados en despachos no anulados.
     *
     * @param  array<int, int>  $idsBlending
     * @return array<int, bool>
     */
    public static function get_map_usados_en_despacho(array $idsBlending): array
    {
        if (empty($idsBlending)) {
            return [];
        }

        $rows = DB::table('despacho_detalle as dd')
            ->join('despacho as d', 'd.id', '=', 'dd.id_despacho')
            ->whereIn('dd.id_blending', $idsBlending)
            ->where('d.es_anulado', 0)
            ->distinct()
            ->pluck('dd.id_blending')
            ->all();

        $map = [];
        foreach ($rows as $id) {
            $map[(int) $id] = true;
        }

        return $map;
    }

    /**
     * Obtener pares `(id_lote_mineral, id_reblending)` actuales de un blending.
     *
     * @return array<int, array{id_lote_mineral: int|null, id_reblending: int|null}>
     */
    public static function get_origenes_detalle_blending(int $idBlending): array
    {
        return DB::table('blending_detalle')
            ->where('id_blending', $idBlending)
            ->get(['id_lote_mineral', 'id_reblending'])
            ->map(fn ($d) => [
                'id_lote_mineral' => $d->id_lote_mineral !== null ? (int) $d->id_lote_mineral : null,
                'id_reblending' => $d->id_reblending !== null ? (int) $d->id_reblending : null,
            ])
            ->all();
    }

    /**
     * Calcular la `ley_recuperacion` ponderada por TMS de un blending a partir
     * de sus detalles (seguro contra ciclos y compatible cuando la columna
     * `blending.ley_recuperacion` aún no existe).
     *
     * @param  array<int, bool>  $visitados
     * @param  array<int, float>  $memo
     */
    public static function calcular_ley_recuperacion_blending(
        int $idBlending,
        ?bool $hasColumn = null,
        array &$visitados = [],
        array &$memo = [],
    ): float {
        if (isset($memo[$idBlending])) {
            return $memo[$idBlending];
        }
        if (isset($visitados[$idBlending])) {
            return 0.0;
        }
        $visitados[$idBlending] = true;

        $hasCol = $hasColumn ?? self::tiene_columna_ley_recuperacion();
        if ($hasCol) {
            $val = DB::table('blending')->where('id', $idBlending)->value('ley_recuperacion');
            if ($val !== null) {
                $memo[$idBlending] = (float) $val;
                unset($visitados[$idBlending]);

                return $memo[$idBlending];
            }
        }

        $detalles = DB::table('blending_detalle as bd')
            ->leftJoin('lote_mineral as lm', function ($join) {
                $join->on('lm.id', '=', 'bd.id_lote_mineral')
                    ->where(function ($q) {
                        $q->whereNull('lm.estado')
                            ->orWhere('lm.estado', '<>', EstadoBase::Eliminado->value);
                    });
            })
            ->leftJoin('blending as b2', 'b2.id', '=', 'bd.id_reblending')
            ->where('bd.id_blending', $idBlending)
            ->get([
                'bd.id_lote_mineral',
                'bd.id_reblending',
                'bd.peso_tomado',
                DB::raw('COALESCE(lm.ley_humedad, b2.ley_humedad, 0) AS ley_humedad'),
                DB::raw('COALESCE(lm.ley_recuperacion, 0) AS lote_ley_recuperacion'),
            ]);

        $totalTMS = 0.0;
        $sumRecTMS = 0.0;

        foreach ($detalles as $d) {
            $pesoTomado = (float) $d->peso_tomado;
            $leyHumedad = (float) $d->ley_humedad;
            $tms = $pesoTomado * (1 - $leyHumedad / 100);

            $rec = $d->id_lote_mineral !== null
                ? (float) $d->lote_ley_recuperacion
                : ($d->id_reblending !== null
                    ? self::calcular_ley_recuperacion_blending((int) $d->id_reblending, $hasCol, $visitados, $memo)
                    : 0.0);

            $totalTMS += $tms;
            $sumRecTMS += ($tms * $rec);
        }

        $resultado = $totalTMS > 0 ? round($sumRecTMS / $totalTMS, 3) : 0.0;
        $memo[$idBlending] = $resultado;
        unset($visitados[$idBlending]);

        return $resultado;
    }

    /**
     * Obtener lista de lotes y blendings disponibles para realizar mezclas.
     *
     * Criterios para LOTES (1 fila por lote):
     *  - `lote_mineral.esta_valorizado = 1` y comprobante de compra NO anulado.
     *  - `lote_mineral.esta_validado = 1`.
     *  - La `guia` asociada (vía `lote_guia.id_guia`) no debe estar anulada.
     *  - Si el lote tiene particiones activas, TODAS deben estar validadas.
     *  - Si `lote_guia` apunta a una partición, esta debe estar activa y validada.
     *
     * Criterios para BLENDINGS:
     *  - `peso_actual > 0`.
     *
     * @return array<int, object>
     */
    public static function get_disponibles(?int $idProveedor = null, ?int $idEmpresa = null): array
    {
        $hasLeyRecuperacion = self::tiene_columna_ley_recuperacion();

        $sqlLotes = '
            SELECT
                lm.id AS id_lote_mineral,
                NULL AS id_reblending,
                "lote" AS tipo_origen,
                lm.correlativo AS codigo,
                lm.correlativo AS correlativo_origen,
                lm.id_empresa,
                emp.razon_social AS empresa_nombre,
                p.id AS id_proveedor,
                p.razon_social AS proveedor_nombre,
                COALESCE(lm.peso_actual, lm.peso_neto) AS tmh_disponible,
                COALESCE(lm.ley_humedad, 0) AS ley_humedad,
                COALESCE(lm.ley_oro, 0) AS ley_oro,
                COALESCE(lm.ley_plata, 0) AS ley_plata,
                COALESCE(lm.ley_recuperacion, 0) AS ley_recuperacion
            FROM lote_guia lg
            INNER JOIN lote_mineral lm ON lm.id = COALESCE(
                lg.id_lote_mineral,
                (SELECT id_lote_mineral FROM particion_lote_mineral WHERE id = lg.id_particion_lote_mineral)
            ) AND (lm.estado IS NULL OR lm.estado <> :estado_lote_no_eliminado)
            LEFT JOIN guia g ON g.id = lg.id_guia
            LEFT JOIN empresa emp ON emp.id = lm.id_empresa
            INNER JOIN proveedor p ON p.id = lm.id_proveedor_minero
            INNER JOIN valorizacion_compramineral_detalle vcd ON vcd.id_lote_mineral = lm.id
            INNER JOIN valorizacion_compra vc ON vc.id = vcd.id_valorizacion_compra
            INNER JOIN comprobante_compra cc ON cc.id_valorizacion_compra = vc.id
            WHERE cc.estado <> :estado_comprobante_anulado
              AND lm.esta_valorizado = 1
              AND lm.esta_validado = 1
              AND COALESCE(lm.peso_actual, lm.peso_neto) > 0
              AND COALESCE(g.estado, "Activo") <> "Anulado"
              AND NOT EXISTS (
                  SELECT 1
                  FROM particion_lote_mineral plm_check
                  WHERE plm_check.id_lote_mineral = lm.id
                    AND plm_check.estado = "Activo"
                    AND plm_check.esta_validado = 0
              )
              AND (
                  lg.id_particion_lote_mineral IS NULL
                  OR EXISTS (
                      SELECT 1
                      FROM particion_lote_mineral plm
                      WHERE plm.id = lg.id_particion_lote_mineral
                        AND plm.estado = "Activo"
                        AND plm.esta_validado = 1
                  )
              )
        ';

        $params = [
            'estado_lote_no_eliminado' => EstadoBase::Eliminado->value,
            'estado_comprobante_anulado' => EstadoComprobanteCompra::Anulado->value,
        ];
        if ($idProveedor !== null) {
            $sqlLotes .= ' AND lm.id_proveedor_minero = :id_proveedor';
            $params['id_proveedor'] = $idProveedor;
        }

        if ($idEmpresa !== null) {
            $sqlLotes .= ' AND lm.id_empresa = :id_empresa';
            $params['id_empresa'] = $idEmpresa;
        }

        $sqlLotes .= '
            GROUP BY lm.id, lm.correlativo, lm.id_empresa, emp.razon_social,
                     p.id, p.razon_social, lm.peso_actual, lm.peso_neto,
                     lm.ley_humedad, lm.ley_oro, lm.ley_plata, lm.ley_recuperacion
        ';

        $selectRecBlending = $hasLeyRecuperacion
            ? 'COALESCE(b.ley_recuperacion, 0) AS ley_recuperacion'
            : 'NULL AS ley_recuperacion';

        $sqlBlendings = "
            SELECT
                NULL AS id_lote_mineral,
                b.id AS id_reblending,
                \"blending\" AS tipo_origen,
                b.correlativo AS codigo,
                b.correlativo AS correlativo_origen,
                b.id_empresa,
                emp.razon_social AS empresa_nombre,
                NULL AS id_proveedor,
                \"Blending\" AS proveedor_nombre,
                b.peso_actual AS tmh_disponible,
                COALESCE(b.ley_humedad, 0) AS ley_humedad,
                COALESCE(b.ley_oro, 0) AS ley_oro,
                COALESCE(b.ley_plata, 0) AS ley_plata,
                {$selectRecBlending}
            FROM blending b
            LEFT JOIN empresa emp ON emp.id = b.id_empresa
            WHERE b.peso_actual > 0
        ";

        $paramsBlendings = [];
        if ($idEmpresa !== null) {
            $sqlBlendings .= ' AND b.id_empresa = :id_empresa_blending';
            $paramsBlendings['id_empresa_blending'] = $idEmpresa;
        }

        $items = array_merge(
            DB::select($sqlLotes, $params),
            DB::select($sqlBlendings, $paramsBlendings)
        );

        $visitados = [];
        $memoRec = [];

        foreach ($items as $r) {
            $r->id_lote_mineral = $r->id_lote_mineral !== null ? (int) $r->id_lote_mineral : null;
            $r->id_reblending = $r->id_reblending !== null ? (int) $r->id_reblending : null;
            $r->id_empresa = isset($r->id_empresa) && $r->id_empresa !== null ? (int) $r->id_empresa : null;
            $r->id_proveedor = $r->id_proveedor !== null ? (int) $r->id_proveedor : null;
            $r->tmh_disponible = (float) $r->tmh_disponible;
            $r->ley_humedad = (float) $r->ley_humedad;
            $r->ley_oro = (float) $r->ley_oro;
            $r->ley_plata = (float) $r->ley_plata;
            if ($r->tipo_origen === 'blending' && $r->ley_recuperacion === null && $r->id_reblending !== null) {
                $r->ley_recuperacion = self::calcular_ley_recuperacion_blending(
                    $r->id_reblending,
                    $hasLeyRecuperacion,
                    $visitados,
                    $memoRec
                );
            } else {
                $r->ley_recuperacion = (float) ($r->ley_recuperacion ?? 0);
            }
            $r->tms_disponible = round($r->tmh_disponible * (1 - $r->ley_humedad / 100), 2);
        }

        return $items;
    }

    /**
     * Listar todos los blendings registrados (o uno específico por ID).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function get_blendings(?string $fechaInicio = null, ?string $fechaFin = null, ?int $id = null): array
    {
        $hasLeyRecuperacion = self::tiene_columna_ley_recuperacion();
        $selectLeyRec = $hasLeyRecuperacion ? 'b.ley_recuperacion' : 'NULL AS ley_recuperacion';
        $selectLeyRecRebl = $hasLeyRecuperacion ? 'b2.ley_recuperacion' : 'NULL';

        $sql = "
            SELECT
                b.id,
                b.id_empleado_registro,
                b.id_empleado_confirma,
                b.id_empresa,
                b.correlativo,
                b.numero_correlativo,
                b.fecha_hora_blending,
                b.fecha_hora_confirmacion,
                b.esta_confirmado,
                b.evidencias,
                b.observacion,
                b.notas,
                b.peso_neto,
                b.peso_actual,
                b.ley_oro,
                b.ley_plata,
                b.ley_humedad,
                {$selectLeyRec},
                b.log_cambios,
                b.created_at,
                CONCAT(p.nombre, \" \", p.apellido) AS empleado_registro_nombre,
                CONCAT(pc.nombre, \" \", pc.apellido) AS empleado_confirma_nombre
            FROM blending b
            LEFT JOIN empleado p ON p.id = b.id_empleado_registro
            LEFT JOIN empleado pc ON pc.id = b.id_empleado_confirma
            WHERE 1=1
        ";

        $params = [];
        if ($id !== null) {
            $sql .= ' AND b.id = :id_blending_filtro';
            $params['id_blending_filtro'] = $id;
        }
        if ($fechaInicio) {
            $sql .= ' AND DATE(b.fecha_hora_blending) >= :fecha_inicio';
            $params['fecha_inicio'] = $fechaInicio;
        }
        if ($fechaFin) {
            $sql .= ' AND DATE(b.fecha_hora_blending) <= :fecha_fin';
            $params['fecha_fin'] = $fechaFin;
        }

        $sql .= ' ORDER BY b.id DESC';

        $rows = DB::select($sql, $params);
        if (empty($rows)) {
            return [];
        }

        $idsBlending = array_map(fn ($r) => (int) $r->id, $rows);
        $usadosMap = self::get_map_usados_en_despacho($idsBlending);

        $detallesSql = "
            SELECT
                bd.id,
                bd.id_blending,
                bd.id_lote_mineral,
                bd.id_reblending,
                bd.peso_actual,
                bd.peso_tomado,
                bd.numero_particion,
                bd.created_at,
                COALESCE(lm.correlativo, b2.correlativo, \"\") AS codigo,
                COALESCE(lm.correlativo, b2.correlativo, \"\") AS correlativo_origen,
                COALESCE(p.razon_social, \"Blending\") AS proveedor_nombre,
                COALESCE(lm.ley_humedad, b2.ley_humedad, 0) AS ley_humedad,
                COALESCE(lm.ley_oro, b2.ley_oro, 0) AS ley_oro,
                COALESCE(lm.ley_plata, b2.ley_plata, 0) AS ley_plata,
                COALESCE(lm.ley_recuperacion, {$selectLeyRecRebl}) AS ley_recuperacion
            FROM blending_detalle bd
            LEFT JOIN lote_mineral lm ON lm.id = bd.id_lote_mineral AND (lm.estado IS NULL OR lm.estado <> :estado_lote_no_eliminado)
            LEFT JOIN proveedor p ON p.id = lm.id_proveedor_minero
            LEFT JOIN blending b2 ON b2.id = bd.id_reblending
            WHERE bd.id_blending IN (".implode(',', array_map('intval', $idsBlending)).')
            ORDER BY bd.id ASC
        ';

        $todosDetalles = DB::select($detallesSql, [
            'estado_lote_no_eliminado' => EstadoBase::Eliminado->value,
        ]);

        $detallesPorBlending = [];
        $visitados = [];
        $memoRec = [];

        foreach ($todosDetalles as $d) {
            $d->id = (int) $d->id;
            $d->id_blending = (int) $d->id_blending;
            $d->id_lote_mineral = $d->id_lote_mineral !== null ? (int) $d->id_lote_mineral : null;
            $d->id_reblending = $d->id_reblending !== null ? (int) $d->id_reblending : null;
            $d->peso_actual = (float) $d->peso_actual;
            $d->peso_tomado = (float) $d->peso_tomado;
            $d->numero_particion = $d->numero_particion !== null ? (int) $d->numero_particion : null;
            $d->ley_humedad = (float) $d->ley_humedad;
            $d->ley_oro = (float) $d->ley_oro;
            $d->ley_plata = (float) $d->ley_plata;
            if ($d->ley_recuperacion === null && $d->id_reblending !== null) {
                $d->ley_recuperacion = self::calcular_ley_recuperacion_blending(
                    $d->id_reblending,
                    $hasLeyRecuperacion,
                    $visitados,
                    $memoRec
                );
            } else {
                $d->ley_recuperacion = (float) ($d->ley_recuperacion ?? 0);
            }
            $d->tms_tomado = round($d->peso_tomado * (1 - $d->ley_humedad / 100), 2);
            $detallesPorBlending[$d->id_blending][] = $d;
        }

        $result = [];

        foreach ($rows as $r) {
            $idBlending = (int) $r->id;
            $detalles = $detallesPorBlending[$idBlending] ?? [];

            if ($hasLeyRecuperacion && $r->ley_recuperacion !== null) {
                $leyRecuperacion = (float) $r->ley_recuperacion;
            } else {
                $totalTMS = 0.0;
                $sumRecTMS = 0.0;
                foreach ($detalles as $d) {
                    $tms = $d->peso_tomado * (1 - $d->ley_humedad / 100);
                    $totalTMS += $tms;
                    $sumRecTMS += ($tms * $d->ley_recuperacion);
                }
                $leyRecuperacion = $totalTMS > 0 ? round($sumRecTMS / $totalTMS, 3) : 0.0;
            }

            $evidencias = $r->evidencias;
            while (is_string($evidencias)) {
                $decoded = json_decode($evidencias, true);
                if (json_last_error() !== JSON_ERROR_NONE) {
                    break;
                }
                $evidencias = $decoded;
            }

            $evidenciasFormateadas = [];
            if (is_array($evidencias)) {
                foreach ($evidencias as $item) {
                    if (is_array($item) && isset($item['url'])) {
                        $evidenciasFormateadas[] = [
                            'url' => (string) $item['url'],
                            'path_relativo' => (string) ($item['path_relativo'] ?? $item['url']),
                            'nombre_original' => isset($item['nombre_original']) ? (string) $item['nombre_original'] : pathinfo((string) $item['url'], PATHINFO_FILENAME),
                            'extension' => isset($item['extension']) ? (string) $item['extension'] : pathinfo((string) $item['url'], PATHINFO_EXTENSION),
                        ];
                    } elseif (is_string($item) && ! empty($item)) {
                        $evidenciasFormateadas[] = [
                            'url' => $item,
                            'path_relativo' => $item,
                            'nombre_original' => pathinfo($item, PATHINFO_FILENAME) ?: 'Evidencia',
                            'extension' => pathinfo($item, PATHINFO_EXTENSION) ?: 'jpg',
                        ];
                    }
                }
            }

            $logCambios = $r->log_cambios;
            while (is_string($logCambios)) {
                $decoded = json_decode($logCambios, true);
                if (json_last_error() !== JSON_ERROR_NONE) {
                    break;
                }
                $logCambios = $decoded;
            }

            $result[] = [
                'id' => $idBlending,
                'id_empleado_registro' => (int) $r->id_empleado_registro,
                'id_empleado_confirma' => $r->id_empleado_confirma !== null ? (int) $r->id_empleado_confirma : null,
                'id_empresa' => $r->id_empresa !== null ? (int) $r->id_empresa : null,
                'empleado_registro_nombre' => $r->empleado_registro_nombre ?? 'Sistema',
                'empleado_confirma_nombre' => $r->empleado_confirma_nombre ?: null,
                'correlativo' => $r->correlativo,
                'numero_correlativo' => $r->numero_correlativo,
                'fecha_hora_blending' => $r->fecha_hora_blending,
                'fecha_hora_confirmacion' => $r->fecha_hora_confirmacion,
                'esta_confirmado' => (bool) ($r->esta_confirmado ?? false),
                'usado_en_despacho' => isset($usadosMap[$idBlending]),
                'evidencias' => $evidenciasFormateadas,
                'observacion' => $r->observacion,
                'notas' => $r->notas,
                'peso_neto' => (float) $r->peso_neto,
                'peso_actual' => (float) $r->peso_actual,
                'ley_oro' => (float) $r->ley_oro,
                'ley_plata' => (float) $r->ley_plata,
                'ley_humedad' => (float) $r->ley_humedad,
                'ley_recuperacion' => $leyRecuperacion,
                'log_cambios' => is_array($logCambios) ? $logCambios : [],
                'created_at' => $r->created_at,
                'detalles' => $detalles,
            ];
        }

        return $result;
    }

    /**
     * Obtener un blending individual por su ID.
     */
    public static function get_blending_by_id(int $id): ?object
    {
        $items = self::get_blendings(null, null, $id);

        return ! empty($items) ? (object) $items[0] : null;
    }

    /**
     * Obtener lista de detalles de un blending por su ID.
     *
     * @return array<int, object>
     */
    public static function get_detalles_by_blending_id(int $idBlending): array
    {
        $blending = self::get_blending_by_id($idBlending);
        if (! $blending || ! isset($blending->detalles) || ! is_array($blending->detalles)) {
            return [];
        }

        return array_map(fn ($d) => is_object($d) ? $d : (object) $d, $blending->detalles);
    }
}
