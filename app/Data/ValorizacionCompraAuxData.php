<?php

namespace App\Data;

use App\Models\CondicionComercialProveedor;
use App\Shared\Enums\_Generic\ElementoQuimicoValorizacion;
use App\Shared\Enums\_Generic\EstadoAnticipoProveedor;
use App\Shared\Enums\_Generic\EstadoBase;
use App\Shared\Enums\ValorizacionCompra\EstadoValorizacionCompra;
use Illuminate\Support\Facades\DB;

class ValorizacionCompraAuxData
{
    /**
     * Obtener listado de proveedores que poseen lotes elegibles para valorización
     * (validados, no valorizados, con valor comercial definido y guías activas completas).
     */
    public static function get_proveedores_con_lotes(): array
    {
        $estadoEliminado = EstadoBase::Eliminado->value;
        $estadoActivo = EstadoBase::Activo->value;
        $estadoPropuesta = EstadoValorizacionCompra::Propuesta->value;
        $estadoAprobado = EstadoValorizacionCompra::Aprobado->value;

        $sql = '
            SELECT DISTINCT
                p.id,
                p.id AS id_proveedor,
                p.tipo_entidad,
                p.dni,
                p.ruc,
                IFNULL(p.ruc, p.dni) AS documento,
                p.razon_social,
                p.direccion,
                p.telefono,
                p.correo,
                p.estado
            FROM proveedor p
            INNER JOIN lote_mineral lm ON lm.id_proveedor_minero = p.id
            WHERE (lm.estado IS NULL OR lm.estado <> :estado_eliminado)
              AND lm.esta_validado = 1
              AND COALESCE(lm.esta_valorizado, 0) = 0
              AND lm.con_valor_comercial IS NOT NULL
              AND COALESCE(lm.peso_neto, 0) > 0
              AND (
                  (
                      COALESCE(lm.tiene_particion, 0) = 0
                      AND EXISTS (
                          SELECT 1
                          FROM lote_guia lg
                          INNER JOIN guia g ON g.id = lg.id_guia
                          WHERE lg.id_lote_mineral = lm.id
                            AND g.estado = :estado_guia_directa
                      )
                  )
                  OR
                  (
                      COALESCE(lm.tiene_particion, 0) = 1
                      AND COALESCE(lm.particion_finalizada, 0) = 1
                      AND EXISTS (
                          SELECT 1
                          FROM particion_lote_mineral plm_any
                          WHERE plm_any.id_lote_mineral = lm.id
                            AND plm_any.estado = :estado_part_existe
                      )
                      AND NOT EXISTS (
                          SELECT 1
                          FROM particion_lote_mineral plm_sin_guia
                          WHERE plm_sin_guia.id_lote_mineral = lm.id
                            AND plm_sin_guia.estado = :estado_part_check
                            AND NOT EXISTS (
                                SELECT 1
                                FROM lote_guia lg_p
                                INNER JOIN guia g_p ON g_p.id = lg_p.id_guia
                                WHERE lg_p.id_particion_lote_mineral = plm_sin_guia.id
                                  AND g_p.estado = :estado_guia_part
                            )
                      )
                  )
              )
              AND NOT EXISTS (
                  SELECT 1
                  FROM valorizacion_compramineral_detalle vcd_ex
                  INNER JOIN valorizacion_compra vc_ex ON vc_ex.id = vcd_ex.id_valorizacion_compra
                  WHERE vcd_ex.id_lote_mineral = lm.id
                    AND vc_ex.estado IN (:estado_vc_propuesta, :estado_vc_aprobado)
              )
            ORDER BY p.razon_social ASC;
        ';

        return DB::select($sql, [
            'estado_eliminado' => $estadoEliminado,
            'estado_guia_directa' => $estadoActivo,
            'estado_part_existe' => $estadoActivo,
            'estado_part_check' => $estadoActivo,
            'estado_guia_part' => $estadoActivo,
            'estado_vc_propuesta' => $estadoPropuesta,
            'estado_vc_aprobado' => $estadoAprobado,
        ]);
    }

