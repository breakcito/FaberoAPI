<?php

namespace App\Modules\ValidacionDistribucion\Data;

use App\Data\GuiasData;
use App\Data\TicketBalanzaData;
use App\Shared\Enums\_Generic\EstadoBase;
use App\Shared\Enums\ValorizacionCompra\EstadoValorizacionCompra;
use App\Shared\Enums\ValorizacionVenta\EstadoValorizacionVenta;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ValidacionDistribucionData
{
    /**
     * JOIN al PROVEEDOR PRINCIPAL de una recepción.
     *
     * `proveedor_recepcion` es 1:N (una fila por proveedor de la carga), así que
     * un JOIN directo a esa tabla MULTIPLICARÍA las filas de la consulta. Esta
     * derived table colapsa a UNA fila por recepción (`pr.id` ASC).
     */
    private static function join_proveedor_principal(string $aliasRecepcion, string $aliasSalida = 'prp'): string
    {
        return '
        LEFT JOIN (
            SELECT x.id_recepcion_unidad, x.id_proveedor_minero
            FROM (
                SELECT pr1.id_recepcion_unidad,
                       pr1.id_proveedor_minero,
                       ROW_NUMBER() OVER (PARTITION BY pr1.id_recepcion_unidad ORDER BY pr1.id ASC) AS rn
                FROM proveedor_recepcion pr1
            ) x
            WHERE x.rn = 1
        ) '.$aliasSalida.' ON '.$aliasSalida.'.id_recepcion_unidad = '.$aliasRecepcion.'.id
        ';
    }

    private static function has_column_lote_id_cliente(): bool
    {
        return Schema::hasColumn('lote_mineral', 'id_cliente');
    }

    private static function has_table_cliente_recepcion(): bool
    {
        return Schema::hasTable('cliente_recepcion');
    }

    /**
     * JOIN al CLIENTE PRINCIPAL de una recepción (cuando existe `cliente_recepcion`).
     */
    private static function join_cliente_principal(string $aliasRecepcion, string $aliasSalida = 'clp'): string
    {
        if (! self::has_table_cliente_recepcion()) {
            return '';
        }

        return '
        LEFT JOIN (
            SELECT x.id_recepcion_unidad, x.id_cliente
            FROM (
                SELECT cr1.id_recepcion_unidad,
                       cr1.id_cliente,
                       ROW_NUMBER() OVER (PARTITION BY cr1.id_recepcion_unidad ORDER BY cr1.id ASC) AS rn
                FROM cliente_recepcion cr1
            ) x
            WHERE x.rn = 1
        ) '.$aliasSalida.' ON '.$aliasSalida.'.id_recepcion_unidad = '.$aliasRecepcion.'.id
        ';
    }

    /**
     * Subconsulta 1:1 a la guía de Entrada por unidad + proveedor/cliente (fallback sin emisor).
     */
    private static function join_guia_entrada_lote(
        string $ruExpr,
        string $provExpr,
        string $guiaAlias = 'ge',
        ?string $clienteExpr = null,
    ): string {
        if ($clienteExpr !== null) {
            return "
        LEFT JOIN guia {$guiaAlias} ON {$guiaAlias}.id = (
            SELECT g2.id
            FROM guia g2
            WHERE g2.id_recepcion_unidad = {$ruExpr}
              AND g2.momento = 'Entrada'
              AND (g2.estado IS NULL OR g2.estado != 'Eliminado')
              AND (
                  ({$provExpr} IS NOT NULL AND g2.id_proveedor_emisor = {$provExpr})
                  OR ({$clienteExpr} IS NOT NULL AND g2.id_cliente_emisor = {$clienteExpr})
                  OR ({$provExpr} IS NULL AND {$clienteExpr} IS NULL)
                  OR (g2.id_proveedor_emisor IS NULL AND g2.id_cliente_emisor IS NULL)
              )
            ORDER BY
                CASE
                    WHEN {$provExpr} IS NOT NULL AND g2.id_proveedor_emisor = {$provExpr} THEN 0
                    WHEN {$clienteExpr} IS NOT NULL AND g2.id_cliente_emisor = {$clienteExpr} THEN 0
                    ELSE 1
                END,
                g2.id ASC
            LIMIT 1
        )
        ";
        }

        return "
        LEFT JOIN guia {$guiaAlias} ON {$guiaAlias}.id = (
            SELECT g2.id
            FROM guia g2
            WHERE g2.id_recepcion_unidad = {$ruExpr}
              AND g2.momento = 'Entrada'
              AND (g2.estado IS NULL OR g2.estado != 'Eliminado')
              AND (
                  {$provExpr} IS NULL
                  OR g2.id_proveedor_emisor = {$provExpr}
                  OR g2.id_proveedor_emisor IS NULL
              )
            ORDER BY
                CASE
                    WHEN {$provExpr} IS NOT NULL AND g2.id_proveedor_emisor = {$provExpr} THEN 0
                    ELSE 1
                END,
                g2.id ASC
            LIMIT 1
        )
        ";
    }

    /**
     * Subconsulta 1:1 para obtener la primera guía activa enlazada al lote o partición.
     */
    private static function join_guia_lote(string $aliasLote, string $aliasSalida = 'gui'): string
    {
        return '
        LEFT JOIN (
            SELECT x.id_lote_mineral, x.id_concesion, x.id_proveedor_emisor, x.id_cliente_emisor, x.id_punto_origen, x.numero_contacto, x.guia_remitente, x.guia_transportista, x.sin_guia_transportista
            FROM (
                SELECT ltg1.id_lote_mineral,
                       g1.id_concesion,
                       g1.id_proveedor_emisor,
                       g1.id_cliente_emisor,
                       g1.id_punto_origen,
                       g1.numero_contacto,
                       g1.guia_remitente,
                       g1.guia_transportista,
                       g1.sin_guia_transportista,
                       ROW_NUMBER() OVER (PARTITION BY ltg1.id_lote_mineral ORDER BY g1.id ASC) AS rn
                FROM lote_guia ltg1
                INNER JOIN guia g1 ON g1.id = ltg1.id_guia
                WHERE (g1.estado IS NULL OR g1.estado <> "Eliminado")
                  AND ltg1.id_lote_mineral IS NOT NULL
            ) x
            WHERE x.rn = 1
        ) '.$aliasSalida.' ON '.$aliasSalida.'.id_lote_mineral = '.$aliasLote.'.id
        ';
    }

    /**
     * Subconsulta 1:1 para obtener la primera guía activa enlazada a una partición.
     */
    private static function join_guia_particion(string $aliasParticion, string $aliasSalida = 'gui_p'): string
    {
        return '
        LEFT JOIN (
            SELECT x.id_particion_lote_mineral, x.id_concesion, x.id_proveedor_emisor, x.id_punto_origen, x.numero_contacto, x.guia_remitente, x.guia_transportista, x.sin_guia_transportista
            FROM (
                SELECT ltg1.id_particion_lote_mineral,
                       g1.id_concesion,
                       g1.id_proveedor_emisor,
                       g1.id_punto_origen,
                       g1.numero_contacto,
                       g1.guia_remitente,
                       g1.guia_transportista,
                       g1.sin_guia_transportista,
                       ROW_NUMBER() OVER (PARTITION BY ltg1.id_particion_lote_mineral ORDER BY g1.id ASC) AS rn
                FROM lote_guia ltg1
                INNER JOIN guia g1 ON g1.id = ltg1.id_guia
                WHERE (g1.estado IS NULL OR g1.estado <> "Eliminado")
                  AND ltg1.id_particion_lote_mineral IS NOT NULL
            ) x
            WHERE x.rn = 1
        ) '.$aliasSalida.' ON '.$aliasSalida.'.id_particion_lote_mineral = '.$aliasParticion.'.id
        ';
    }

    /**
     * Listar todos los lotes pendientes de partición/validación.
     *
     * @param  array{id_sucursal?: int|null, fecha_inicio?: string|null, fecha_fin?: string|null}  $filtros
     * @return array<int, object>
     */
    public static function get_lotes_pendientes(array $filtros): array
    {
        $estadoPropuesta = EstadoValorizacionCompra::Propuesta->value;
        $estadoAprobado = EstadoValorizacionCompra::Aprobado->value;

        $params = [
            'vc_propuesta' => $estadoPropuesta,
            'vc_aprobado' => $estadoAprobado,
        ];

        $condicionSucursalA = '';
        $condicionSucursalLp = '';
        if (! empty($filtros['id_sucursal'])) {
            $condicionSucursalA = ' AND ru.id_sucursal = :id_sucursal_a';
            $condicionSucursalLp = ' AND ru2.id_sucursal = :id_sucursal_lp';
            $params['id_sucursal_a'] = (int) $filtros['id_sucursal'];
            $params['id_sucursal_lp'] = (int) $filtros['id_sucursal'];
        }

        $hasIdCliente = self::has_column_lote_id_cliente();
        $hasClienteRecep = self::has_table_cliente_recepcion();
        $provEfectivo = 'COALESCE(lm.id_proveedor_minero, gui.id_proveedor_emisor, prp.id_proveedor_minero)';
        $provConGuia = 'COALESCE(lm.id_proveedor_minero, gui.id_proveedor_emisor, prp.id_proveedor_minero, ge.id_proveedor_emisor)';
        $clienteEfectivo = $hasIdCliente
            ? ($hasClienteRecep
                ? 'COALESCE(lm.id_cliente, gui.id_cliente_emisor, clp.id_cliente)'
                : 'COALESCE(lm.id_cliente, gui.id_cliente_emisor)')
            : null;
        $clienteConGuia = $hasIdCliente
            ? ($hasClienteRecep
                ? 'COALESCE(lm.id_cliente, gui.id_cliente_emisor, clp.id_cliente, ge.id_cliente_emisor)'
                : 'COALESCE(lm.id_cliente, gui.id_cliente_emisor, ge.id_cliente_emisor)')
            : null;
        $clienteSelect = $hasIdCliente
            ? $clienteConGuia.' AS id_cliente, cli.razon_social AS cliente_razon_social,'
            : 'NULL AS id_cliente, NULL AS cliente_razon_social,';
        $clienteJoin = $hasIdCliente
            ? 'LEFT JOIN cliente cli ON cli.id = '.$clienteConGuia
            : '';

        $sql = '
            SELECT
                lm.id AS id_lote_mineral,
                lm.correlativo AS lote_correlativo,
                lm.peso_neto AS lote_peso_neto,
                COALESCE(
                    lm.peso_final,
                    (SELECT SUM(p.peso_final) FROM particion_lote_mineral p
                     WHERE p.id_lote_mineral = lm.id AND p.estado = "Activo")
                ) AS lote_peso_final,
                COALESCE(
                    lm.peso_inicial,
                    (SELECT SUM(p.peso_inicial) FROM particion_lote_mineral p
                     WHERE p.id_lote_mineral = lm.id AND p.estado = "Activo")
                ) AS lote_peso_inicial,
                COALESCE(
                    lm.fecha_hora_peso_inicial,
                    (SELECT MIN(p.fecha_hora_peso_inicial) FROM particion_lote_mineral p
                     WHERE p.id_lote_mineral = lm.id AND p.estado = "Activo")
                ) AS lote_fecha_peso_inicial,
                COALESCE(
                    lm.fecha_hora_peso_final,
                    (SELECT MAX(p.fecha_hora_peso_final) FROM particion_lote_mineral p
                     WHERE p.id_lote_mineral = lm.id AND p.estado = "Activo")
                ) AS lote_fecha_peso_final,
                lm.tiene_particion,
                lm.particionado_desde_balanza,
                lm.esta_validado AS lote_esta_validado,
                lm.id_empleado_valida AS lote_id_empleado_valida,
                lm.fecha_hora_validacion AS lote_fecha_hora_validacion,
                lm.esta_valorizado,
                EXISTS (
                    SELECT 1
                    FROM valorizacion_compramineral_detalle vcd
                    INNER JOIN valorizacion_compra vc ON vc.id = vcd.id_valorizacion_compra
                    WHERE vcd.id_lote_mineral = lm.id
                      AND vc.estado IN (:vc_propuesta, :vc_aprobado)
                ) AS tiene_valorizacion_viva,
                '.$provConGuia.' AS id_proveedor_minero,
                prov.razon_social AS proveedor_razon_social,
                '.$clienteSelect.'
                COALESCE(gui.id_punto_origen, ge.id_punto_origen) AS id_punto_origen,
                po.direccion AS punto_origen_direccion,
                COALESCE(gui.guia_remitente, ge.guia_remitente) AS guia_remitente,
                COALESCE(gui.guia_transportista, ge.guia_transportista) AS guia_transportista,
                lm.tipo_producto,
                lm.tipo_mineral,
                COALESCE(gui.numero_contacto, ge.numero_contacto) AS numero_contacto,
                lm.observaciones,
                lm.fecha_muestreo,
                tb.id AS id_ticket_balanza,
                ru.id AS id_recepcion_unidad,
                ru.es_recepcion_ficticia,
                COALESCE(ru.tipo_ingreso, (SELECT ru_p.tipo_ingreso FROM particion_lote_mineral p_ti INNER JOIN recepcion_unidad ru_p ON ru_p.id = p_ti.id_recepcion_unidad WHERE p_ti.id_lote_mineral = lm.id AND p_ti.estado = "Activo" ORDER BY p_ti.id ASC LIMIT 1)) AS tipo_ingreso,
                ru.id_empresa_transporte,
                et.razon_social AS empresa_transporte_nombre,
                ru.id_conductor,
                CONCAT(COALESCE(cond.apellido, ""), " ", COALESCE(cond.nombre, "")) AS conductor_nombre,
                ru.id_vehiculo_carreta,
                vc_veh.placa AS vehiculo_carreta_placa,
                ru.fecha_hora_ingreso,
                v.id AS id_vehiculo,
                v.placa AS vehiculo_placa,
                v.capacidad AS vehiculo_capacidad,
                (lm.peso_neto - v.capacidad) AS excedente,
                tb.correlativo AS ticket_correlativo,
                tb.numero_correlativo AS ticket_numero_correlativo,
                lm.created_at AS lote_fecha_creacion
            FROM lote_mineral lm
            LEFT JOIN recepcion_unidad ru ON ru.id = lm.id_recepcion_unidad
            LEFT JOIN vehiculo v          ON v.id = ru.id_vehiculo
            LEFT JOIN vehiculo vc_veh     ON vc_veh.id = ru.id_vehiculo_carreta
            LEFT JOIN empresa_transporte et ON et.id = ru.id_empresa_transporte
            LEFT JOIN conductor cond      ON cond.id = ru.id_conductor
            '.self::join_proveedor_principal('ru', 'prp').'
            '.self::join_cliente_principal('ru', 'clp').'
            '.self::join_guia_lote('lm', 'gui').'
            '.self::join_guia_entrada_lote('lm.id_recepcion_unidad', $provEfectivo, 'ge', $clienteEfectivo).'
            LEFT JOIN proveedor prov      ON prov.id = '.$provConGuia.'
            '.$clienteJoin.'
            LEFT JOIN punto_guia po       ON po.id = COALESCE(gui.id_punto_origen, ge.id_punto_origen)
            '.TicketBalanzaData::join_activo_lote('lm.id', 'tb').'
            WHERE (lm.estado IS NULL OR lm.estado != "Eliminado")
              AND lm.muestreo_confirmado = 1
              AND lm.peso_neto > 0
              AND (
                  (lm.id_recepcion_unidad IS NOT NULL
                     '.$condicionSucursalA.'
                     AND ru.estado_pesaje = "Pesado"
                     AND (ru.es_recepcion_ficticia = 0 OR ru.es_recepcion_ficticia IS NULL)
                     AND lm.peso_final IS NOT NULL)
                  OR
                  (lm.particionado_desde_balanza = 1
                     AND lm.particion_finalizada = 1
                     AND lm.id_recepcion_unidad IS NULL
                     AND EXISTS (
                         SELECT 1
                         FROM particion_lote_mineral p
                         INNER JOIN recepcion_unidad ru2 ON ru2.id = p.id_recepcion_unidad
                         WHERE p.id_lote_mineral = lm.id
                           AND p.estado = "Activo"
                           AND ru2.estado_pesaje = "Pesado"
                           '.$condicionSucursalLp.'
                     )
                     AND NOT EXISTS (
                         SELECT 1
                         FROM particion_lote_mineral p_pend
                         INNER JOIN recepcion_unidad ru_pend ON ru_pend.id = p_pend.id_recepcion_unidad
                         WHERE p_pend.id_lote_mineral = lm.id
                           AND p_pend.estado = "Activo"
                           AND (ru_pend.estado_pesaje IS NULL OR ru_pend.estado_pesaje != "Pesado")
                     ))
              )
        ';

        if (! empty($filtros['fecha_inicio'])) {
            $sql .= ' AND DATE(lm.created_at) >= :fecha_inicio';
            $params['fecha_inicio'] = $filtros['fecha_inicio'];
        }
        if (! empty($filtros['fecha_fin'])) {
            $sql .= ' AND DATE(lm.created_at) <= :fecha_fin';
            $params['fecha_fin'] = $filtros['fecha_fin'];
        }

        $sql .= ' ORDER BY (CASE WHEN lm.esta_validado = 1 THEN 1 ELSE 0 END) ASC, lm.created_at DESC LIMIT 200';

        $rows = DB::select($sql, $params);

        return array_map([self::class, 'map_lote_resumen'], $rows);
    }

    /**
     * Obtener el detalle completo de un lote mineral (con estado de valorización y unidad).
     */
    public static function get_lote_detalle(int $idLote): ?object
    {
        $hasIdCliente = self::has_column_lote_id_cliente();
        $hasClienteRecep = self::has_table_cliente_recepcion();
        $provEfectivo = 'COALESCE(lm.id_proveedor_minero, gui.id_proveedor_emisor, prp.id_proveedor_minero)';
        $provConGuia = 'COALESCE(lm.id_proveedor_minero, gui.id_proveedor_emisor, prp.id_proveedor_minero, ge.id_proveedor_emisor)';
        $clienteEfectivo = $hasIdCliente
            ? ($hasClienteRecep
                ? 'COALESCE(lm.id_cliente, gui.id_cliente_emisor, clp.id_cliente)'
                : 'COALESCE(lm.id_cliente, gui.id_cliente_emisor)')
            : null;
        $clienteConGuia = $hasIdCliente
            ? ($hasClienteRecep
                ? 'COALESCE(lm.id_cliente, gui.id_cliente_emisor, clp.id_cliente, ge.id_cliente_emisor)'
                : 'COALESCE(lm.id_cliente, gui.id_cliente_emisor, ge.id_cliente_emisor)')
            : null;
        $clienteSelect = $hasIdCliente
            ? $clienteConGuia.' AS id_cliente, cli.razon_social AS cliente_razon_social,'
            : 'NULL AS id_cliente, NULL AS cliente_razon_social,';
        $clienteJoin = $hasIdCliente
            ? 'LEFT JOIN cliente cli ON cli.id = '.$clienteConGuia
            : '';

        $sql = '
            SELECT
                lm.id AS id_lote_mineral,
                lm.correlativo AS lote_correlativo,
                lm.peso_neto AS lote_peso_neto,
                COALESCE(
                    lm.peso_final,
                    (SELECT SUM(p.peso_final) FROM particion_lote_mineral p
                     WHERE p.id_lote_mineral = lm.id AND p.estado = "Activo")
                ) AS lote_peso_final,
                COALESCE(
                    lm.peso_inicial,
                    (SELECT SUM(p.peso_inicial) FROM particion_lote_mineral p
                     WHERE p.id_lote_mineral = lm.id AND p.estado = "Activo")
                ) AS lote_peso_inicial,
                COALESCE(
                    lm.fecha_hora_peso_inicial,
                    (SELECT MIN(p.fecha_hora_peso_inicial) FROM particion_lote_mineral p
                     WHERE p.id_lote_mineral = lm.id AND p.estado = "Activo")
                ) AS lote_fecha_peso_inicial,
                COALESCE(
                    lm.fecha_hora_peso_final,
                    (SELECT MAX(p.fecha_hora_peso_final) FROM particion_lote_mineral p
                     WHERE p.id_lote_mineral = lm.id AND p.estado = "Activo")
                ) AS lote_fecha_peso_final,
                lm.tiene_particion,
                lm.particionado_desde_balanza,
                lm.esta_validado AS lote_esta_validado,
                lm.id_empleado_valida AS lote_id_empleado_valida,
                lm.fecha_hora_validacion AS lote_fecha_hora_validacion,
                lm.esta_valorizado,
                EXISTS (
                    SELECT 1
                    FROM valorizacion_compramineral_detalle vcd
                    INNER JOIN valorizacion_compra vc ON vc.id = vcd.id_valorizacion_compra
                    WHERE vcd.id_lote_mineral = lm.id
                      AND vc.estado IN (:vc_propuesta, :vc_aprobado)
                ) AS tiene_valorizacion_viva,
                '.$provConGuia.' AS id_proveedor_minero,
                prov.razon_social AS proveedor_razon_social,
                '.$clienteSelect.'
                COALESCE(gui.id_punto_origen, ge.id_punto_origen) AS id_punto_origen,
                po.direccion AS punto_origen_direccion,
                COALESCE(gui.guia_remitente, ge.guia_remitente) AS guia_remitente,
                COALESCE(gui.guia_transportista, ge.guia_transportista) AS guia_transportista,
                lm.tipo_producto,
                lm.tipo_mineral,
                COALESCE(gui.numero_contacto, ge.numero_contacto) AS numero_contacto,
                lm.observaciones,
                lm.fecha_muestreo,
                tb.id AS id_ticket_balanza,
                ru.id AS id_recepcion_unidad,
                ru.es_recepcion_ficticia,
                COALESCE(ru.tipo_ingreso, (SELECT ru_p.tipo_ingreso FROM particion_lote_mineral p_ti INNER JOIN recepcion_unidad ru_p ON ru_p.id = p_ti.id_recepcion_unidad WHERE p_ti.id_lote_mineral = lm.id AND p_ti.estado = "Activo" ORDER BY p_ti.id ASC LIMIT 1)) AS tipo_ingreso,
                ru.id_empresa_transporte,
                et.razon_social AS empresa_transporte_nombre,
                ru.id_conductor,
                CONCAT(COALESCE(cond.apellido, ""), " ", COALESCE(cond.nombre, "")) AS conductor_nombre,
                ru.id_vehiculo_carreta,
                vc_veh.placa AS vehiculo_carreta_placa,
                ru.fecha_hora_ingreso,
                v.id AS id_vehiculo,
                v.placa AS vehiculo_placa,
                v.capacidad AS vehiculo_capacidad,
                (lm.peso_neto - v.capacidad) AS excedente,
                tb.correlativo AS ticket_correlativo,
                tb.numero_correlativo AS ticket_numero_correlativo,
                lm.created_at AS lote_fecha_creacion
            FROM lote_mineral lm
            LEFT JOIN recepcion_unidad ru ON ru.id = lm.id_recepcion_unidad
            LEFT JOIN vehiculo v          ON v.id = ru.id_vehiculo
            LEFT JOIN vehiculo vc_veh     ON vc_veh.id = ru.id_vehiculo_carreta
            LEFT JOIN empresa_transporte et ON et.id = ru.id_empresa_transporte
            LEFT JOIN conductor cond      ON cond.id = ru.id_conductor
            '.self::join_proveedor_principal('ru', 'prp').'
            '.self::join_cliente_principal('ru', 'clp').'
            '.self::join_guia_lote('lm', 'gui').'
            '.self::join_guia_entrada_lote('lm.id_recepcion_unidad', $provEfectivo, 'ge', $clienteEfectivo).'
            LEFT JOIN proveedor prov      ON prov.id = '.$provConGuia.'
            '.$clienteJoin.'
            LEFT JOIN punto_guia po       ON po.id = COALESCE(gui.id_punto_origen, ge.id_punto_origen)
            '.TicketBalanzaData::join_activo_lote('lm.id', 'tb').'
            WHERE lm.id = :id_lote
              AND (lm.estado IS NULL OR lm.estado != "Eliminado")
            LIMIT 1
        ';

        $row = DB::selectOne($sql, [
            'id_lote' => $idLote,
            'vc_propuesta' => EstadoValorizacionCompra::Propuesta->value,
            'vc_aprobado' => EstadoValorizacionCompra::Aprobado->value,
        ]);

        return $row ? self::map_lote_resumen($row) : null;
    }

    /**
     * Normaliza los tipos de una fila de lote_mineral en listado/detalle.
     */
    private static function map_lote_resumen(object $r): object
    {
        $r->id_lote_mineral = (int) $r->id_lote_mineral;
        $r->lote_peso_neto = $r->lote_peso_neto !== null ? (float) $r->lote_peso_neto : null;
        $r->lote_peso_final = $r->lote_peso_final !== null ? (float) $r->lote_peso_final : null;
        $r->lote_peso_inicial = $r->lote_peso_inicial !== null ? (float) $r->lote_peso_inicial : null;
        $r->tiene_particion = (bool) $r->tiene_particion;
        $r->particionado_desde_balanza = (bool) ($r->particionado_desde_balanza ?? 0);
        $r->es_recepcion_ficticia = (bool) ($r->es_recepcion_ficticia ?? 0);
        $r->tipo_ingreso = isset($r->tipo_ingreso) && $r->tipo_ingreso !== null ? (string) $r->tipo_ingreso : null;
        $r->lote_esta_validado = (bool) ($r->lote_esta_validado ?? 0);
        $r->lote_id_empleado_valida = $r->lote_id_empleado_valida !== null ? (int) $r->lote_id_empleado_valida : null;
        $r->lote_fecha_hora_validacion = $r->lote_fecha_hora_validacion !== null
            ? (string) $r->lote_fecha_hora_validacion
            : null;
        $r->esta_valorizado = (bool) ($r->esta_valorizado ?? 0);
        $r->tiene_valorizacion_viva = (bool) ($r->tiene_valorizacion_viva ?? 0);
        $r->id_proveedor_minero = $r->id_proveedor_minero !== null ? (int) $r->id_proveedor_minero : null;
        $r->id_cliente = isset($r->id_cliente) && $r->id_cliente !== null ? (int) $r->id_cliente : null;
        $r->cliente_razon_social = isset($r->cliente_razon_social) && $r->cliente_razon_social !== null ? (string) $r->cliente_razon_social : null;
        $r->id_punto_origen = $r->id_punto_origen !== null ? (int) $r->id_punto_origen : null;
        $r->punto_origen_direccion = $r->punto_origen_direccion !== null ? (string) $r->punto_origen_direccion : null;
        $r->guia_remitente = isset($r->guia_remitente) && $r->guia_remitente !== null ? (string) $r->guia_remitente : null;
        $r->guia_transportista = isset($r->guia_transportista) && $r->guia_transportista !== null ? (string) $r->guia_transportista : null;
        $r->fecha_muestreo = $r->fecha_muestreo !== null ? (string) $r->fecha_muestreo : null;
        $r->id_ticket_balanza = $r->id_ticket_balanza !== null ? (int) $r->id_ticket_balanza : null;
        $r->ticket_correlativo = $r->ticket_correlativo !== null ? (string) $r->ticket_correlativo : null;
        $r->ticket_numero_correlativo = $r->ticket_numero_correlativo !== null ? (int) $r->ticket_numero_correlativo : null;
        $r->id_recepcion_unidad = $r->id_recepcion_unidad !== null ? (int) $r->id_recepcion_unidad : null;
        $r->id_empresa_transporte = $r->id_empresa_transporte !== null ? (int) $r->id_empresa_transporte : null;
        $r->id_conductor = $r->id_conductor !== null ? (int) $r->id_conductor : null;
        $r->conductor_nombre = isset($r->conductor_nombre) ? (trim((string) $r->conductor_nombre) ?: null) : null;
        $r->id_vehiculo_carreta = $r->id_vehiculo_carreta !== null ? (int) $r->id_vehiculo_carreta : null;
        $r->id_vehiculo = $r->id_vehiculo !== null ? (int) $r->id_vehiculo : null;
        $r->vehiculo_capacidad = $r->vehiculo_capacidad !== null ? (float) $r->vehiculo_capacidad : null;
        $r->excedente = $r->excedente !== null ? (float) $r->excedente : null;

        return $r;
    }

    /**
     * Obtener un lote por id con datos de vehiculo y resumen de particiones.
     */
    public static function get_lote_con_vehiculo(int $idLote): ?object
    {
        $sql = '
            SELECT
                lm.id AS id_lote_mineral,
                lm.correlativo AS lote_correlativo,
                lm.peso_neto AS lote_peso_neto,
                lm.tiene_particion,
                lm.id_proveedor_minero,
                ru.id AS id_recepcion_unidad,
                v.id AS id_vehiculo,
                v.placa AS vehiculo_placa,
                v.capacidad AS vehiculo_capacidad,
                (lm.peso_neto - v.capacidad) AS excedente
            FROM lote_mineral lm
            INNER JOIN recepcion_unidad ru ON ru.id = lm.id_recepcion_unidad
            INNER JOIN vehiculo v ON v.id = ru.id_vehiculo
            WHERE lm.id = :id
            LIMIT 1
        ';

        $row = DB::selectOne($sql, ['id' => $idLote]);

        return $row ?: null;
    }

    /**
     * Obtener una fila cruda de `lote_mineral`.
     */
    public static function get_lote_raw(int $idLote): ?object
    {
        return DB::table('lote_mineral')->where('id', $idLote)->first();
    }

    /**
     * Obtener una fila cruda de `lote_mineral` con bloqueo pesimista (`FOR UPDATE`).
     */
    public static function get_lote_for_update(int $idLote): ?object
    {
        return DB::table('lote_mineral')->where('id', $idLote)->lockForUpdate()->first();
    }

    /**
     * Obtener una fila cruda de `particion_lote_mineral` con bloqueo pesimista (`FOR UPDATE`).
     */
    public static function get_particion_for_update(int $idParticion): ?object
    {
        return DB::table('particion_lote_mineral')->where('id', $idParticion)->lockForUpdate()->first();
    }

    /**
     * Obtener una fila cruda de `ticket_balanza` con bloqueo pesimista (`FOR UPDATE`).
     */
    public static function get_ticket_for_update(int $idTicket): ?object
    {
        return DB::table('ticket_balanza')->where('id', $idTicket)->lockForUpdate()->first();
    }

    /**
     * Obtener una fila cruda de `recepcion_unidad`.
     */
    public static function get_recepcion_raw(int $idRecepcion): ?object
    {
        return DB::table('recepcion_unidad')->where('id', $idRecepcion)->first();
    }

    /**
     * Obtener una fila cruda de `recepcion_unidad` con bloqueo pesimista.
     */
    public static function get_recepcion_for_update(int $idRecepcion): ?object
    {
        return DB::table('recepcion_unidad')->where('id', $idRecepcion)->lockForUpdate()->first();
    }

    /**
     * Obtener `id_empleado_recepcion` de una unidad de recepción.
     */
    public static function get_empleado_recepcion(int $idRecepcion): ?int
    {
        $val = DB::table('recepcion_unidad')
            ->where('id', $idRecepcion)
            ->value('id_empleado_recepcion');

        return $val !== null ? (int) $val : null;
    }

    /**
     * Proveedor principal de una recepción (el primero de `proveedor_recepcion`).
     */
    public static function get_proveedor_principal_recepcion(?int $idRecepcion): ?int
    {
        if ($idRecepcion === null || $idRecepcion <= 0) {
            return null;
        }

        $id = DB::table('proveedor_recepcion')
            ->where('id_recepcion_unidad', $idRecepcion)
            ->orderBy('id')
            ->value('id_proveedor_minero');

        return $id !== null ? (int) $id : null;
    }

    /**
     * Reemplazar el proveedor principal en `proveedor_recepcion`.
     */
    public static function registrar_proveedor_recepcion(int $idRecepcion, ?int $idProveedor): void
    {
        DB::table('proveedor_recepcion')
            ->where('id_recepcion_unidad', $idRecepcion)
            ->delete();

        if ($idProveedor === null || $idProveedor <= 0) {
            return;
        }

        DB::table('proveedor_recepcion')->insert([
            'id_recepcion_unidad' => $idRecepcion,
            'id_proveedor_minero' => $idProveedor,
        ]);
    }

    /**
     * Reemplazar el cliente principal en `cliente_recepcion`.
     */
    public static function registrar_cliente_recepcion(int $idRecepcion, ?int $idCliente): void
    {
        if (! Schema::hasTable('cliente_recepcion')) {
            return;
        }

        DB::table('cliente_recepcion')
            ->where('id_recepcion_unidad', $idRecepcion)
            ->delete();

        if ($idCliente === null || $idCliente <= 0) {
            return;
        }

        DB::table('cliente_recepcion')->insert([
            'id_recepcion_unidad' => $idRecepcion,
            'id_cliente' => $idCliente,
        ]);
    }

    /**
     * Insertar una recepción de unidad y retornar su ID.
     *
     * @param  array<string, mixed>  $values
     */
    public static function insert_recepcion_unidad(array $values): int
    {
        return (int) DB::table('recepcion_unidad')->insertGetId($values);
    }

    /**
     * Insertar un ticket de balanza y retornar su ID.
     *
     * @param  array<string, mixed>  $values
     */
    public static function insert_ticket_balanza(array $values): int
    {
        return (int) DB::table('ticket_balanza')->insertGetId($values);
    }

    /**
     * Obtener el correlativo de un ticket de balanza.
     */
    public static function get_ticket_correlativo(int $idTicket): ?string
    {
        $correlativo = DB::table('ticket_balanza')
            ->where('id', $idTicket)
            ->value('correlativo');

        return $correlativo !== null ? (string) $correlativo : null;
    }

    /**
     * Insertar una partición de lote mineral y retornar su ID.
     *
     * @param  array<string, mixed>  $values
     */
    public static function insert_particion(array $values): int
    {
        return (int) DB::table('particion_lote_mineral')->insertGetId($values);
    }

    /**
     * Actualizar campos de `lote_mineral`.
     *
     * @param  array<string, mixed>  $values
     */
    public static function update_lote_fields(int $idLote, array $values): void
    {
        DB::table('lote_mineral')->where('id', $idLote)->update($values);
    }

    /**
     * Actualizar campos de `recepcion_unidad`.
     *
     * @param  array<string, mixed>  $values
     */
    public static function update_recepcion_fields(int $idRecepcion, array $values): void
    {
        DB::table('recepcion_unidad')->where('id', $idRecepcion)->update($values);
    }

    /**
     * Actualizar campos de `particion_lote_mineral`.
     *
     * @param  array<string, mixed>  $values
     */
    public static function update_particion_fields(int $idParticion, array $values): void
    {
        DB::table('particion_lote_mineral')->where('id', $idParticion)->update($values);
    }

    /**
     * Obtener particiones activas de un lote para rebalanceo.
     *
     * @return array<int, object>
     */
    public static function get_particiones_activas_para_rebalanceo(int $idLote): array
    {
        return DB::table('particion_lote_mineral')
            ->select(['id', 'peso_neto', 'peso_final', 'es_bloqueado'])
            ->where('id_lote_mineral', $idLote)
            ->where('estado', EstadoBase::Activo->value)
            ->get()
            ->all();
    }

    /**
     * Obtener IDs de particiones sin ticket dentro de un conjunto dado.
     *
     * @param  array<int, int>  $idParticiones
     * @return array<int, int>
     */
    public static function get_ids_particiones_sin_ticket(array $idParticiones): array
    {
        if (empty($idParticiones)) {
            return [];
        }

        $hasEstaAnulado = TicketBalanzaData::has_esta_anulado();

        return array_map(
            'intval',
            DB::table('particion_lote_mineral')
                ->whereIn('id', $idParticiones)
                ->whereNotExists(static function ($q) use ($hasEstaAnulado): void {
                    $q->select(DB::raw(1))
                        ->from('ticket_balanza')
                        ->whereColumn('ticket_balanza.id_particion_lote_mineral', 'particion_lote_mineral.id');
                    if ($hasEstaAnulado) {
                        $q->where(static function ($w): void {
                            $w->where('ticket_balanza.esta_anulado', 0)->orWhereNull('ticket_balanza.esta_anulado');
                        });
                    }
                })
                ->pluck('id')
                ->all()
        );
    }

    /**
     * Marcar varias particiones como validadas (y bloqueadas si la columna existe).
     *
     * @param  array<int, int>  $idParticiones
     */
    public static function marcar_particiones_validadas(array $idParticiones, int $idEmpleado, string $now): void
    {
        if (empty($idParticiones)) {
            return;
        }

        $placeholders = implode(',', array_fill(0, count($idParticiones), '?'));
        $hasBloqueado = self::has_column_es_bloqueado();
        $bloqueadoClause = $hasBloqueado ? ', es_bloqueado = 1' : '';
        $bloqueadoWhere = $hasBloqueado ? ' AND (es_bloqueado = 0 OR es_bloqueado IS NULL)' : '';

        DB::statement(
            "UPDATE particion_lote_mineral
             SET esta_validado = 1, id_empleado_valida = ?, fecha_hora_validacion = ?{$bloqueadoClause}
             WHERE id IN ({$placeholders}){$bloqueadoWhere}",
            array_merge([$idEmpleado, $now], $idParticiones)
        );
    }

    /**
     * Anexar una entrada de auditoría `RES_CambiosLog` a `lote_mineral.log_cambios`.
     *
     * @param  array<string, mixed>  $logEntry
     */
    public static function append_lote_log_cambios(int $idLote, array $logEntry): void
    {
        $raw = DB::table('lote_mineral')->where('id', $idLote)->value('log_cambios');
        $logs = [];
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $logs = $decoded;
            }
        } elseif (is_array($raw)) {
            $logs = $raw;
        }

        $logs[] = $logEntry;

        DB::table('lote_mineral')->where('id', $idLote)->update([
            'log_cambios' => json_encode($logs, JSON_UNESCAPED_UNICODE),
        ]);
    }

    /**
     * Verificar si un lote tiene valorización viva (`Propuesta` o `Aprobado`)
     * en `valorizacion_compramineral_detalle.id_lote_mineral`.
     */
    public static function get_valorizacion_viva_por_lote(int $idLote): ?object
    {
        $row = DB::selectOne(
            'SELECT vc.id, vc.correlativo, vc.estado, vcd.elemento_quimico
               FROM valorizacion_compramineral_detalle vcd
               INNER JOIN valorizacion_compra vc ON vc.id = vcd.id_valorizacion_compra
              WHERE vcd.id_lote_mineral = :id_lote
                AND vc.estado IN (:estado_propuesta, :estado_aprobado)
              ORDER BY vc.id DESC
              LIMIT 1',
            [
                'id_lote' => $idLote,
                'estado_propuesta' => EstadoValorizacionCompra::Propuesta->value,
                'estado_aprobado' => EstadoValorizacionCompra::Aprobado->value,
            ]
        );

        return $row ?: null;
    }

    /**
     * Obtener tickets del mismo prefijo en un rango numérico con `FOR UPDATE`.
     * Filtra estrictamente en PHP para evitar colisiones con LIKE.
     *
     * @return array<int, object>
     */
    public static function get_tickets_por_prefijo_y_rango_for_update(string $prefijo, int $minNum, int $maxNum): array
    {
        $escapedPrefix = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $prefijo);
        $likePattern = $escapedPrefix.'-%';

        $rows = DB::select(
            'SELECT id, correlativo, numero_correlativo
               FROM ticket_balanza
              WHERE correlativo LIKE :like_prefijo ESCAPE "\\\\"
                AND numero_correlativo BETWEEN :min_num AND :max_num
              ORDER BY numero_correlativo ASC, id ASC
              FOR UPDATE',
            [
                'like_prefijo' => $likePattern,
                'min_num' => $minNum,
                'max_num' => $maxNum,
            ]
        );

        return array_values(array_filter($rows, function (object $row) use ($prefijo): bool {
            $corr = (string) ($row->correlativo ?? '');
            $pos = strrpos($corr, '-');
            if ($pos === false) {
                return false;
            }
            $rowPrefix = substr($corr, 0, $pos);
            $rowSuffix = substr($corr, $pos + 1);

            return $rowPrefix === $prefijo && ctype_digit($rowSuffix);
        }));
    }

    /**
     * Verificar qué tickets están bloqueados por valorización de compra o venta.
     *
     * @param  array<int, int>  $ticketIds
     * @return array<int, array{id_ticket_balanza: int, ticket_correlativo: string, tipo: string, codigo: string, motivo: string}>
     */
    public static function get_bloqueos_tickets(array $ticketIds): array
    {
        $ticketIds = array_values(array_unique(array_filter(array_map('intval', $ticketIds), fn ($id) => $id > 0)));
        if (empty($ticketIds)) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($ticketIds), '?'));
        $vcPropuesta = EstadoValorizacionCompra::Propuesta->value;
        $vcAprobado = EstadoValorizacionCompra::Aprobado->value;
        $vvAnulado = EstadoValorizacionVenta::Anulado->value;

        $bloqueos = [];

        // 1) Lotes directos (`ticket_balanza.id_lote_mineral`).
        $lotesDirectos = DB::select(
            "SELECT
                tb.id AS id_ticket_balanza,
                tb.correlativo AS ticket_correlativo,
                lm.id AS id_lote_mineral,
                lm.correlativo AS codigo,
                lm.esta_valorizado,
                (
                    SELECT CONCAT(COALESCE(vc.correlativo, CONCAT('#', vc.id)), ' (', vc.estado, ')')
                    FROM valorizacion_compramineral_detalle vcd
                    INNER JOIN valorizacion_compra vc ON vc.id = vcd.id_valorizacion_compra
                    WHERE vcd.id_lote_mineral = lm.id
                      AND vc.estado IN (?, ?)
                    ORDER BY vc.id DESC
                    LIMIT 1
                ) AS valorizacion_viva
             FROM ticket_balanza tb
             INNER JOIN lote_mineral lm ON lm.id = tb.id_lote_mineral
             WHERE tb.id IN ({$placeholders})
               AND (lm.estado IS NULL OR lm.estado != 'Eliminado')
               AND (
                   lm.esta_valorizado = 1
                   OR EXISTS (
                       SELECT 1
                       FROM valorizacion_compramineral_detalle vcd
                       INNER JOIN valorizacion_compra vc ON vc.id = vcd.id_valorizacion_compra
                       WHERE vcd.id_lote_mineral = lm.id
                         AND vc.estado IN (?, ?)
                   )
               )",
            array_merge([$vcPropuesta, $vcAprobado], $ticketIds, [$vcPropuesta, $vcAprobado])
        );

        foreach ($lotesDirectos as $row) {
            $motivo = $row->valorizacion_viva
                ? 'En valorización de compra '.$row->valorizacion_viva
                : 'Lote ya valorizado';
            $bloqueos[] = [
                'id_ticket_balanza' => (int) $row->id_ticket_balanza,
                'ticket_correlativo' => (string) $row->ticket_correlativo,
                'tipo' => 'Lote',
                'codigo' => (string) ($row->codigo ?? ('#'.$row->id_lote_mineral)),
                'motivo' => $motivo,
            ];
        }

        // 2) Particiones (`ticket_balanza.id_particion_lote_mineral`).
        $particiones = DB::select(
            "SELECT
                tb.id AS id_ticket_balanza,
                tb.correlativo AS ticket_correlativo,
                plm.id AS id_particion,
                plm.correlativo AS codigo,
                lm.esta_valorizado,
                (
                    SELECT CONCAT(COALESCE(vc.correlativo, CONCAT('#', vc.id)), ' (', vc.estado, ')')
                    FROM valorizacion_compramineral_detalle vcd
                    INNER JOIN valorizacion_compra vc ON vc.id = vcd.id_valorizacion_compra
                    WHERE vcd.id_lote_mineral = lm.id
                      AND vc.estado IN (?, ?)
                    ORDER BY vc.id DESC
                    LIMIT 1
                ) AS valorizacion_viva
             FROM ticket_balanza tb
             INNER JOIN particion_lote_mineral plm ON plm.id = tb.id_particion_lote_mineral
             INNER JOIN lote_mineral lm ON lm.id = plm.id_lote_mineral
             WHERE tb.id IN ({$placeholders})
               AND (plm.estado IS NULL OR plm.estado != 'Eliminado')
               AND (
                   lm.esta_valorizado = 1
                   OR EXISTS (
                       SELECT 1
                       FROM valorizacion_compramineral_detalle vcd
                       INNER JOIN valorizacion_compra vc ON vc.id = vcd.id_valorizacion_compra
                       WHERE vcd.id_lote_mineral = lm.id
                         AND vc.estado IN (?, ?)
                   )
               )",
            array_merge([$vcPropuesta, $vcAprobado], $ticketIds, [$vcPropuesta, $vcAprobado])
        );

        foreach ($particiones as $row) {
            $motivo = $row->valorizacion_viva
                ? 'Lote padre en valorización de compra '.$row->valorizacion_viva
                : 'Lote padre ya valorizado';
            $bloqueos[] = [
                'id_ticket_balanza' => (int) $row->id_ticket_balanza,
                'ticket_correlativo' => (string) $row->ticket_correlativo,
                'tipo' => 'Partición',
                'codigo' => (string) ($row->codigo ?? ('#'.$row->id_particion)),
                'motivo' => $motivo,
            ];
        }

        // 3) Despachos (`ticket_balanza.id_distribucion_detalle`).
        $despachos = DB::select(
            "SELECT
                tb.id AS id_ticket_balanza,
                tb.correlativo AS ticket_correlativo,
                dd.id AS id_despacho_detalle,
                COALESCE(dd.codigo_preliminar, d.correlativo, CONCAT('DD-', dd.id)) AS codigo,
                dd.esta_valorizado_oro,
                dd.esta_valorizado_plata,
                (
                    SELECT CONCAT(COALESCE(vv.correlativo, CONCAT('#', vv.id)), ' (', vv.estado, ')')
                    FROM valorizacion_venta_detalle vvd
                    INNER JOIN valorizacion_venta vv ON vv.id = vvd.id_valorizacion_venta
                    WHERE vvd.id_despacho_detalle = dd.id
                      AND (vv.estado IS NULL OR vv.estado <> ?)
                    ORDER BY vv.id DESC
                    LIMIT 1
                ) AS valorizacion_venta_viva
             FROM ticket_balanza tb
             INNER JOIN distribucion_detalle ddt ON ddt.id = tb.id_distribucion_detalle
             INNER JOIN despacho_detalle dd ON dd.id = ddt.id_despacho_detalle
             LEFT JOIN despacho d ON d.id = dd.id_despacho
             WHERE tb.id IN ({$placeholders})
               AND (
                   dd.esta_valorizado_oro = 1
                   OR dd.esta_valorizado_plata = 1
                   OR EXISTS (
                       SELECT 1
                       FROM valorizacion_venta_detalle vvd
                       INNER JOIN valorizacion_venta vv ON vv.id = vvd.id_valorizacion_venta
                       WHERE vvd.id_despacho_detalle = dd.id
                         AND (vv.estado IS NULL OR vv.estado <> ?)
                   )
               )",
            array_merge([$vvAnulado], $ticketIds, [$vvAnulado])
        );

        foreach ($despachos as $row) {
            if ($row->valorizacion_venta_viva) {
                $motivo = 'En valorización de venta '.$row->valorizacion_venta_viva;
            } else {
                $elementos = [];
                if ((bool) $row->esta_valorizado_oro) {
                    $elementos[] = 'Oro';
                }
                if ((bool) $row->esta_valorizado_plata) {
                    $elementos[] = 'Plata';
                }
                $motivo = 'Despacho ya valorizado ('.implode('/', $elementos).')';
            }

            $bloqueos[] = [
                'id_ticket_balanza' => (int) $row->id_ticket_balanza,
                'ticket_correlativo' => (string) $row->ticket_correlativo,
                'tipo' => 'Despacho',
                'codigo' => (string) $row->codigo,
                'motivo' => $motivo,
            ];
        }

        return $bloqueos;
    }

    /**
     * Actualizar correlativo y numero_correlativo de un ticket_balanza.
     */
    public static function actualizar_ticket_correlativo(int $idTicket, string $correlativo, ?int $numeroCorrelativo = null): void
    {
        $update = ['correlativo' => $correlativo];
        if ($numeroCorrelativo !== null) {
            $update['numero_correlativo'] = $numeroCorrelativo;
        }

        DB::table('ticket_balanza')->where('id', $idTicket)->update($update);
    }

    /**
     * Verifica si la columna `esta_anulado` existe en `ticket_balanza`.
     */
    public static function has_column_ticket_esta_anulado(): bool
    {
        return Schema::hasColumn('ticket_balanza', 'esta_anulado');
    }

    /**
     * Obtiene los usos activos de un correlativo en `ticket_balanza` (no bloqueante).
     *
     * @return array<int, array{id_ticket_balanza: int, tipo: string, codigo: string}>
     */
    public static function get_usos_ticket_correlativo(string $correlativo, ?int $excluirTicketId = null): array
    {
        $where = 'tb.correlativo = ?';
        $params = [$correlativo];

        if ($excluirTicketId !== null && $excluirTicketId > 0) {
            $where .= ' AND tb.id <> ?';
            $params[] = $excluirTicketId;
        }

        if (self::has_column_ticket_esta_anulado()) {
            $where .= ' AND (tb.esta_anulado = 0 OR tb.esta_anulado IS NULL)';
        }

        $rows = DB::select(
            "SELECT
                tb.id AS id_ticket_balanza,
                lm.id AS id_lote,
                lm.correlativo AS lote_correlativo,
                plm.id AS id_particion,
                plm.correlativo AS particion_correlativo,
                ddt.id AS id_distribucion_detalle
             FROM ticket_balanza tb
             LEFT JOIN lote_mineral lm ON lm.id = tb.id_lote_mineral
             LEFT JOIN particion_lote_mineral plm ON plm.id = tb.id_particion_lote_mineral
             LEFT JOIN distribucion_detalle ddt ON ddt.id = tb.id_distribucion_detalle
             WHERE {$where}
             ORDER BY tb.id ASC",
            $params
        );

        $usos = [];
        foreach ($rows as $row) {
            if ($row->id_lote !== null) {
                $usos[] = [
                    'id_ticket_balanza' => (int) $row->id_ticket_balanza,
                    'tipo' => 'Lote',
                    'codigo' => (string) ($row->lote_correlativo ?? ('#'.$row->id_lote)),
                ];
            } elseif ($row->id_particion !== null) {
                $usos[] = [
                    'id_ticket_balanza' => (int) $row->id_ticket_balanza,
                    'tipo' => 'Partición',
                    'codigo' => (string) ($row->particion_correlativo ?? ('#'.$row->id_particion)),
                ];
            } elseif ($row->id_distribucion_detalle !== null) {
                $usos[] = [
                    'id_ticket_balanza' => (int) $row->id_ticket_balanza,
                    'tipo' => 'Despacho',
                    'codigo' => '#'.$row->id_distribucion_detalle,
                ];
            } else {
                $usos[] = [
                    'id_ticket_balanza' => (int) $row->id_ticket_balanza,
                    'tipo' => 'Ticket',
                    'codigo' => '#'.$row->id_ticket_balanza,
                ];
            }
        }

        return $usos;
    }

    /**
     * Obtiene el siguiente número libre para un prefijo diario DDMMYY.
     */
    public static function get_siguiente_numero_ticket_fecha(string $prefijoDmy): int
    {
        $row = DB::selectOne(
            'SELECT COALESCE(MAX(numero_correlativo), 0) AS max_num
             FROM ticket_balanza
             WHERE correlativo LIKE ?',
            [$prefijoDmy.'-%']
        );

        return ((int) ($row->max_num ?? 0)) + 1;
    }

    /**
     * Marca un ticket anterior como anulado para auditoría y completa las referencias
     * de entidad si estaban nulas.
     */
    public static function anular_ticket_balanza(
        int $idTicket,
        ?int $idLote = null,
        ?int $idParticion = null
    ): void {
        $ticket = DB::table('ticket_balanza')->where('id', $idTicket)->first();
        if (! $ticket) {
            return;
        }

        $update = [];
        if (self::has_column_ticket_esta_anulado()) {
            $update['esta_anulado'] = 1;
        }
        if ($idLote !== null && ($ticket->id_lote_mineral ?? null) === null) {
            $update['id_lote_mineral'] = $idLote;
        }
        if ($idParticion !== null && ($ticket->id_particion_lote_mineral ?? null) === null) {
            $update['id_particion_lote_mineral'] = $idParticion;
        }

        if (! empty($update)) {
            DB::table('ticket_balanza')->where('id', $idTicket)->update($update);
        }
    }

    /**
     * Trae una sola particion con todos los joins necesarios.
     */
    public static function get_particion_hydrated(int $idParticion): ?object
    {
        $bloqueadoExpr = self::has_column_es_bloqueado()
            ? 'plm.es_bloqueado'
            : '0 AS es_bloqueado';
        $hasIdCliente = self::has_column_lote_id_cliente();
        $clienteSelect = $hasIdCliente
            ? 'lm.id_cliente, cli.razon_social AS cliente_razon_social,'
            : 'NULL AS id_cliente, NULL AS cliente_razon_social,';
        $clienteJoin = $hasIdCliente
            ? 'LEFT JOIN cliente cli ON cli.id = lm.id_cliente'
            : '';

        $sql = "
            SELECT
                plm.id,
                plm.id_lote_mineral,
                tb.id AS id_ticket_balanza,
                plm.id_recepcion_unidad,
                plm.correlativo,
                plm.particion,
                plm.peso_inicial,
                plm.fecha_hora_peso_inicial,
                plm.peso_final,
                plm.fecha_hora_peso_final,
                plm.peso_neto,
                plm.estado,
                plm.esta_validado,
                plm.id_empleado_valida,
                plm.fecha_hora_validacion,
                {$bloqueadoExpr},
                tb.correlativo AS ticket_correlativo,
                tb.numero_correlativo AS ticket_numero_correlativo,
                lm.esta_valorizado AS lote_esta_valorizado,
                lm.particionado_desde_balanza AS lote_particionado_desde_balanza,
                EXISTS (
                    SELECT 1
                    FROM valorizacion_compramineral_detalle vcd
                    INNER JOIN valorizacion_compra vc ON vc.id = vcd.id_valorizacion_compra
                    WHERE vcd.id_lote_mineral = lm.id
                      AND vc.estado IN (:vc_propuesta, :vc_aprobado)
                ) AS lote_tiene_valorizacion_viva,
                {$clienteSelect}
                COALESCE(gui_p.id_punto_origen, ge.id_punto_origen) AS id_punto_origen,
                po.direccion AS punto_origen_direccion,
                COALESCE(gui_p.guia_remitente, ge.guia_remitente) AS guia_remitente,
                COALESCE(gui_p.guia_transportista, ge.guia_transportista) AS guia_transportista,
                COALESCE(gui_p.numero_contacto, ge.numero_contacto) AS numero_contacto,
                lm.fecha_muestreo,
                ru.es_recepcion_ficticia,
                ru.tipo_ingreso,
                ru.id_vehiculo,
                ru.id_vehiculo_carreta,
                ru.id_conductor,
                ru.id_sucursal,
                ru.id_empresa_transporte,
                ru.id_tipo_vehiculo,
                COALESCE(lm.id_proveedor_minero, prp.id_proveedor_minero) AS id_proveedor_minero,
                ru.fecha_hora_ingreso,
                ru.fecha_hora_salida,
                v.placa AS vehiculo_placa,
                v.tara AS vehiculo_tara,
                v.capacidad AS vehiculo_capacidad,
                vc.placa AS vehiculo_carreta_placa
            FROM particion_lote_mineral plm
            ".TicketBalanzaData::join_activo_particion('plm.id', 'tb')."
            LEFT JOIN recepcion_unidad ru ON ru.id = plm.id_recepcion_unidad
            ".self::join_proveedor_principal('ru').'
            LEFT JOIN lote_mineral lm ON lm.id = plm.id_lote_mineral
            '.$clienteJoin.'
            '.self::join_guia_particion('plm', 'gui_p').'
            '.self::join_guia_entrada_lote('COALESCE(plm.id_recepcion_unidad, lm.id_recepcion_unidad)', 'lm.id_proveedor_minero', 'ge', $hasIdCliente ? 'lm.id_cliente' : null).'
            LEFT JOIN punto_guia po ON po.id = COALESCE(gui_p.id_punto_origen, ge.id_punto_origen)
            LEFT JOIN vehiculo v ON v.id = ru.id_vehiculo
            LEFT JOIN vehiculo vc ON vc.id = ru.id_vehiculo_carreta
            WHERE plm.id = :id
            LIMIT 1
        ';

        $row = DB::selectOne($sql, [
            'id' => $idParticion,
            'vc_propuesta' => EstadoValorizacionCompra::Propuesta->value,
            'vc_aprobado' => EstadoValorizacionCompra::Aprobado->value,
        ]);

        if (! $row) {
            return null;
        }

        $row->id = (int) $row->id;
        $row->id_lote_mineral = (int) $row->id_lote_mineral;
        $row->id_ticket_balanza = $row->id_ticket_balanza !== null ? (int) $row->id_ticket_balanza : null;
        $row->ticket_correlativo = $row->ticket_correlativo !== null ? (string) $row->ticket_correlativo : null;
        $row->ticket_numero_correlativo = $row->ticket_numero_correlativo !== null ? (int) $row->ticket_numero_correlativo : null;
        $row->lote_esta_valorizado = (bool) ($row->lote_esta_valorizado ?? 0);
        $row->lote_particionado_desde_balanza = (bool) ($row->lote_particionado_desde_balanza ?? 0);
        $row->lote_tiene_valorizacion_viva = (bool) ($row->lote_tiene_valorizacion_viva ?? 0);
        $row->es_recepcion_ficticia = (bool) ($row->es_recepcion_ficticia ?? 0);
        $row->tipo_ingreso = isset($row->tipo_ingreso) && $row->tipo_ingreso !== null ? (string) $row->tipo_ingreso : null;
        $row->id_cliente = isset($row->id_cliente) && $row->id_cliente !== null ? (int) $row->id_cliente : null;
        $row->cliente_razon_social = isset($row->cliente_razon_social) && $row->cliente_razon_social !== null ? (string) $row->cliente_razon_social : null;
        $row->id_punto_origen = $row->id_punto_origen !== null ? (int) $row->id_punto_origen : null;
        $row->punto_origen_direccion = $row->punto_origen_direccion !== null ? (string) $row->punto_origen_direccion : null;
        $row->guia_remitente = isset($row->guia_remitente) && $row->guia_remitente !== null ? (string) $row->guia_remitente : null;
        $row->guia_transportista = isset($row->guia_transportista) && $row->guia_transportista !== null ? (string) $row->guia_transportista : null;
        $row->numero_contacto = isset($row->numero_contacto) && $row->numero_contacto !== null ? (string) $row->numero_contacto : null;
        $row->fecha_muestreo = $row->fecha_muestreo !== null ? (string) $row->fecha_muestreo : null;
        $row->id_recepcion_unidad = $row->id_recepcion_unidad !== null ? (int) $row->id_recepcion_unidad : null;
        $row->peso_inicial = (float) ($row->peso_inicial ?? 0);
        $row->peso_final = (float) ($row->peso_final ?? 0);
        $row->peso_neto = (float) ($row->peso_neto ?? 0);
        $row->es_bloqueado = (bool) $row->es_bloqueado;
        $row->esta_validado = (bool) ($row->esta_validado ?? 0);
        $row->id_empleado_valida = $row->id_empleado_valida !== null ? (int) $row->id_empleado_valida : null;
        $row->fecha_hora_validacion = $row->fecha_hora_validacion !== null ? (string) $row->fecha_hora_validacion : null;
        $row->id_vehiculo = $row->id_vehiculo !== null ? (int) $row->id_vehiculo : null;
        $row->id_vehiculo_carreta = $row->id_vehiculo_carreta !== null ? (int) $row->id_vehiculo_carreta : null;
        $row->id_conductor = $row->id_conductor !== null ? (int) $row->id_conductor : null;
        $row->id_sucursal = $row->id_sucursal !== null ? (int) $row->id_sucursal : null;
        $row->id_empresa_transporte = $row->id_empresa_transporte !== null ? (int) $row->id_empresa_transporte : null;
        $row->id_tipo_vehiculo = $row->id_tipo_vehiculo !== null ? (int) $row->id_tipo_vehiculo : null;
        $row->id_proveedor_minero = $row->id_proveedor_minero !== null ? (int) $row->id_proveedor_minero : null;
        $row->vehiculo_tara = $row->vehiculo_tara !== null ? (float) $row->vehiculo_tara : null;
        $row->vehiculo_capacidad = $row->vehiculo_capacidad !== null ? (float) $row->vehiculo_capacidad : null;

        return $row;
    }

    /**
     * Verifica si la columna `es_bloqueado` existe en `particion_lote_mineral`.
     */
    public static function has_column_es_bloqueado(): bool
    {
        $rows = DB::select(
            "SELECT COUNT(*) AS c
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = 'particion_lote_mineral'
               AND COLUMN_NAME = 'es_bloqueado'"
        );

        return ((int) ($rows[0]->c ?? 0)) > 0;
    }

    /**
     * Listar todas las particiones activas de un lote.
     *
     * @return array<int, object>
     */
    public static function get_particiones(int $idLote): array
    {
        $bloqueadoExpr = self::has_column_es_bloqueado()
            ? 'plm.es_bloqueado'
            : '0 AS es_bloqueado';
        $hasIdCliente = self::has_column_lote_id_cliente();
        $clienteSelect = $hasIdCliente
            ? 'lm.id_cliente, cli.razon_social AS cliente_razon_social,'
            : 'NULL AS id_cliente, NULL AS cliente_razon_social,';
        $clienteJoin = $hasIdCliente
            ? 'LEFT JOIN cliente cli ON cli.id = lm.id_cliente'
            : '';

        $sql = "
            SELECT
                plm.id,
                plm.id_lote_mineral,
                tb.id AS id_ticket_balanza,
                plm.id_recepcion_unidad,
                plm.correlativo,
                plm.particion,
                plm.peso_inicial,
                plm.fecha_hora_peso_inicial,
                plm.peso_final,
                plm.fecha_hora_peso_final,
                plm.peso_neto,
                plm.estado,
                plm.esta_validado,
                plm.id_empleado_valida,
                plm.fecha_hora_validacion,
                {$bloqueadoExpr},
                tb.correlativo AS ticket_correlativo,
                tb.numero_correlativo AS ticket_numero_correlativo,
                lm.esta_valorizado AS lote_esta_valorizado,
                lm.particionado_desde_balanza AS lote_particionado_desde_balanza,
                EXISTS (
                    SELECT 1
                    FROM valorizacion_compramineral_detalle vcd
                    INNER JOIN valorizacion_compra vc ON vc.id = vcd.id_valorizacion_compra
                    WHERE vcd.id_lote_mineral = lm.id
                      AND vc.estado IN (:vc_propuesta, :vc_aprobado)
                ) AS lote_tiene_valorizacion_viva,
                {$clienteSelect}
                COALESCE(gui_p.id_punto_origen, ge.id_punto_origen) AS id_punto_origen,
                po.direccion AS punto_origen_direccion,
                COALESCE(gui_p.guia_remitente, ge.guia_remitente) AS guia_remitente,
                COALESCE(gui_p.guia_transportista, ge.guia_transportista) AS guia_transportista,
                COALESCE(gui_p.numero_contacto, ge.numero_contacto) AS numero_contacto,
                lm.fecha_muestreo,
                ru.es_recepcion_ficticia,
                ru.tipo_ingreso,
                ru.id_vehiculo,
                ru.id_vehiculo_carreta,
                ru.id_conductor,
                ru.id_sucursal,
                ru.id_empresa_transporte,
                ru.id_tipo_vehiculo,
                COALESCE(lm.id_proveedor_minero, prp.id_proveedor_minero, prp_padre.id_proveedor_minero) AS id_proveedor_minero,
                ru.fecha_hora_ingreso,
                ru.fecha_hora_salida,
                v.placa AS vehiculo_placa,
                v.tara AS vehiculo_tara,
                v.capacidad AS vehiculo_capacidad,
                vc.placa AS vehiculo_carreta_placa,
                prov.razon_social AS proveedor_razon_social,
                prov.ruc AS proveedor_ruc,
                lm.observaciones
            FROM particion_lote_mineral plm
            ".TicketBalanzaData::join_activo_particion('plm.id', 'tb')."
            LEFT JOIN recepcion_unidad ru ON ru.id = plm.id_recepcion_unidad
            ".self::join_proveedor_principal('ru').'
            LEFT JOIN vehiculo v ON v.id = ru.id_vehiculo
            LEFT JOIN vehiculo vc ON vc.id = ru.id_vehiculo_carreta
            LEFT JOIN lote_mineral lm ON lm.id = plm.id_lote_mineral
            '.$clienteJoin.'
            '.self::join_guia_particion('plm', 'gui_p').'
            '.self::join_guia_entrada_lote('COALESCE(plm.id_recepcion_unidad, lm.id_recepcion_unidad)', 'lm.id_proveedor_minero', 'ge', $hasIdCliente ? 'lm.id_cliente' : null).'
            LEFT JOIN punto_guia po ON po.id = COALESCE(gui_p.id_punto_origen, ge.id_punto_origen)
            LEFT JOIN recepcion_unidad ru_padre ON ru_padre.id = lm.id_recepcion_unidad
            '.self::join_proveedor_principal('ru_padre', 'prp_padre').'
            LEFT JOIN proveedor prov ON prov.id = COALESCE(lm.id_proveedor_minero, prp.id_proveedor_minero, prp_padre.id_proveedor_minero)
            WHERE plm.id_lote_mineral = :id_lote
              AND plm.estado = :estado_particion_activo
            ORDER BY plm.id ASC
        ';

        $rows = DB::select($sql, [
            'id_lote' => $idLote,
            'estado_particion_activo' => EstadoBase::Activo->value,
            'vc_propuesta' => EstadoValorizacionCompra::Propuesta->value,
            'vc_aprobado' => EstadoValorizacionCompra::Aprobado->value,
        ]);

        return array_map(function ($r) {
            $r->id = (int) $r->id;
            $r->id_lote_mineral = (int) $r->id_lote_mineral;
            $r->id_ticket_balanza = $r->id_ticket_balanza !== null ? (int) $r->id_ticket_balanza : null;
            $r->ticket_correlativo = $r->ticket_correlativo !== null ? (string) $r->ticket_correlativo : null;
            $r->ticket_numero_correlativo = $r->ticket_numero_correlativo !== null ? (int) $r->ticket_numero_correlativo : null;
            $r->lote_esta_valorizado = (bool) ($r->lote_esta_valorizado ?? 0);
            $r->lote_particionado_desde_balanza = (bool) ($r->lote_particionado_desde_balanza ?? 0);
            $r->lote_tiene_valorizacion_viva = (bool) ($r->lote_tiene_valorizacion_viva ?? 0);
            $r->es_recepcion_ficticia = (bool) ($r->es_recepcion_ficticia ?? 0);
            $r->tipo_ingreso = isset($r->tipo_ingreso) && $r->tipo_ingreso !== null ? (string) $r->tipo_ingreso : null;
            $r->id_cliente = isset($r->id_cliente) && $r->id_cliente !== null ? (int) $r->id_cliente : null;
            $r->cliente_razon_social = isset($r->cliente_razon_social) && $r->cliente_razon_social !== null ? (string) $r->cliente_razon_social : null;
            $r->id_punto_origen = $r->id_punto_origen !== null ? (int) $r->id_punto_origen : null;
            $r->punto_origen_direccion = $r->punto_origen_direccion !== null ? (string) $r->punto_origen_direccion : null;
            $r->guia_remitente = isset($r->guia_remitente) && $r->guia_remitente !== null ? (string) $r->guia_remitente : null;
            $r->guia_transportista = isset($r->guia_transportista) && $r->guia_transportista !== null ? (string) $r->guia_transportista : null;
            $r->numero_contacto = isset($r->numero_contacto) && $r->numero_contacto !== null ? (string) $r->numero_contacto : null;
            $r->fecha_muestreo = $r->fecha_muestreo !== null ? (string) $r->fecha_muestreo : null;
            $r->id_recepcion_unidad = $r->id_recepcion_unidad !== null ? (int) $r->id_recepcion_unidad : null;
            $r->peso_inicial = (float) ($r->peso_inicial ?? 0);
            $r->peso_final = (float) ($r->peso_final ?? 0);
            $r->peso_neto = (float) ($r->peso_neto ?? 0);
            $r->es_bloqueado = (bool) $r->es_bloqueado;
            $r->esta_validado = (bool) ($r->esta_validado ?? 0);
            $r->observaciones = isset($r->observaciones) && $r->observaciones !== null ? (string) $r->observaciones : null;
            $r->id_empleado_valida = $r->id_empleado_valida !== null ? (int) $r->id_empleado_valida : null;
            $r->fecha_hora_validacion = $r->fecha_hora_validacion !== null ? (string) $r->fecha_hora_validacion : null;
            $r->id_vehiculo = $r->id_vehiculo !== null ? (int) $r->id_vehiculo : null;
            $r->id_vehiculo_carreta = $r->id_vehiculo_carreta !== null ? (int) $r->id_vehiculo_carreta : null;
            $r->id_conductor = $r->id_conductor !== null ? (int) $r->id_conductor : null;
            $r->id_sucursal = $r->id_sucursal !== null ? (int) $r->id_sucursal : null;
            $r->id_empresa_transporte = $r->id_empresa_transporte !== null ? (int) $r->id_empresa_transporte : null;
            $r->id_tipo_vehiculo = $r->id_tipo_vehiculo !== null ? (int) $r->id_tipo_vehiculo : null;
            $r->id_proveedor_minero = $r->id_proveedor_minero !== null ? (int) $r->id_proveedor_minero : null;
            $r->vehiculo_tara = $r->vehiculo_tara !== null ? (float) $r->vehiculo_tara : null;
            $r->vehiculo_capacidad = $r->vehiculo_capacidad !== null ? (float) $r->vehiculo_capacidad : null;

            return $r;
        }, $rows);
    }

    /**
     * Suma de peso_neto de particiones activas de un lote.
     */
    public static function get_suma_peso_neto_particiones(int $idLote): float
    {
        $sum = DB::table('particion_lote_mineral')
            ->where('id_lote_mineral', $idLote)
            ->where('estado', EstadoBase::Activo->value)
            ->sum('peso_neto');

        return (float) ($sum ?? 0);
    }

    /**
     * Contar particiones activas de un lote.
     */
    public static function count_particiones(int $idLote): int
    {
        return (int) DB::table('particion_lote_mineral')
            ->where('id_lote_mineral', $idLote)
            ->where('estado', EstadoBase::Activo->value)
            ->count();
    }

    /**
     * Obtener la información completa para el Ticket de Balanza de una partición.
     */
    public static function get_ticket_balanza_particion(int $idParticion): ?array
    {
        $sql = "
        SELECT
            plm.id_lote_mineral AS id_lote,
            plm.correlativo AS correlativo,
            tb.id AS ticket_numero,
            tb.correlativo AS ticket_correlativo,
            tb.numero_correlativo AS ticket_numero_correlativo,
            tb.created_at AS fecha_impresion,

            vh.placa AS placa,

            lot.tipo_producto,
            lot.tipo_mineral,

            COALESCE(gui_p.guia_remitente, gui.guia_remitente) AS guia_remision,

            pr.ruc AS ruc_proveedor,
            pr.razon_social AS proveedor,

            CONCAT(COALESCE(cnd.apellido, ''), ' ', COALESCE(cnd.nombre, '')) AS conductor,
            cnd.numero_licencia AS licencia_conductor,

            emp.razon_social AS empresa_transporte,

            CASE
                WHEN COALESCE(gui_p.sin_guia_transportista, gui.sin_guia_transportista, 0) = 1
                  OR COALESCE(gui_p.guia_transportista, gui.guia_transportista) IS NULL
                  OR COALESCE(gui_p.guia_transportista, gui.guia_transportista) = ''
                THEN NULL
                ELSE COALESCE(gui_p.guia_transportista, gui.guia_transportista)
            END AS guia_transporte,

            sc.nombre AS nombre_sucursal,
            sc.direccion AS direccion_sucursal,
            dep_sc.nombre AS departamento_sucursal,
            prv_sc.nombre AS provincia_sucursal,
            dis_sc.nombre AS distrito_sucursal,

            cns_origen.nombre          AS nombre_concesion,
            cns_origen.codigo_reinfo   AS codigo_reinfo_concesion,
            dep_cori.nombre            AS departamento_concesion,
            prv_cori.nombre            AS provincia_concesion,
            dis_cori.nombre            AS distrito_concesion,
            po.direccion               AS punto_origen_direccion,
            po.direccion               AS zona_origen_nombre,

            lot.observaciones AS observaciones,
            NULL AS observacion_peso_inicial,
            NULL AS observacion_peso_final,

            plm.fecha_hora_peso_inicial                AS fecha_hora_peso_bruto,
            plm.peso_inicial AS peso_bruto,
            plm.fecha_hora_peso_final                  AS fecha_hora_peso_tara,
            plm.peso_final AS peso_tara,
            plm.peso_neto AS peso_neto,

            CONCAT(COALESCE(eml.apellido, ''), ' ', COALESCE(eml.nombre, '')) AS operador,
            eml.dni AS dni_operador,
            cr.nombre AS cargo_operador

        FROM particion_lote_mineral plm
        INNER JOIN lote_mineral lot ON lot.id = plm.id_lote_mineral
        ".TicketBalanzaData::join_activo_particion('plm.id', 'tb').'
        '.self::join_guia_particion('plm', 'gui_p').'
        '.self::join_guia_lote('lot', 'gui').'
        LEFT JOIN recepcion_unidad rec ON rec.id = plm.id_recepcion_unidad
        '.self::join_proveedor_principal('rec').'
        LEFT JOIN vehiculo vh ON vh.id = rec.id_vehiculo
        LEFT JOIN proveedor pr ON pr.id = COALESCE(lot.id_proveedor_minero, gui_p.id_proveedor_emisor, gui.id_proveedor_emisor, prp.id_proveedor_minero)
        LEFT JOIN conductor cnd ON cnd.id = rec.id_conductor
        LEFT JOIN empresa_transporte emp ON emp.id = rec.id_empresa_transporte
        LEFT JOIN sucursal sc ON sc.id = rec.id_sucursal
        LEFT JOIN departamento dep_sc ON dep_sc.id = sc.id_departamento
        LEFT JOIN provincia prv_sc ON prv_sc.id = sc.id_provincia
        LEFT JOIN distrito dis_sc ON dis_sc.id = sc.id_distrito
        LEFT JOIN concesion cns_origen ON cns_origen.id = COALESCE(gui_p.id_concesion, gui.id_concesion)
        LEFT JOIN departamento dep_cori ON dep_cori.id = cns_origen.id_departamento
        LEFT JOIN provincia    prv_cori ON prv_cori.id = cns_origen.id_provincia
        LEFT JOIN distrito     dis_cori ON dis_cori.id = cns_origen.id_distrito
        LEFT JOIN punto_guia po ON po.id = COALESCE(gui_p.id_punto_origen, gui.id_punto_origen)
        LEFT JOIN empleado eml ON eml.id = rec.id_empleado_recepcion
        LEFT JOIN cargo cr ON cr.id = eml.id_cargo
        WHERE plm.id = :id_particion
        LIMIT 1
        ';

        $item = DB::selectOne($sql, ['id_particion' => $idParticion]);
        if ($item) {
            $item->peso_bruto = $item->peso_bruto !== null ? (float) $item->peso_bruto : null;
            $item->peso_tara = $item->peso_tara !== null ? (float) $item->peso_tara : null;
            $item->peso_neto = $item->peso_neto !== null ? (float) $item->peso_neto : null;
            $item->ticket_numero_correlativo = $item->ticket_numero_correlativo !== null ? (int) $item->ticket_numero_correlativo : null;

            GuiasData::aplicar_guia_recepcion(
                $item,
                (int) $item->id_lote,
                $idParticion
            );

            return (array) $item;
        }

        return null;
    }

    /**
     * Trae, en una sola query, las particiones activas + datos de recepcion + lote
     * para evaluar reglas de validación sobre uno o varios lotes.
     *
     * @param  array<int, int>  $idLotes
     * @return array<int, array<string, mixed>>
     */
    public static function get_evaluacion_validacion(array $idLotes): array
    {
        $idLotes = array_values(array_unique(array_filter(array_map('intval', $idLotes), fn ($v) => $v > 0)));
        if (empty($idLotes)) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($idLotes), '?'));
        $sql = '
            SELECT
                plm.id AS id_particion,
                plm.id_lote_mineral,
                lm.correlativo AS lote_correlativo,
                lm.peso_neto AS lote_peso_neto,
                plm.particion,
                plm.peso_inicial,
                plm.peso_final,
                plm.peso_neto,
                plm.fecha_hora_peso_inicial,
                plm.fecha_hora_peso_final,
                plm.estado,
                ru.id_vehiculo,
                ru.id_conductor,
                ru.id_empresa_transporte,
                ru.id_tipo_vehiculo,
                COALESCE(lm.id_proveedor_minero, prp.id_proveedor_minero, prp_padre.id_proveedor_minero) AS id_proveedor_minero,
                ru.fecha_hora_ingreso,
                ru.fecha_hora_salida
            FROM particion_lote_mineral plm
            INNER JOIN lote_mineral lm ON lm.id = plm.id_lote_mineral
            LEFT JOIN recepcion_unidad ru ON ru.id = plm.id_recepcion_unidad
            '.self::join_proveedor_principal('ru').'
            LEFT JOIN recepcion_unidad ru_padre ON ru_padre.id = lm.id_recepcion_unidad
            '.self::join_proveedor_principal('ru_padre', 'prp_padre')."
            WHERE plm.id_lote_mineral IN ({$placeholders})
              AND plm.estado = 'Activo'
            ORDER BY plm.id_lote_mineral ASC, plm.id ASC
        ";

        $rows = DB::select($sql, $idLotes);

        $evaluacion = [];
        foreach ($idLotes as $id) {
            $evaluacion[$id] = [
                'lote_correlativo' => null,
                'peso_neto_lote' => 0.0,
                'suma_pesos_netos' => 0.0,
                'diferencia_suma' => 0.0,
                'cumple_suma' => false,
                'particiones' => [],
                'lote_cumple' => false,
            ];
        }

        foreach ($rows as $r) {
            $idLote = (int) $r->id_lote_mineral;
            $idPart = (int) $r->id_particion;

            $evaluacion[$idLote]['lote_correlativo'] = (string) ($r->lote_correlativo ?? '');
            $evaluacion[$idLote]['peso_neto_lote'] = (float) ($r->lote_peso_neto ?? 0);
            $evaluacion[$idLote]['suma_pesos_netos'] += (float) ($r->peso_neto ?? 0);

            $pesoInicial = (float) ($r->peso_inicial ?? 0);
            $pesoFinal = (float) ($r->peso_final ?? 0);
            $pesoNeto = (float) ($r->peso_neto ?? 0);

            $camposFaltantes = [];

            if ($pesoInicial <= 0) {
                $camposFaltantes[] = 'peso_inicial';
            }
            if ($pesoFinal <= 0) {
                $camposFaltantes[] = 'peso_final';
            }
            if ($pesoNeto <= 0) {
                $camposFaltantes[] = 'peso_neto';
            }

            $cumplePesos = empty($camposFaltantes);

            if (empty($r->fecha_hora_peso_inicial)) {
                $camposFaltantes[] = 'fecha_hora_peso_inicial';
            }
            if (empty($r->fecha_hora_peso_final)) {
                $camposFaltantes[] = 'fecha_hora_peso_final';
            }

            $cumpleFechas = $cumplePesos
                && ! in_array('fecha_hora_peso_inicial', $camposFaltantes, true)
                && ! in_array('fecha_hora_peso_final', $camposFaltantes, true);

            if (empty($r->id_vehiculo)) {
                $camposFaltantes[] = 'recepcion.id_vehiculo';
            }
            if (empty($r->id_conductor)) {
                $camposFaltantes[] = 'recepcion.id_conductor';
            }
            if (empty($r->id_empresa_transporte)) {
                $camposFaltantes[] = 'recepcion.id_empresa_transporte';
            }
            if (empty($r->id_tipo_vehiculo)) {
                $camposFaltantes[] = 'recepcion.id_tipo_vehiculo';
            }
            if (empty($r->id_proveedor_minero)) {
                $camposFaltantes[] = 'recepcion.id_proveedor_minero';
            }
            if (empty($r->fecha_hora_ingreso)) {
                $camposFaltantes[] = 'recepcion.fecha_hora_ingreso';
            }

            $cumpleRecepcion = ! in_array('recepcion.id_vehiculo', $camposFaltantes, true)
                && ! in_array('recepcion.id_conductor', $camposFaltantes, true)
                && ! in_array('recepcion.id_empresa_transporte', $camposFaltantes, true)
                && ! in_array('recepcion.id_tipo_vehiculo', $camposFaltantes, true)
                && ! in_array('recepcion.id_proveedor_minero', $camposFaltantes, true)
                && ! in_array('recepcion.fecha_hora_ingreso', $camposFaltantes, true);

            $cumple = $cumplePesos && $cumpleFechas && $cumpleRecepcion;

            $evaluacion[$idLote]['particiones'][$idPart] = [
                'id' => $idPart,
                'particion' => (string) ($r->particion ?? ''),
                'estado' => (string) ($r->estado ?? ''),
                'cumple_pesos' => $cumplePesos,
                'cumple_fechas' => $cumpleFechas,
                'cumple_recepcion' => $cumpleRecepcion,
                'cumple' => $cumple,
                'campos_faltantes' => array_values(array_unique($camposFaltantes)),
            ];
        }

        foreach ($evaluacion as $idLote => &$eval) {
            $suma = round((float) $eval['suma_pesos_netos'], 2);
            $pesoLote = round((float) $eval['peso_neto_lote'], 2);
            $diferencia = round(abs($pesoLote - $suma), 2);

            $eval['suma_pesos_netos'] = $suma;
            $eval['diferencia_suma'] = $diferencia;
            $eval['cumple_suma'] = $diferencia <= 0.01;

            $particionesActivas = $eval['particiones'];
            $todasCumplen = ! empty($particionesActivas)
                && array_reduce(
                    $particionesActivas,
                    fn ($carry, $p) => $carry && $p['cumple'],
                    true,
                );

            $eval['lote_cumple'] = $eval['cumple_suma'] && $todasCumplen;
        }
        unset($eval);

        foreach ($evaluacion as $idLote => &$eval) {
            if (empty($eval['particiones'])) {
                $eval['cumple_suma'] = true;
                $eval['lote_cumple'] = true;
            }
        }
        unset($eval);

        return $evaluacion;
    }

    /**
     * Obtener la información completa para el Ticket de Balanza de un lote padre.
     */
    public static function get_ticket_balanza_lote(int $idLote): ?array
    {
        $sql = "
        SELECT
            lot.id AS id_lote,
            lot.correlativo AS correlativo,
            tb.id AS ticket_numero,
            tb.correlativo AS ticket_correlativo,
            tb.numero_correlativo AS ticket_numero_correlativo,
            tb.created_at AS fecha_impresion,

            CASE WHEN du.unidad_id IS NOT NULL THEN veh_unidad.placa ELSE vh.placa END AS placa,

            lot.tipo_producto,
            lot.tipo_mineral,

            gui.guia_remitente AS guia_remision,

            pr.ruc AS ruc_proveedor,
            pr.razon_social AS proveedor,

            CASE WHEN du.unidad_id IS NOT NULL THEN
                CONCAT(COALESCE(cnd_unidad.apellido, ''), ' ', COALESCE(cnd_unidad.nombre, ''))
            ELSE
                CONCAT(COALESCE(cnd.apellido, ''), ' ', COALESCE(cnd.nombre, ''))
            END AS conductor,
            CASE WHEN du.unidad_id IS NOT NULL THEN cnd_unidad.numero_licencia ELSE cnd.numero_licencia END AS licencia_conductor,

            CASE WHEN du.unidad_id IS NOT NULL THEN emp_unidad.razon_social ELSE emp.razon_social END AS empresa_transporte,

            CASE WHEN gui.sin_guia_transportista = 1 OR gui.guia_transportista IS NULL OR gui.guia_transportista = '' THEN NULL ELSE gui.guia_transportista END AS guia_transporte,

            sc.nombre AS nombre_sucursal,
            sc.direccion AS direccion_sucursal,
            dep_sc.nombre AS departamento_sucursal,
            prv_sc.nombre AS provincia_sucursal,
            dis_sc.nombre AS distrito_sucursal,

            cns_origen.nombre          AS nombre_concesion,
            cns_origen.codigo_reinfo   AS codigo_reinfo_concesion,
            dep_cori.nombre            AS departamento_concesion,
            prv_cori.nombre            AS provincia_concesion,
            dis_cori.nombre            AS distrito_concesion,
            po.direccion               AS punto_origen_direccion,
            po.direccion               AS zona_origen_nombre,

            lot.observaciones AS observaciones,
            NULL AS observacion_peso_inicial,
            NULL AS observacion_peso_final,

            lot.fecha_hora_peso_inicial                AS fecha_hora_peso_bruto,
            lot.peso_inicial AS peso_bruto,
            lot.fecha_hora_peso_final                  AS fecha_hora_peso_tara,
            lot.peso_final AS peso_tara,
            lot.peso_neto AS peso_neto,

            desp_info.despacho_correlativo AS despacho_correlativo,
            desp_info.planta_destino_nombre AS planta_destino_nombre,

            CONCAT(COALESCE(eml.apellido, ''), ' ', COALESCE(eml.nombre, '')) AS operador,
            eml.dni AS dni_operador,
            cr.nombre AS cargo_operador

        FROM lote_mineral lot
        ".TicketBalanzaData::join_activo_lote('lot.id', 'tb').'
        '.self::join_guia_lote('lot', 'gui').'
        LEFT JOIN recepcion_unidad rec ON rec.id = lot.id_recepcion_unidad
        '.self::join_proveedor_principal('rec').'
        LEFT JOIN vehiculo vh ON vh.id = rec.id_vehiculo
        LEFT JOIN proveedor pr ON pr.id = COALESCE(lot.id_proveedor_minero, gui.id_proveedor_emisor, prp.id_proveedor_minero)
        LEFT JOIN conductor cnd ON cnd.id = rec.id_conductor
        LEFT JOIN empresa_transporte emp ON emp.id = rec.id_empresa_transporte
        LEFT JOIN sucursal sc ON sc.id = rec.id_sucursal
        LEFT JOIN departamento dep_sc ON dep_sc.id = sc.id_departamento
        LEFT JOIN provincia prv_sc ON prv_sc.id = sc.id_provincia
        LEFT JOIN distrito dis_sc ON dis_sc.id = sc.id_distrito
        LEFT JOIN concesion cns_origen ON cns_origen.id = gui.id_concesion
        LEFT JOIN departamento dep_cori ON dep_cori.id = cns_origen.id_departamento
        LEFT JOIN provincia    prv_cori ON prv_cori.id = cns_origen.id_provincia
        LEFT JOIN distrito     dis_cori ON dis_cori.id = cns_origen.id_distrito
        LEFT JOIN punto_guia po ON po.id = gui.id_punto_origen
        LEFT JOIN empleado eml ON eml.id = rec.id_empleado_recepcion
        LEFT JOIN cargo cr ON cr.id = eml.id_cargo
        LEFT JOIN (
            SELECT
                dd.id_lote_mineral,
                d.correlativo AS despacho_correlativo,
                cl.razon_social AS planta_destino_nombre
            FROM distribucion_detalle ddt
            INNER JOIN despacho_detalle dd ON dd.id = ddt.id_despacho_detalle
            INNER JOIN despacho d ON d.id = dd.id_despacho
            LEFT JOIN cliente cl ON cl.id = d.id_cliente
            WHERE dd.id_lote_mineral = :id_lote_desp
            ORDER BY d.created_at DESC, ddt.id DESC
            LIMIT 1
        ) desp_info ON desp_info.id_lote_mineral = lot.id
        LEFT JOIN (
            SELECT
                dd.id_lote_mineral,
                ru_unidad.id AS unidad_id,
                ru_unidad.id_vehiculo AS unidad_vehiculo_id,
                ru_unidad.id_empresa_transporte AS unidad_emp_trans_id,
                ru_unidad.id_conductor AS unidad_conductor_id
            FROM distribucion_detalle ddt_unidad
            INNER JOIN despacho_detalle dd ON dd.id = ddt_unidad.id_despacho_detalle
            INNER JOIN recepcion_unidad ru_unidad ON ru_unidad.id = ddt_unidad.id_recepcion_unidad
            WHERE dd.id_lote_mineral = :id_lote_unidad
              AND EXISTS (
                  SELECT 1 FROM ticket_balanza tb_u
                  WHERE tb_u.id_distribucion_detalle = ddt_unidad.id'.TicketBalanzaData::condicion_activo('tb_u').'
              )
            ORDER BY ddt_unidad.id DESC
            LIMIT 1
        ) du ON du.id_lote_mineral = lot.id
        LEFT JOIN vehiculo veh_unidad ON veh_unidad.id = du.unidad_vehiculo_id
        LEFT JOIN empresa_transporte emp_unidad ON emp_unidad.id = du.unidad_emp_trans_id
        LEFT JOIN conductor cnd_unidad ON cnd_unidad.id = du.unidad_conductor_id
        WHERE lot.id = :id_lote
        LIMIT 1
        ';

        $item = DB::selectOne($sql, [
            'id_lote' => $idLote,
            'id_lote_desp' => $idLote,
            'id_lote_unidad' => $idLote,
        ]);
        if ($item) {
            $item->peso_bruto = $item->peso_bruto !== null ? (float) $item->peso_bruto : null;
            $item->peso_tara = $item->peso_tara !== null ? (float) $item->peso_tara : null;
            $item->peso_neto = $item->peso_neto !== null ? (float) $item->peso_neto : null;
            $item->ticket_numero_correlativo = $item->ticket_numero_correlativo !== null ? (int) $item->ticket_numero_correlativo : null;
            $item->despacho_correlativo = $item->despacho_correlativo !== null ? (string) $item->despacho_correlativo : null;
            $item->planta_destino_nombre = $item->planta_destino_nombre !== null ? (string) $item->planta_destino_nombre : null;

            GuiasData::aplicar_guia_recepcion($item, $idLote);

            return (array) $item;
        }

        return null;
    }
}