    /**
     * Obtener concesiones asociadas a un proveedor
     */
    public static function get_concesiones_proveedor(int $idProveedor): array
    {
        $sql = "
            SELECT
                c.id,
                c.nombre,
                c.codigo_reinfo,
                c.estado,
                c.id_departamento,
                c.id_provincia,
                c.id_distrito,
                dep.nombre AS departamento_nombre,
                prov.nombre AS provincia_nombre,
                dist.nombre AS distrito_nombre,
                CONCAT_WS(' - ', dist.nombre, prov.nombre, dep.nombre) AS procedencia
            FROM concesion_proveedor cp
            INNER JOIN concesion c ON c.id = cp.id_concesion
            LEFT JOIN departamento dep ON dep.id = c.id_departamento
            LEFT JOIN provincia prov ON prov.id = c.id_provincia
            LEFT JOIN distrito dist ON dist.id = c.id_distrito
            WHERE cp.id_proveedor = :id_proveedor
            ORDER BY c.nombre ASC;
        ";

        return DB::select($sql, [
            'id_proveedor' => $idProveedor,
        ]);
    }

    /**
     * Obtener cuentas bancarias de un proveedor
     */
    public static function get_cuentas_bancarias_proveedor(int $idProveedor): array
    {
        $sql = '
            SELECT
                cb.id,
                cb.id_proveedor,
                cb.id_banco,
                cb.moneda,
                cb.numero_cuenta,
                cb.cci,
                cb.es_para_detraccion,
                cb.estado,
                b.nombre AS banco_nombre
            FROM cuenta_bancaria_proveedor cb
            LEFT JOIN banco b ON b.id = cb.id_banco
            WHERE cb.id_proveedor = :id_proveedor
              AND (cb.estado = :estado_activo OR cb.estado = :estado_activo_upper)
            ORDER BY cb.es_para_detraccion ASC, cb.id ASC;
        ';

        return DB::select($sql, [
            'id_proveedor' => $idProveedor,
            'estado_activo' => EstadoBase::Activo->value,
            'estado_activo_upper' => strtoupper(EstadoBase::Activo->value),
        ]);
    }

    /**
     * Obtener anticipos con saldo disponible de un proveedor
     */
    public static function get_anticipos_proveedor(int $idProveedor): array
    {
        $sql = '
            SELECT
                a.id,
                a.id_proveedor_minero,
                a.serie_factura,
                a.numero_factura,
                CONCAT(a.serie_factura, "-", a.numero_factura) AS factura,
                a.saldo_inicial,
                a.saldo_actual,
                a.estado,
                a.created_at
            FROM anticipo_proveedor a
            WHERE a.id_proveedor_minero = :id_proveedor
              AND a.estado != :estado_anulado
              AND a.saldo_actual > 0
            ORDER BY a.created_at ASC, a.id ASC;
        ';

        $rows = DB::select($sql, [
            'id_proveedor' => $idProveedor,
            'estado_anulado' => EstadoAnticipoProveedor::Anulado->value,
        ]);

        foreach ($rows as $r) {
            $r->saldo_inicial = (float) $r->saldo_inicial;
            $r->saldo_actual = (float) $r->saldo_actual;
        }

        return $rows;
    }

    /**
     * Obtener lotes disponibles con sus análisis y condiciones comerciales por ley.
     *
     * Reglas de elegibilidad:
     * - esta_validado = 1
     * - esta_valorizado = 0 (salvo lotes ya pertenecientes a la valorización en edición)
     * - con_valor_comercial IS NOT NULL
     * - (estado IS NULL OR estado <> 'Eliminado')
     * - Si tiene_particion = 1: particion_finalizada = 1 y TODAS sus particiones activas
     *   tienen guía activa en lote_guia + guia.
     * - Si tiene_particion = 0: el lote tiene guía activa en lote_guia + guia.
     * - Un lote se valoriza completo (NO Oro y Plata en distintas valorizaciones).
     */
    public static function get_lotes_disponibles_valorizacion(int $idProveedor, ?int $idValorizacionEdicion = null): array
    {
        $estadoEliminado = EstadoBase::Eliminado->value;
        $estadoActivo = EstadoBase::Activo->value;
        $estadoPropuesta = EstadoValorizacionCompra::Propuesta->value;
        $estadoAprobado = EstadoValorizacionCompra::Aprobado->value;

        $params = [
            'id_proveedor' => $idProveedor,
            'estado_eliminado' => $estadoEliminado,
            'estado_guia_directa' => $estadoActivo,
            'estado_part_existe' => $estadoActivo,
            'estado_part_check' => $estadoActivo,
            'estado_guia_part' => $estadoActivo,
            'estado_vc_propuesta' => $estadoPropuesta,
            'estado_vc_aprobado' => $estadoAprobado,
        ];

        $filtroExcluirEdicion = '';
        $filtroEstaValorizado = 'AND COALESCE(lm.esta_valorizado, 0) = 0';
        $filtroEnOtraValorizacion = '
            AND NOT EXISTS (
                SELECT 1
                FROM valorizacion_compramineral_detalle vcd_ex
                INNER JOIN valorizacion_compra vc_ex ON vc_ex.id = vcd_ex.id_valorizacion_compra
                WHERE vcd_ex.id_lote_mineral = lm.id
                  AND vc_ex.estado IN (:estado_vc_propuesta, :estado_vc_aprobado)
            )
        ';

        if ($idValorizacionEdicion !== null && $idValorizacionEdicion > 0) {
            $uuidGrupoEdicion = DB::table('valorizacion_compra')
                ->where('id', $idValorizacionEdicion)
                ->value('uuid_grupo');

            $params['id_val_edicion'] = $idValorizacionEdicion;

            if (! empty($uuidGrupoEdicion) && is_string($uuidGrupoEdicion)) {
                $params['uuid_grupo_edicion'] = $uuidGrupoEdicion;
                $filtroExcluirEdicion = 'AND vc_ex.id <> :id_val_edicion AND (vc_ex.uuid_grupo IS NULL OR vc_ex.uuid_grupo <> :uuid_grupo_edicion)';
            } else {
                $filtroExcluirEdicion = 'AND vc_ex.id <> :id_val_edicion';
            }

            $params['id_val_propia'] = $idValorizacionEdicion;
            $filtroEstaValorizado = '
                AND (
                    COALESCE(lm.esta_valorizado, 0) = 0
                    OR EXISTS (
                        SELECT 1
                        FROM valorizacion_compramineral_detalle vcd_propia
                        WHERE vcd_propia.id_valorizacion_compra = :id_val_propia
                          AND vcd_propia.id_lote_mineral = lm.id
                    )
                )
            ';

            $filtroEnOtraValorizacion = '
                AND NOT EXISTS (
                    SELECT 1
                    FROM valorizacion_compramineral_detalle vcd_ex
                    INNER JOIN valorizacion_compra vc_ex ON vc_ex.id = vcd_ex.id_valorizacion_compra
                    WHERE vcd_ex.id_lote_mineral = lm.id
                      AND vc_ex.estado IN (:estado_vc_propuesta, :estado_vc_aprobado)
                      '.$filtroExcluirEdicion.'
                )
            ';
        }

        $sql = '
            SELECT
                lm.id AS id_lote_mineral,
                lm.con_valor_comercial,
                lm.tiene_particion,
                lm.numero_correlativo,
                lm.correlativo AS correlativo_lote,
                lm.created_at,
                lm.fecha_muestreo,
                COALESCE(lm.peso_neto, 0) AS tmh,
                COALESCE(lm.ley_humedad, 0) AS ley_humedad,
                COALESCE(lm.ley_oro, 0) AS ley_oro,
                COALESCE(lm.ley_plata, 0) AS ley_plata,
                COALESCE(lm.ley_recuperacion, 0) AS ley_recuperacion,
                COALESCE(lm.esta_valorizado, 0) AS esta_valorizado
            FROM lote_mineral lm
            WHERE lm.id_proveedor_minero = :id_proveedor
              AND (lm.estado IS NULL OR lm.estado <> :estado_eliminado)
              AND lm.esta_validado = 1
              AND lm.con_valor_comercial IS NOT NULL
              AND COALESCE(lm.peso_neto, 0) > 0
              '.$filtroEstaValorizado.'
              AND (
                  (
                      COALESCE(lm.tiene_particion, 0) = 0
                      AND EXISTS (
                          SELECT 1
                          FROM lote_guia lg
                          INNER JOIN guia g ON g.id = lg.id_guia
                          WHERE lg.id_lote_mineral = lm.id
                            AND g.estado = :estado_guia_directa
                      )
                  )
                  OR
                  (
                      COALESCE(lm.tiene_particion, 0) = 1
                      AND COALESCE(lm.particion_finalizada, 0) = 1
                      AND EXISTS (
                          SELECT 1
                          FROM particion_lote_mineral plm_any
                          WHERE plm_any.id_lote_mineral = lm.id
                            AND plm_any.estado = :estado_part_existe
                      )
                      AND NOT EXISTS (
                          SELECT 1
                          FROM particion_lote_mineral plm_sin_guia
                          WHERE plm_sin_guia.id_lote_mineral = lm.id
                            AND plm_sin_guia.estado = :estado_part_check
                            AND NOT EXISTS (
                                SELECT 1
                                FROM lote_guia lg_p
                                INNER JOIN guia g_p ON g_p.id = lg_p.id_guia
                                WHERE lg_p.id_particion_lote_mineral = plm_sin_guia.id
                                  AND g_p.estado = :estado_guia_part
                            )
                      )
                  )
              )
              '.$filtroEnOtraValorizacion.'
            ORDER BY lm.created_at ASC, lm.numero_correlativo ASC;
        ';

        $lotes = DB::select($sql, $params);

        if (empty($lotes)) {
            return [];
        }

        // Batch-load active guia info for all returned lots
        $loteIds = array_map(static fn ($l) => (int) $l->id_lote_mineral, $lotes);
        $guiasMap = self::get_guias_resumen_por_lotes($loteIds);

        // Cargar condiciones comerciales del proveedor (Oro y Plata)
        $condiciones = CondicionComercialProveedor::query()
            ->where('id_proveedor_minero', $idProveedor)
            ->where('estado', EstadoBase::Activo->value)
            ->get();

        $condicionesArr = $condiciones->map(static function ($c) {
            return [
                'id' => (int) $c->id,
                'elemento_quimico' => $c->elemento_quimico instanceof ElementoQuimicoValorizacion
                    ? $c->elemento_quimico->value
                    : (string) $c->elemento_quimico,
                'ley_inicio' => (float) $c->ley_inicio,
                'ley_fin' => (float) $c->ley_fin,
                'recuperacion' => (float) $c->recuperacion,
                'maquila' => (float) $c->maquila,
                'consumo' => (float) $c->consumo,
                'riesgo_comercial' => (float) ($c->riesgo_comercial ?? 0),
            ];
        })->values()->all();

        foreach ($lotes as $lote) {
            $idLote = (int) $lote->id_lote_mineral;
            $guiaInfo = $guiasMap[$idLote] ?? [
                'grr' => '',
                'grt' => '',
                'fecha_en_planta' => null,
            ];

            $lote->id_lote_mineral = $idLote;
            $lote->grr = $guiaInfo['grr'];
            $lote->grt = $guiaInfo['grt'];
            $lote->fecha_en_planta = $guiaInfo['fecha_en_planta'];
            $lote->created_at = $lote->created_at ? substr((string) $lote->created_at, 0, 10) : null;
            $lote->fecha_muestreo = $lote->fecha_muestreo ? substr((string) $lote->fecha_muestreo, 0, 10) : null;
            $lote->tiene_particion = (bool) $lote->tiene_particion;

            $grupos = DB::select('
                SELECT
                    ga.id,
                    ga.nombre,
                    ga.numero_correlativo,
                    ga.ley_oro_cierre,
                    ga.ley_plata_cierre,
                    ga.ley_humedad_cierre,
                    ga.ley_recuperacion_cierre,
                    ga.tiene_propuesta_oro,
                    ga.tiene_propuesta_plata,
                    (
                        SELECT vc.estado
                        FROM valorizacion_compramineral_detalle vcd
                        JOIN valorizacion_compra vc ON vc.id = vcd.id_valorizacion_compra
                        WHERE vcd.id_grupo_analisis = ga.id
                          AND vcd.elemento_quimico = "Oro"
                          AND vc.estado IN ("Propuesta", "Aprobado")
                        ORDER BY CASE WHEN vc.estado = "Aprobado" THEN 1 ELSE 2 END ASC, vc.id DESC
                        LIMIT 1
                    ) AS estado_valorizacion_oro,
                    (
                        SELECT vc.estado
                        FROM valorizacion_compramineral_detalle vcd
                        JOIN valorizacion_compra vc ON vc.id = vcd.id_valorizacion_compra
                        WHERE vcd.id_grupo_analisis = ga.id
                          AND vcd.elemento_quimico = "Plata"
                          AND vc.estado IN ("Propuesta", "Aprobado")
                        ORDER BY CASE WHEN vc.estado = "Aprobado" THEN 1 ELSE 2 END ASC, vc.id DESC
                        LIMIT 1
                    ) AS estado_valorizacion_plata
                FROM grupo_analisis ga
                WHERE ga.id_lote_mineral = :id_lote_mineral
                ORDER BY ga.id DESC
            ', ['id_lote_mineral' => $idLote]);

            foreach ($grupos as $g) {
                $g->id = (int) $g->id;
                $g->numero_correlativo = (int) $g->numero_correlativo;
                $g->ley_oro_cierre = (float) $g->ley_oro_cierre;
                $g->ley_plata_cierre = (float) $g->ley_plata_cierre;
                $g->ley_humedad_cierre = (float) $g->ley_humedad_cierre;
                $g->ley_recuperacion_cierre = (float) $g->ley_recuperacion_cierre;
                $g->estado_valorizacion_oro = $g->estado_valorizacion_oro ?? ($g->tiene_propuesta_oro ? 'Propuesta' : null);
                $g->estado_valorizacion_plata = $g->estado_valorizacion_plata ?? ($g->tiene_propuesta_plata ? 'Propuesta' : null);
                $g->tiene_propuesta_oro = ! empty($g->estado_valorizacion_oro) || (bool) $g->tiene_propuesta_oro;
                $g->tiene_propuesta_plata = ! empty($g->estado_valorizacion_plata) || (bool) $g->tiene_propuesta_plata;

                if ($g->ley_oro_cierre <= 0 || $g->ley_plata_cierre <= 0 || $g->ley_humedad_cierre <= 0 || $g->ley_recuperacion_cierre <= 0) {
                    $promedios = DB::select('
                        SELECT
                            AVG(CASE WHEN ley_oro_confirmada = 1 AND ley_oro > 0 THEN ley_oro ELSE NULL END) as prom_oro,
                            AVG(CASE WHEN ley_plata_confirmada = 1 AND ley_plata > 0 THEN ley_plata ELSE NULL END) as prom_plata,
                            AVG(CASE WHEN ley_humedad > 0 THEN ley_humedad ELSE NULL END) as prom_humedad,
                            AVG(CASE WHEN ley_recuperacion > 0 THEN ley_recuperacion ELSE NULL END) as prom_recuperacion
                        FROM analisis_mineral
                        WHERE id_grupo_analisis = :id_grupo
                    ', ['id_grupo' => $g->id]);

                    if (! empty($promedios)) {
                        $p = $promedios[0];
                        if ($g->ley_oro_cierre <= 0 && $p->prom_oro !== null) {
                            $g->ley_oro_cierre = round((float) $p->prom_oro, 3);
                        }
                        if ($g->ley_plata_cierre <= 0 && $p->prom_plata !== null) {
                            $g->ley_plata_cierre = round((float) $p->prom_plata, 3);
                        }
                        if ($g->ley_humedad_cierre <= 0 && $p->prom_humedad !== null) {
                            $g->ley_humedad_cierre = round((float) $p->prom_humedad, 3);
                        }
                        if ($g->ley_recuperacion_cierre <= 0 && $p->prom_recuperacion !== null) {
                            $g->ley_recuperacion_cierre = round((float) $p->prom_recuperacion, 3);
                        }
                    }
                }
            }

            $lote->grupos_analisis = $grupos;

            $primerGrupo = ! empty($grupos) ? $grupos[0] : null;
            $lote->id_grupo_analisis = $primerGrupo ? $primerGrupo->id : null;
            $lote->ley_oro = $primerGrupo ? (float) $primerGrupo->ley_oro_cierre : (float) ($lote->ley_oro ?? 0.0);
            $lote->ley_plata = $primerGrupo ? (float) $primerGrupo->ley_plata_cierre : (float) ($lote->ley_plata ?? 0.0);
            $lote->ley_humedad = $primerGrupo ? (float) $primerGrupo->ley_humedad_cierre : (float) ($lote->ley_humedad ?? 0.0);
            $lote->ley_recuperacion = $primerGrupo ? (float) $primerGrupo->ley_recuperacion_cierre : (float) ($lote->ley_recuperacion ?? 0.0);

            $lote->tmh = (float) $lote->tmh;
            $lote->tms = round($lote->tmh * (1 - ($lote->ley_humedad / 100)), 4);
            $lote->esta_valorizado = (bool) $lote->esta_valorizado;
            $lote->con_valor_comercial = (bool) $lote->con_valor_comercial;

            // Buscar condición comercial para Oro
            $condOro = $condiciones->first(static function ($c) use ($lote) {
                if ($c->elemento_quimico !== ElementoQuimicoValorizacion::Oro) {
                    return false;
                }
                $inicio = (float) $c->ley_inicio;
                $fin = (float) $c->ley_fin;

                return $lote->ley_oro >= $inicio && $lote->ley_oro <= $fin;
            });

            $lote->condicion_oro = $condOro ? [
                'id_condicion_comercial' => $condOro->id,
                'recuperacion' => (float) $condOro->recuperacion,
                'maquila' => (float) $condOro->maquila,
                'consumo' => (float) $condOro->consumo,
            ] : null;

            // Buscar condición comercial para Plata
            $condPlata = $condiciones->first(static function ($c) use ($lote) {
                if ($c->elemento_quimico !== ElementoQuimicoValorizacion::Plata) {
                    return false;
                }
                $inicio = (float) $c->ley_inicio;
                $fin = (float) $c->ley_fin;

                return $lote->ley_plata >= $inicio && $lote->ley_plata <= $fin;
            });

            $lote->condicion_plata = $condPlata ? [
                'id_condicion_comercial' => $condPlata->id,
                'recuperacion' => (float) $condPlata->recuperacion,
                'maquila' => (float) $condPlata->maquila,
                'consumo' => (float) $condPlata->consumo,
            ] : null;

            $lote->condiciones_comerciales = $condicionesArr;
        }

        return $lotes;
    }

    /**
     * Obtener resumen de guías activas (GRR, GRT, fecha en planta) agrupado por id_lote_mineral.
     *
     * @param  int[]  $loteIds
     * @return array<int, array{grr: string, grt: string, fecha_en_planta: string|null}>
     */
    private static function get_guias_resumen_por_lotes(array $loteIds): array
    {
        if (empty($loteIds)) {
            return [];
        }

        $estadoActivo = EstadoBase::Activo->value;
        $rows = DB::table('lote_guia as lg')
            ->join('guia as g', 'g.id', '=', 'lg.id_guia')
            ->leftJoin('particion_lote_mineral as plm', 'plm.id', '=', 'lg.id_particion_lote_mineral')
            ->where('g.estado', $estadoActivo)
            ->where(function ($q) use ($loteIds) {
                $q->whereIn('lg.id_lote_mineral', $loteIds)
                    ->orWhereIn('plm.id_lote_mineral', $loteIds);
            })
            ->selectRaw('COALESCE(lg.id_lote_mineral, plm.id_lote_mineral) as id_lote_resuelto')
            ->addSelect([
                'g.guia_remitente',
                'g.guia_transportista',
                'g.sin_guia_transportista',
                'g.fecha_en_planta',
            ])
            ->orderBy('lg.id', 'asc')
            ->get();

        $grouped = [];
        foreach ($rows as $row) {
            $idLote = (int) $row->id_lote_resuelto;
            if (! isset($grouped[$idLote])) {
                $grouped[$idLote] = [
                    'grr' => [],
                    'grt' => [],
                    'fecha_en_planta' => null,
                ];
            }
            if (! empty($row->guia_remitente)) {
                $grouped[$idLote]['grr'][] = trim((string) $row->guia_remitente);
            }
            if (! $row->sin_guia_transportista && ! empty($row->guia_transportista)) {
                $grouped[$idLote]['grt'][] = trim((string) $row->guia_transportista);
            }
            if ($grouped[$idLote]['fecha_en_planta'] === null && ! empty($row->fecha_en_planta)) {
                $grouped[$idLote]['fecha_en_planta'] = substr((string) $row->fecha_en_planta, 0, 10);
            }
        }

        $result = [];
        foreach ($grouped as $idLote => $info) {
            $result[$idLote] = [
                'grr' => implode(', ', array_unique($info['grr'])),
                'grt' => implode(', ', array_unique($info['grt'])),
                'fecha_en_planta' => $info['fecha_en_planta'],
            ];
        }

        return $result;
    }

    /**
     * Obtener valorizaciones aprobadas de un proveedor (sin comprobante de compra aún)
     * para usarlas en el formulario de registro de comprobantes.
     *
     * @return array<int,object>
     */
    public static function get_valorizaciones_aprobadas_por_proveedor(int $idProveedor): array
    {
        $estadoAprobado = EstadoValorizacionCompra::Aprobado->value;
        $estadoAnulado = EstadoValorizacionCompra::Anulado->value;

        $sql = '
            SELECT
                vc.id,
                vc.id_proveedor_minero,
                vc.numero_correlativo,
                vc.correlativo,
                vc.tipo_pago,
                vc.fecha_hora_aprobacion,
                vc.estado,
                vc.created_at,
                p.razon_social AS proveedor_nombre,
                c.nombre AS concesion_nombre,
                vc.id_cuenta_bancaria,
                COALESCE((SELECT SUM(vcd.monto_penalidad) FROM valorizacion_compramineral_detalle vcd WHERE vcd.id_valorizacion_compra = vc.id), 0) AS monto_penalidad,
                COALESCE((SELECT SUM(vcd.monto_flete) FROM valorizacion_compramineral_detalle vcd WHERE vcd.id_valorizacion_compra = vc.id), 0) AS monto_flete,
                COALESCE((SELECT SUM(COALESCE(vcd.subtotal_sin_descuento, vcd.subtotal)) FROM valorizacion_compramineral_detalle vcd WHERE vcd.id_valorizacion_compra = vc.id), 0) AS total_dolares_sin_descuento,
                COALESCE((SELECT SUM(vcd.subtotal) FROM valorizacion_compramineral_detalle vcd WHERE vcd.id_valorizacion_compra = vc.id), 0) AS total_dolares,
                COALESCE((SELECT SUM(tap.monto_retirado) FROM transaccion_anticipo_proveedor tap WHERE tap.id_valorizacion_compra = vc.id AND tap.estado = :tap_estado_aprobado), 0) AS monto_anticipos
            FROM valorizacion_compra vc
            INNER JOIN proveedor p ON p.id = vc.id_proveedor_minero
            INNER JOIN concesion c ON c.id = vc.id_concesion
            WHERE vc.id_proveedor_minero = :id_proveedor
              AND vc.estado = :vc_estado_aprobado
              AND vc.id NOT IN (
                  SELECT cc.id_valorizacion_compra
                  FROM comprobante_compra cc
                  WHERE cc.estado != :cc_estado_anulado
              )
            ORDER BY vc.fecha_hora_aprobacion DESC, vc.id DESC
        ';

        return self::cast_valorizaciones_aprobadas(DB::select($sql, [
            'id_proveedor' => $idProveedor,
            'tap_estado_aprobado' => $estadoAprobado,
            'vc_estado_aprobado' => $estadoAprobado,
            'cc_estado_anulado' => $estadoAnulado,
        ]));
    }

    /**
     * @param  array<int,object>  $rows
     * @return array<int,object>
     */
    private static function cast_valorizaciones_aprobadas(array $rows): array
    {
        foreach ($rows as $r) {
            $r->id = (int) $r->id;
            $r->id_proveedor_minero = (int) $r->id_proveedor_minero;
            $r->id_cuenta_bancaria = $r->id_cuenta_bancaria !== null ? (int) $r->id_cuenta_bancaria : null;
            $r->correlativo = (string) ($r->correlativo ?? '');
            $r->numero_correlativo = (string) ($r->numero_correlativo ?? '');
            $r->monto_penalidad = (float) ($r->monto_penalidad ?? 0);
            $r->monto_flete = (float) ($r->monto_flete ?? 0);
            $r->total_dolares = (float) $r->total_dolares;
            $r->monto_anticipos = (float) $r->monto_anticipos;
        }

        return $rows;
    }
}
