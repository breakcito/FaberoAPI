<?php

namespace App\Modules\ProgramacionDespachos\Data;

use App\Data\TicketBalanzaData;
use App\Shared\Enums\_Generic\EstadoBase;
use App\Shared\Enums\_Generic\EstadoGuiaPrimerTramo;
use App\Shared\Enums\_Generic\Periodo;
use App\Shared\Enums\_Generic\TipoRemitente;
use App\Shared\Enums\ContabilidadCompra\EstadoComprobanteCompra;
use App\Shared\Helpers\CamposBloqueadosHelper;
use App\Shared\Helpers\CorrelativoHelper;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ProgramacionDespachosData
{
    /**
     * Verifica si la columna `despacho.fecha_hora_fin` existe en la BD actual
     * (está en `ejecuta-tu.sql` y puede aún no haberse aplicado).
     */
    public static function has_fecha_hora_fin_column(): bool
    {
        return Schema::hasColumn('despacho', 'fecha_hora_fin');
    }

    /**
     * Listar despachos con filtros opcionales por cliente, empresa y rango de fechas.
     *
     * @param  array{id_cliente?: int|null, id_empresa?: int|null, fecha_inicio?: string|null, fecha_fin?: string|null}  $filtros
     * @return array<object>
     */
    public static function get_despachos(array $filtros = []): array
    {
        $selectFechaFin = self::has_fecha_hora_fin_column()
            ? 'd.fecha_hora_fin'
            : 'NULL AS fecha_hora_fin';

        $sql = "
        SELECT
            d.id,
            d.id_cliente,
            c.razon_social AS cliente_razon_social,
            c.ruc AS cliente_ruc,
            d.id_punto_destino,
            pg.direccion AS punto_destino_direccion,
            d.id_empresa,
            e.razon_social AS empresa_razon_social,
            d.id_empleado_registro,
            CONCAT(emp_reg.nombre, ' ', emp_reg.apellido) AS empleado_registro_nombre,
            d.id_empleado_anulacion,
            d.fecha_hora_anulacion,
            d.id_empleado_fin,
            CONCAT(emp_fin.nombre, ' ', emp_fin.apellido) AS empleado_fin_nombre,
            d.esta_finalizado,
            {$selectFechaFin},
            d.correlativo,
            d.numero_correlativo,
            d.es_anulado,
            d.created_at,
            (SELECT COUNT(*) FROM recepcion_unidad ru WHERE ru.id_despacho = d.id) AS total_distribuciones,
            (SELECT COALESCE(SUM(peso_tomado), 0) FROM despacho_detalle WHERE id_despacho = d.id) AS peso_total_tomado,
            (SELECT COALESCE(SUM(peso_actual), 0) FROM despacho_detalle WHERE id_despacho = d.id) AS peso_total_pendiente
        FROM despacho d
        INNER JOIN cliente c ON c.id = d.id_cliente
        LEFT JOIN punto_guia pg ON pg.id = d.id_punto_destino
        LEFT JOIN empresa e ON e.id = d.id_empresa
        LEFT JOIN empleado emp_reg ON emp_reg.id = d.id_empleado_registro
        LEFT JOIN empleado emp_fin ON emp_fin.id = d.id_empleado_fin
        WHERE 1 = 1
        ";

        $params = [];

        if (! empty($filtros['id_cliente'])) {
            $sql .= ' AND d.id_cliente = :id_cliente';
            $params['id_cliente'] = (int) $filtros['id_cliente'];
        }

        if (! empty($filtros['id_empresa'])) {
            $sql .= ' AND d.id_empresa = :id_empresa';
            $params['id_empresa'] = (int) $filtros['id_empresa'];
        }

        if (! empty($filtros['fecha_inicio'])) {
            $sql .= ' AND DATE(d.created_at) >= :fecha_inicio';
            $params['fecha_inicio'] = $filtros['fecha_inicio'];
        }

        if (! empty($filtros['fecha_fin'])) {
            $sql .= ' AND DATE(d.created_at) <= :fecha_fin';
            $params['fecha_fin'] = $filtros['fecha_fin'];
        }

        $sql .= ' ORDER BY d.created_at DESC;';

        $results = DB::select($sql, $params);

        foreach ($results as $row) {
            $row->id = (int) $row->id;
            $row->id_cliente = (int) $row->id_cliente;
            $row->id_punto_destino = $row->id_punto_destino !== null ? (int) $row->id_punto_destino : null;
            $row->punto_destino_direccion = $row->punto_destino_direccion !== null ? (string) $row->punto_destino_direccion : null;
            $row->id_empresa = $row->id_empresa !== null ? (int) $row->id_empresa : null;
            $row->empresa_razon_social = $row->empresa_razon_social !== null ? (string) $row->empresa_razon_social : null;
            $row->id_empleado_registro = (int) $row->id_empleado_registro;
            $row->id_empleado_anulacion = $row->id_empleado_anulacion !== null ? (int) $row->id_empleado_anulacion : null;
            $row->id_empleado_fin = $row->id_empleado_fin !== null ? (int) $row->id_empleado_fin : null;
            $row->empleado_fin_nombre = $row->empleado_fin_nombre !== null && trim((string) $row->empleado_fin_nombre) !== ''
                ? trim((string) $row->empleado_fin_nombre)
                : null;
            $row->esta_finalizado = (int) ($row->esta_finalizado ?? 0) === 1;
            $row->fecha_hora_fin = $row->fecha_hora_fin !== null ? (string) $row->fecha_hora_fin : null;
            $row->numero_correlativo = (int) $row->numero_correlativo;
            $row->es_anulado = (int) $row->es_anulado === 1;
            $row->total_distribuciones = (int) $row->total_distribuciones;
            $row->peso_total_tomado = (float) $row->peso_total_tomado;
            $row->peso_total_pendiente = (float) $row->peso_total_pendiente;
        }

        return $results;
    }

    /**
     * Obtener el detalle completo de un despacho: cabecera, detalles y sus
     * unidades de despacho (`recepcion_unidad` con `id_despacho = d.id`).
     *
     * @return array<string, mixed>|null
     */
    public static function get_despacho_full(int $id): ?array
    {
        $selectFechaFin = self::has_fecha_hora_fin_column()
            ? 'd.fecha_hora_fin'
            : 'NULL AS fecha_hora_fin';

        $sqlDespacho = "
        SELECT
            d.id,
            d.id_cliente,
            c.razon_social AS cliente_razon_social,
            c.ruc AS cliente_ruc,
            d.id_punto_destino,
            pg.direccion AS punto_destino_direccion,
            d.id_empresa,
            e.razon_social AS empresa_razon_social,
            e.ruc AS empresa_ruc,
            d.id_empleado_registro,
            CONCAT(emp_reg.nombre, ' ', emp_reg.apellido) AS empleado_registro_nombre,
            d.id_empleado_anulacion,
            CONCAT(emp_anu.nombre, ' ', emp_anu.apellido) AS empleado_anulacion_nombre,
            d.fecha_hora_anulacion,
            d.id_empleado_fin,
            CONCAT(emp_fin.nombre, ' ', emp_fin.apellido) AS empleado_fin_nombre,
            d.esta_finalizado,
            {$selectFechaFin},
            d.correlativo,
            d.numero_correlativo,
            d.es_anulado,
            d.created_at
        FROM despacho d
        INNER JOIN cliente c ON c.id = d.id_cliente
        LEFT JOIN punto_guia pg ON pg.id = d.id_punto_destino
        LEFT JOIN empresa e ON e.id = d.id_empresa
        LEFT JOIN empleado emp_reg ON emp_reg.id = d.id_empleado_registro
        LEFT JOIN empleado emp_anu ON emp_anu.id = d.id_empleado_anulacion
        LEFT JOIN empleado emp_fin ON emp_fin.id = d.id_empleado_fin
        WHERE d.id = :id
        LIMIT 1
        ";

        $cabecera = DB::selectOne($sqlDespacho, ['id' => $id]);
        if (! $cabecera) {
            return null;
        }

        $cabecera->id = (int) $cabecera->id;
        $cabecera->id_cliente = (int) $cabecera->id_cliente;
        $cabecera->id_punto_destino = $cabecera->id_punto_destino !== null ? (int) $cabecera->id_punto_destino : null;
        $cabecera->punto_destino_direccion = $cabecera->punto_destino_direccion !== null ? (string) $cabecera->punto_destino_direccion : null;
        $cabecera->id_empresa = $cabecera->id_empresa !== null ? (int) $cabecera->id_empresa : null;
        $cabecera->empresa_razon_social = $cabecera->empresa_razon_social !== null ? (string) $cabecera->empresa_razon_social : null;
        $cabecera->empresa_ruc = $cabecera->empresa_ruc !== null ? (string) $cabecera->empresa_ruc : null;
        $cabecera->id_empleado_registro = (int) $cabecera->id_empleado_registro;
        $cabecera->id_empleado_anulacion = $cabecera->id_empleado_anulacion !== null ? (int) $cabecera->id_empleado_anulacion : null;
        $cabecera->id_empleado_fin = $cabecera->id_empleado_fin !== null ? (int) $cabecera->id_empleado_fin : null;
        $cabecera->empleado_fin_nombre = $cabecera->empleado_fin_nombre !== null && trim((string) $cabecera->empleado_fin_nombre) !== ''
            ? trim((string) $cabecera->empleado_fin_nombre)
            : null;
        $cabecera->esta_finalizado = (int) ($cabecera->esta_finalizado ?? 0) === 1;
        $cabecera->fecha_hora_fin = $cabecera->fecha_hora_fin !== null ? (string) $cabecera->fecha_hora_fin : null;
        $cabecera->numero_correlativo = (int) $cabecera->numero_correlativo;
        $cabecera->es_anulado = (int) $cabecera->es_anulado === 1;

        $sqlDetalles = '
        SELECT
            dd.id,
            dd.id_despacho,
            dd.id_blending,
            dd.id_lote_mineral,
            dd.peso_tomado,
            dd.peso_actual,
            dd.codigo_preliminar,
            dd.ley_oro_final,
            dd.ley_plata_final,
            dd.ley_oro_final_confirmada,
            dd.ley_plata_final_confirmada,
            dd.esta_valorizado_oro,
            dd.esta_valorizado_plata,
            COALESCE(lm.ley_oro, b.ley_oro, 0) AS ley_oro_fabero,
            COALESCE(lm.ley_plata, b.ley_plata, 0) AS ley_plata_fabero,
            b.correlativo AS blending_correlativo,
            b.peso_neto AS blending_peso_neto,
            lm.correlativo AS lote_correlativo,
            lm.peso_neto AS lote_peso_neto,
            lm.tipo_producto AS lote_tipo_producto,
            lm.tipo_mineral AS lote_tipo_mineral,
            pr.razon_social AS proveedor_razon_social,
            (
                SELECT AVG(ddt.ley_oro_cliente)
                FROM distribucion_detalle ddt
                WHERE ddt.id_despacho_detalle = dd.id AND ddt.ley_oro_cliente IS NOT NULL
            ) AS ley_oro_cliente_promedio,
            (
                SELECT AVG(ddt.ley_plata_cliente)
                FROM distribucion_detalle ddt
                WHERE ddt.id_despacho_detalle = dd.id AND ddt.ley_plata_cliente IS NOT NULL
            ) AS ley_plata_cliente_promedio,
            (
                SELECT AVG(ddt.ley_humedad_cliente)
                FROM distribucion_detalle ddt
                WHERE ddt.id_despacho_detalle = dd.id AND ddt.ley_humedad_cliente IS NOT NULL
            ) AS ley_humedad_cliente_promedio,
            (
                SELECT COUNT(*)
                FROM distribucion_detalle ddt
                WHERE ddt.id_despacho_detalle = dd.id
            ) AS total_distribuciones,
            (
                SELECT COUNT(*)
                FROM distribucion_detalle ddt
                INNER JOIN recepcion_unidad ru ON ru.id = ddt.id_recepcion_unidad
                WHERE ddt.id_despacho_detalle = dd.id
                  AND ru.fecha_llegada_cliente IS NOT NULL
                  AND ddt.ley_oro_cliente IS NOT NULL
                  AND ddt.ley_plata_cliente IS NOT NULL
            ) AS total_distribuciones_con_leyes
        FROM despacho_detalle dd
        LEFT JOIN blending b ON b.id = dd.id_blending
        LEFT JOIN lote_mineral lm ON lm.id = dd.id_lote_mineral
        LEFT JOIN proveedor pr ON pr.id = lm.id_proveedor_minero
        WHERE dd.id_despacho = :id
        ORDER BY dd.id ASC
        ';

        $detalles = DB::select($sqlDetalles, ['id' => $id]);
        foreach ($detalles as $d) {
            $d->id = (int) $d->id;
            $d->id_despacho = (int) $d->id_despacho;
            $d->id_blending = $d->id_blending !== null ? (int) $d->id_blending : null;
            $d->id_lote_mineral = $d->id_lote_mineral !== null ? (int) $d->id_lote_mineral : null;
            $d->peso_tomado = (float) $d->peso_tomado;
            $d->peso_actual = (float) $d->peso_actual;
            $d->codigo_preliminar = $d->codigo_preliminar !== null ? (string) $d->codigo_preliminar : null;
            $d->blending_peso_neto = $d->blending_peso_neto !== null ? (float) $d->blending_peso_neto : null;
            $d->lote_peso_neto = $d->lote_peso_neto !== null ? (float) $d->lote_peso_neto : null;
            $d->ley_oro_fabero = (float) ($d->ley_oro_fabero ?? 0);
            $d->ley_plata_fabero = (float) ($d->ley_plata_fabero ?? 0);
            $d->ley_oro_final = (float) ($d->ley_oro_final ?? 0);
            $d->ley_plata_final = (float) ($d->ley_plata_final ?? 0);
            $d->ley_oro_final_confirmada = (bool) ($d->ley_oro_final_confirmada ?? false);
            $d->ley_plata_final_confirmada = (bool) ($d->ley_plata_final_confirmada ?? false);
            $d->esta_valorizado_oro = (bool) ($d->esta_valorizado_oro ?? false);
            $d->esta_valorizado_plata = (bool) ($d->esta_valorizado_plata ?? false);
            $d->ley_oro_cliente_promedio = $d->ley_oro_cliente_promedio !== null ? round((float) $d->ley_oro_cliente_promedio, 3) : null;
            $d->ley_plata_cliente_promedio = $d->ley_plata_cliente_promedio !== null ? round((float) $d->ley_plata_cliente_promedio, 3) : null;
            $d->ley_humedad_cliente_promedio = $d->ley_humedad_cliente_promedio !== null ? round((float) $d->ley_humedad_cliente_promedio, 3) : null;
            $d->total_distribuciones = (int) ($d->total_distribuciones ?? 0);
            $d->total_distribuciones_con_leyes = (int) ($d->total_distribuciones_con_leyes ?? 0);
            $d->puede_confirmar_leyes = $d->total_distribuciones > 0 && ($d->total_distribuciones === $d->total_distribuciones_con_leyes);
        }

        $sqlUnidades = "
        SELECT
            ru.id,
            ru.id AS id_recepcion_unidad,
            ru.id_despacho,
            ru.id_sucursal,
            s.nombre AS sucursal_nombre,
            ru.id_empresa_transporte,
            et.razon_social AS empresa_transporte_razon_social,
            ru.id_vehiculo,
            v.placa AS vehiculo_placa,
            v2.id_empresa_transporte AS id_empresa_transporte_carreta,
            et2.razon_social AS empresa_transporte_carreta_razon_social,
            ru.id_vehiculo_carreta,
            v2.placa AS vehiculo_carreta_placa,
            ru.id_empleado_autoriza AS id_empleado_registro,
            CONCAT(emp_reg.nombre, ' ', emp_reg.apellido) AS empleado_registro_nombre,
            ru.fecha_estimada_llegada,
            ru.fecha_llegada_cliente,
            ru.log_cambios,
            ru.estado_despacho AS estado,
            ru.estado_despacho,
            ru.created_at,
            ru.estado AS recepcion_estado,
            ru.estado_pesaje AS recepcion_estado_pesaje,
            ru.estado_salida AS recepcion_estado_salida,
            ru.fecha_hora_ingreso AS recepcion_fecha_hora_ingreso,
            ru.fecha_hora_salida AS recepcion_fecha_hora_salida,
            tv.nombre AS tipo_vehiculo_nombre,
            c.id AS id_conductor,
            CONCAT(c.nombre, ' ', c.apellido) AS conductor_nombre_completo
        FROM recepcion_unidad ru
        LEFT JOIN sucursal s ON s.id = ru.id_sucursal
        LEFT JOIN empresa_transporte et ON et.id = ru.id_empresa_transporte
        LEFT JOIN vehiculo v ON v.id = ru.id_vehiculo
        LEFT JOIN vehiculo v2 ON v2.id = ru.id_vehiculo_carreta
        LEFT JOIN empresa_transporte et2 ON et2.id = v2.id_empresa_transporte
        LEFT JOIN empleado emp_reg ON emp_reg.id = ru.id_empleado_autoriza
        LEFT JOIN tipo_vehiculo tv ON tv.id = ru.id_tipo_vehiculo
        LEFT JOIN conductor c ON c.id = ru.id_conductor
        WHERE ru.id_despacho = :id
        ORDER BY ru.created_at DESC
        ";

        $unidadesRaw = DB::select($sqlUnidades, ['id' => $id]);

        foreach ($unidadesRaw as $u) {
            $u->id = (int) $u->id;
            $u->id_recepcion_unidad = (int) $u->id_recepcion_unidad;
            $u->id_despacho = (int) $u->id_despacho;
            $u->id_sucursal = $u->id_sucursal !== null ? (int) $u->id_sucursal : null;
            $u->id_empresa_transporte = $u->id_empresa_transporte !== null ? (int) $u->id_empresa_transporte : null;
            $u->id_vehiculo = $u->id_vehiculo !== null ? (int) $u->id_vehiculo : null;
            $u->id_empresa_transporte_carreta = $u->id_empresa_transporte_carreta !== null ? (int) $u->id_empresa_transporte_carreta : null;
            $u->id_vehiculo_carreta = $u->id_vehiculo_carreta !== null ? (int) $u->id_vehiculo_carreta : null;
            $u->id_empleado_registro = $u->id_empleado_registro !== null ? (int) $u->id_empleado_registro : null;
            $u->log_cambios = $u->log_cambios ? json_decode($u->log_cambios, true) : null;
            $u->id_conductor = $u->id_conductor !== null ? (int) $u->id_conductor : null;
            $u->capacidad_vehiculo = $u->id_vehiculo !== null ? self::get_capacidad_vehiculo((int) $u->id_vehiculo) : null;
        }

        $unidadIds = array_column($unidadesRaw, 'id');
        $detallesPorUnidad = [];
        if (! empty($unidadIds)) {
            $placeholders = implode(',', array_fill(0, count($unidadIds), '?'));
            $sqlDetallesUnidad = "
            SELECT
                ddt.id,
                ddt.id_recepcion_unidad,
                ddt.id_despacho_detalle,
                ddt.numero_particion,
                ddt.peso_tomado,
                tb.id AS id_ticket_balanza,
                ddt.peso_tara,
                ddt.fecha_hora_peso_tara,
                ddt.peso_bruto,
                ddt.fecha_hora_peso_bruto,
                ddt.peso_neto,
                ddt.peso_tara_confirmado,
                ddt.peso_bruto_confirmado,
                ddt.observaciones,
                ddt.peso_neto_cliente,
                ddt.codigo_cliente,
                ddt.ley_oro_cliente,
                ddt.ley_plata_cliente,
                ddt.ley_humedad_cliente,
                dd.id_lote_mineral AS detalle_id_lote_mineral,
                dd.id_blending AS detalle_id_blending,
                lm.correlativo AS lote_correlativo,
                lm.ley_humedad AS lote_ley_humedad,
                lm.ley_oro AS lote_ley_oro,
                lm.ley_plata AS lote_ley_plata,
                b.correlativo AS blending_correlativo,
                b.ley_humedad AS blending_ley_humedad,
                b.ley_oro AS blending_ley_oro,
                b.ley_plata AS blending_ley_plata,
                pr.razon_social AS proveedor_razon_social,
                tb.correlativo AS ticket_correlativo
            FROM distribucion_detalle ddt
            INNER JOIN despacho_detalle dd ON dd.id = ddt.id_despacho_detalle
            LEFT JOIN lote_mineral lm ON lm.id = dd.id_lote_mineral
            LEFT JOIN blending b ON b.id = dd.id_blending
            LEFT JOIN proveedor pr ON pr.id = lm.id_proveedor_minero
            ".TicketBalanzaData::join_activo_distribucion_detalle('ddt.id', 'tb')."
            WHERE ddt.id_recepcion_unidad IN ($placeholders)
            ORDER BY ddt.id ASC
            ";
            $rows = DB::select($sqlDetallesUnidad, $unidadIds);
            foreach ($rows as $row) {
                $row->id = (int) $row->id;
                $row->id_recepcion_unidad = (int) $row->id_recepcion_unidad;
                $row->id_despacho_detalle = (int) $row->id_despacho_detalle;
                $row->numero_particion = $row->numero_particion !== null ? (int) $row->numero_particion : null;
                $row->peso_tomado = (float) $row->peso_tomado;
                $row->id_ticket_balanza = $row->id_ticket_balanza !== null ? (int) $row->id_ticket_balanza : null;
                $row->peso_tara = $row->peso_tara !== null ? (float) $row->peso_tara : null;
                $row->fecha_hora_peso_tara = $row->fecha_hora_peso_tara !== null ? (string) $row->fecha_hora_peso_tara : null;
                $row->peso_bruto = $row->peso_bruto !== null ? (float) $row->peso_bruto : null;
                $row->fecha_hora_peso_bruto = $row->fecha_hora_peso_bruto !== null ? (string) $row->fecha_hora_peso_bruto : null;
                $row->peso_neto = $row->peso_neto !== null ? (float) $row->peso_neto : null;
                $row->peso_tara_confirmado = (bool) ($row->peso_tara_confirmado ?? false);
                $row->peso_bruto_confirmado = (bool) ($row->peso_bruto_confirmado ?? false);
                $row->lote_ley_humedad = $row->lote_ley_humedad !== null ? (float) $row->lote_ley_humedad : null;
                $row->lote_ley_oro = $row->lote_ley_oro !== null ? (float) $row->lote_ley_oro : null;
                $row->lote_ley_plata = $row->lote_ley_plata !== null ? (float) $row->lote_ley_plata : null;
                $row->blending_ley_humedad = $row->blending_ley_humedad !== null ? (float) $row->blending_ley_humedad : null;
                $row->blending_ley_oro = $row->blending_ley_oro !== null ? (float) $row->blending_ley_oro : null;
                $row->blending_ley_plata = $row->blending_ley_plata !== null ? (float) $row->blending_ley_plata : null;
                $row->ticket_correlativo = $row->ticket_correlativo !== null ? (string) $row->ticket_correlativo : null;
                $row->detalle_id_lote_mineral = $row->detalle_id_lote_mineral !== null ? (int) $row->detalle_id_lote_mineral : null;
                $row->detalle_id_blending = $row->detalle_id_blending !== null ? (int) $row->detalle_id_blending : null;
                $row->peso_neto_cliente = $row->peso_neto_cliente !== null ? (float) $row->peso_neto_cliente : null;
                $row->codigo_cliente = $row->codigo_cliente !== null ? (string) $row->codigo_cliente : null;
                $row->ley_oro_cliente = $row->ley_oro_cliente !== null ? (float) $row->ley_oro_cliente : null;
                $row->ley_plata_cliente = $row->ley_plata_cliente !== null ? (float) $row->ley_plata_cliente : null;
                $row->ley_humedad_cliente = $row->ley_humedad_cliente !== null ? (float) $row->ley_humedad_cliente : null;
                $detallesPorUnidad[$row->id_recepcion_unidad][] = $row;
            }
        }

        // Guías de salida (tabla unificada `guia`, momento = 'Salida').
        $guiasPorUnidad = [];
        if (! empty($unidadIds)) {
            $placeholdersGuias = implode(',', array_fill(0, count($unidadIds), '?'));
            $guiasRows = DB::select(
                "SELECT g.*, CONCAT(emp.nombre, ' ', emp.apellido) AS empleado_registro_nombre,
                        pg.direccion AS punto_destino_direccion
                 FROM guia g
                 LEFT JOIN empleado emp ON emp.id = g.id_empleado_registro
                 LEFT JOIN punto_guia pg ON pg.id = g.id_punto_destino
                 WHERE g.id_recepcion_unidad IN ($placeholdersGuias)
                   AND g.momento = 'Salida'
                   AND g.estado NOT IN ('Eliminado', 'Anulado')
                 ORDER BY g.created_at DESC, g.id DESC",
                $unidadIds,
            );
            foreach ($guiasRows as $g) {
                $idRu = (int) $g->id_recepcion_unidad;
                if (isset($guiasPorUnidad[$idRu])) {
                    continue;
                }
                $g->id = (int) $g->id;
                $g->id_recepcion_unidad = $idRu;
                $g->id_empleado_registro = $g->id_empleado_registro !== null ? (int) $g->id_empleado_registro : null;
                $g->id_punto_origen = $g->id_punto_origen !== null ? (int) $g->id_punto_origen : null;
                $g->id_punto_destino = $g->id_punto_destino !== null ? (int) $g->id_punto_destino : null;
                $g->id_empresa_emisora = $g->id_empresa_emisora !== null ? (int) $g->id_empresa_emisora : null;
                $g->id_cliente_emisor = $g->id_cliente_emisor !== null ? (int) $g->id_cliente_emisor : null;
                $g->id_remitente = $g->id_cliente_emisor ?? $g->id_empresa_emisora ?? null;
                $g->tipo_remitente = $g->id_cliente_emisor !== null
                    ? TipoRemitente::PlantaDestino->value
                    : ($g->id_empresa_emisora !== null ? TipoRemitente::Empresa->value : null);
                $g->sin_guia_transportista = (bool) ($g->sin_guia_transportista ?? false);
                $g->documentos = isset($g->documentos) && is_string($g->documentos)
                    ? (json_decode($g->documentos, true) ?: null)
                    : null;
                $g->log_cambios = [];
                $guiasPorUnidad[$idRu] = (array) $g;
            }
        }

        foreach ($unidadesRaw as $u) {
            $u->detalles = $detallesPorUnidad[$u->id] ?? [];
            $u->guia_segundo_tramo = $guiasPorUnidad[$u->id] ?? null;
        }

        return [
            'cabecera' => (array) $cabecera,
            'detalles' => array_map(static fn ($d) => (array) $d, $detalles),
            'distribuciones' => array_map(static fn ($u) => (array) $u, $unidadesRaw),
        ];
    }

    /**
     * Obtener la capacidad (TN) de un vehículo para validaciones de advertencia.
     */
    public static function get_capacidad_vehiculo(int $idVehiculo): ?float
    {
        $row = DB::selectOne('SELECT capacidad FROM vehiculo WHERE id = :id', ['id' => $idVehiculo]);
        if (! $row || $row->capacidad === null) {
            return null;
        }

        return (float) $row->capacidad;
    }

    /**
     * Listar lotes y blendings disponibles para despacho.
     *
     * Reglas para LOTES:
     *   - Estado activo, validado (`esta_validado = 1`) y valorizado (`esta_valorizado = 1`).
     *   - Lote COMPLETO (nunca parcialmente usado): `ABS(COALESCE(lm.peso_actual, lm.peso_neto) - lm.peso_neto) < 0.001`.
     *   - Sin particiones: debe tener `lote_guia` directa apuntando a `guia` no anulada/eliminada.
     *   - Con particiones: todas las particiones activas deben tener `lote_guia` -> `guia` no anulada/eliminada.
     *   - Al menos un `comprobante_compra` no anulado (via `valorizacion_compramineral_detalle.id_lote_mineral`)
     *     y ningún `comprobante_compra` anulado vinculado al lote.
     *
     * Reglas para BLENDING:
     *   - Confirmado (`b.esta_confirmado = 1`).
     *   - Completo (`b.peso_neto > 0` y `ABS(COALESCE(b.peso_actual, b.peso_neto) - b.peso_neto) < 0.001`).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function get_items_disponibles(?int $idEmpresa = null): array
    {
        $sqlLotesSinParticion = "
        SELECT
            'LOTE' AS tipo_item,
            lm.id AS id_lote_mineral,
            NULL AS id_blending,
            lm.id_empresa,
            e.razon_social AS empresa_razon_social,
            lm.correlativo,
            lm.numero_correlativo,
            lm.tipo_producto,
            lm.tipo_mineral,
            lm.peso_neto AS peso_neto,
            lm.peso_actual,
            lm.created_at,
            pr.razon_social AS proveedor_razon_social
        FROM lote_mineral lm
        INNER JOIN lote_guia lg
            ON lg.id_lote_mineral = lm.id
            AND lg.id_particion_lote_mineral IS NULL
        INNER JOIN guia g ON g.id = lg.id_guia
        INNER JOIN valorizacion_compramineral_detalle vcd ON vcd.id_lote_mineral = lm.id
        INNER JOIN valorizacion_compra vc ON vc.id = vcd.id_valorizacion_compra
        INNER JOIN comprobante_compra cc ON cc.id_valorizacion_compra = vc.id
        LEFT JOIN empresa e ON e.id = lm.id_empresa
        LEFT JOIN proveedor pr ON pr.id = lm.id_proveedor_minero
        WHERE lm.tiene_particion = 0
          AND lm.esta_validado = 1
          AND lm.esta_valorizado = 1
          AND lm.estado = :estado_activo_lote
          AND COALESCE(g.estado, :estado_activo_g) NOT IN (:estado_anulado, :estado_eliminado)
          AND cc.estado <> :estado_anulado_comprobante
          AND lm.peso_neto IS NOT NULL
          AND lm.peso_neto > 0
          AND ABS(COALESCE(lm.peso_actual, lm.peso_neto) - lm.peso_neto) < 0.001
          AND NOT EXISTS (
              SELECT 1
              FROM valorizacion_compramineral_detalle vcd2
              INNER JOIN valorizacion_compra vc2 ON vc2.id = vcd2.id_valorizacion_compra
              INNER JOIN comprobante_compra cc2 ON cc2.id_valorizacion_compra = vc2.id
              WHERE vcd2.id_lote_mineral = lm.id
                AND cc2.estado = :estado_anulado_comprobante_subq
          )
        GROUP BY lm.id
        ";

        $sqlLotesConParticion = "
        SELECT
            'LOTE' AS tipo_item,
            lm.id AS id_lote_mineral,
            NULL AS id_blending,
            lm.id_empresa,
            e.razon_social AS empresa_razon_social,
            lm.correlativo,
            lm.numero_correlativo,
            lm.tipo_producto,
            lm.tipo_mineral,
            lm.peso_neto AS peso_neto,
            lm.peso_actual,
            lm.created_at,
            pr.razon_social AS proveedor_razon_social
        FROM lote_mineral lm
        INNER JOIN lote_guia lg
            ON (lg.id_lote_mineral = lm.id)
            OR (lg.id_particion_lote_mineral IN (
                SELECT p_all.id
                FROM particion_lote_mineral p_all
                WHERE p_all.id_lote_mineral = lm.id
                  AND p_all.estado = :estado_activo_part_in
            ))
        INNER JOIN guia g ON g.id = lg.id_guia
        INNER JOIN valorizacion_compramineral_detalle vcd ON vcd.id_lote_mineral = lm.id
        INNER JOIN valorizacion_compra vc ON vc.id = vcd.id_valorizacion_compra
        INNER JOIN comprobante_compra cc ON cc.id_valorizacion_compra = vc.id
        LEFT JOIN empresa e ON e.id = lm.id_empresa
        LEFT JOIN proveedor pr ON pr.id = lm.id_proveedor_minero
        WHERE lm.tiene_particion = 1
          AND lm.esta_validado = 1
          AND lm.esta_valorizado = 1
          AND lm.estado = :estado_activo_lote
          AND COALESCE(g.estado, :estado_activo_g) NOT IN (:estado_anulado, :estado_eliminado)
          AND cc.estado <> :estado_anulado_comprobante
          AND lm.peso_neto IS NOT NULL
          AND lm.peso_neto > 0
          AND ABS(COALESCE(lm.peso_actual, lm.peso_neto) - lm.peso_neto) < 0.001
          AND NOT EXISTS (
              SELECT 1
              FROM particion_lote_mineral p
              WHERE p.id_lote_mineral = lm.id
                AND p.estado = :estado_activo_part_count_subq1
                AND NOT EXISTS (
                    SELECT 1
                    FROM lote_guia lg_check
                    INNER JOIN guia g_check ON g_check.id = lg_check.id_guia
                    WHERE lg_check.id_particion_lote_mineral = p.id
                      AND COALESCE(g_check.estado, :estado_activo_g_subq) NOT IN (:estado_anulado_subq, :estado_eliminado_subq)
                )
          )
          AND NOT EXISTS (
              SELECT 1
              FROM valorizacion_compramineral_detalle vcd2
              INNER JOIN valorizacion_compra vc2 ON vc2.id = vcd2.id_valorizacion_compra
              INNER JOIN comprobante_compra cc2 ON cc2.id_valorizacion_compra = vc2.id
              WHERE vcd2.id_lote_mineral = lm.id
                AND cc2.estado = :estado_anulado_comprobante_subq
          )
        GROUP BY lm.id
        ";

        $sqlBlendings = "
        SELECT
            'BLENDING' AS tipo_item,
            NULL AS id_lote_mineral,
            b.id AS id_blending,
            b.id_empresa,
            e.razon_social AS empresa_razon_social,
            b.correlativo,
            b.numero_correlativo,
            NULL AS tipo_producto,
            NULL AS tipo_mineral,
            b.peso_neto,
            b.peso_actual,
            b.created_at,
            NULL AS proveedor_razon_social
        FROM blending b
        LEFT JOIN empresa e ON e.id = b.id_empresa
        WHERE b.esta_confirmado = 1
          AND b.peso_neto IS NOT NULL
          AND b.peso_neto > 0
          AND ABS(COALESCE(b.peso_actual, b.peso_neto) - b.peso_neto) < 0.001
        ";

        $estadoActivo = EstadoBase::Activo->value;
        $estadoAnulado = EstadoGuiaPrimerTramo::Anulado->value;
        $estadoEliminado = EstadoBase::Eliminado->value;
        $estadoAnuladoComprobante = EstadoComprobanteCompra::Anulado->value;

        $paramsLotesSinParticion = [
            'estado_activo_lote' => $estadoActivo,
            'estado_activo_g' => $estadoActivo,
            'estado_anulado' => $estadoAnulado,
            'estado_eliminado' => $estadoEliminado,
            'estado_anulado_comprobante' => $estadoAnuladoComprobante,
            'estado_anulado_comprobante_subq' => $estadoAnuladoComprobante,
        ];

        $paramsLotesConParticion = [
            'estado_activo_part_in' => $estadoActivo,
            'estado_activo_lote' => $estadoActivo,
            'estado_activo_g' => $estadoActivo,
            'estado_activo_g_subq' => $estadoActivo,
            'estado_activo_part_count_subq1' => $estadoActivo,
            'estado_anulado' => $estadoAnulado,
            'estado_eliminado' => $estadoEliminado,
            'estado_anulado_subq' => $estadoAnulado,
            'estado_eliminado_subq' => $estadoEliminado,
            'estado_anulado_comprobante' => $estadoAnuladoComprobante,
            'estado_anulado_comprobante_subq' => $estadoAnuladoComprobante,
        ];

        $results = [];

        $normalizeLote = static function (object $row): array {
            $row->id_lote_mineral = (int) $row->id_lote_mineral;
            $row->id_blending = null;
            $row->id_empresa = $row->id_empresa !== null ? (int) $row->id_empresa : null;
            $row->empresa_razon_social = $row->empresa_razon_social !== null ? (string) $row->empresa_razon_social : null;
            $row->numero_correlativo = (int) $row->numero_correlativo;
            $row->peso_neto = (float) $row->peso_neto;
            $row->peso_actual = $row->peso_actual !== null ? (float) $row->peso_actual : $row->peso_neto;
            $row->id = (int) $row->id_lote_mineral;

            return (array) $row;
        };

        $normalizeBlending = static function (object $row): array {
            $row->id_blending = (int) $row->id_blending;
            $row->id_lote_mineral = null;
            $row->id_empresa = $row->id_empresa !== null ? (int) $row->id_empresa : null;
            $row->empresa_razon_social = $row->empresa_razon_social !== null ? (string) $row->empresa_razon_social : null;
            $row->numero_correlativo = (int) $row->numero_correlativo;
            $row->peso_neto = (float) $row->peso_neto;
            $row->peso_actual = $row->peso_actual !== null ? (float) $row->peso_actual : $row->peso_neto;
            $row->id = (int) $row->id_blending;

            return (array) $row;
        };

        $empFilter = static function (array $row) use ($idEmpresa): bool {
            if ($idEmpresa === null) {
                return true;
            }

            return isset($row['id_empresa']) && (int) $row['id_empresa'] === $idEmpresa;
        };

        foreach (DB::select($sqlLotesSinParticion, $paramsLotesSinParticion) as $row) {
            $arr = $normalizeLote($row);
            if ($empFilter($arr)) {
                $results[] = $arr;
            }
        }

        foreach (DB::select($sqlLotesConParticion, $paramsLotesConParticion) as $row) {
            $arr = $normalizeLote($row);
            if ($empFilter($arr)) {
                $results[] = $arr;
            }
        }

        foreach (DB::select($sqlBlendings) as $row) {
            $arr = $normalizeBlending($row);
            if ($empFilter($arr)) {
                $results[] = $arr;
            }
        }

        usort($results, static fn ($a, $b) => strcmp((string) ($a['correlativo'] ?? ''), (string) ($b['correlativo'] ?? '')));

        return $results;
    }

    /**
     * Obtener un lote o blending para validar reglas de negocio al crear un despacho.
     *
     * @return array<string, mixed>|null
     */
    public static function get_item_para_despacho(?int $idLote, ?int $idBlending, int $idEmpresa): ?array
    {
        if ($idLote !== null) {
            $row = DB::selectOne(
                'SELECT id, correlativo, id_empresa, peso_neto, peso_actual, esta_validado, esta_valorizado, estado
                 FROM lote_mineral
                 WHERE id = :id
                   AND id_empresa = :id_empresa
                 LIMIT 1',
                ['id' => $idLote, 'id_empresa' => $idEmpresa]
            );

            if (! $row) {
                return null;
            }

            return [
                'tipo' => 'LOTE',
                'id' => (int) $row->id,
                'correlativo' => (string) $row->correlativo,
                'peso_neto' => $row->peso_neto !== null ? (float) $row->peso_neto : 0.0,
                'peso_actual' => $row->peso_actual !== null ? (float) $row->peso_actual : ($row->peso_neto !== null ? (float) $row->peso_neto : 0.0),
                'esta_validado' => (int) ($row->esta_validado ?? 0) === 1,
                'esta_valorizado' => (int) ($row->esta_valorizado ?? 0) === 1,
                'estado' => (string) ($row->estado ?? ''),
            ];
        }

        if ($idBlending !== null) {
            $row = DB::selectOne(
                'SELECT id, correlativo, id_empresa, peso_neto, peso_actual, esta_confirmado
                 FROM blending
                 WHERE id = :id
                   AND id_empresa = :id_empresa
                 LIMIT 1',
                ['id' => $idBlending, 'id_empresa' => $idEmpresa]
            );

            if (! $row) {
                return null;
            }

            return [
                'tipo' => 'BLENDING',
                'id' => (int) $row->id,
                'correlativo' => (string) $row->correlativo,
                'peso_neto' => $row->peso_neto !== null ? (float) $row->peso_neto : 0.0,
                'peso_actual' => $row->peso_actual !== null ? (float) $row->peso_actual : ($row->peso_neto !== null ? (float) $row->peso_neto : 0.0),
                'esta_confirmado' => (int) ($row->esta_confirmado ?? 0) === 1,
            ];
        }

        return null;
    }

    /**
     * Decrementar `peso_actual` de un lote_mineral al crear un despacho.
     */
    public static function decrementar_peso_actual_lote(int $idLote, float $peso): void
    {
        DB::update(
            'UPDATE lote_mineral SET peso_actual = peso_actual - :peso WHERE id = :id',
            ['peso' => $peso, 'id' => $idLote]
        );
    }

    /**
     * Decrementar `peso_actual` de un blending al crear un despacho.
     */
    public static function decrementar_peso_actual_blending(int $idBlending, float $peso): void
    {
        DB::update(
            'UPDATE blending SET peso_actual = peso_actual - :peso WHERE id = :id',
            ['peso' => $peso, 'id' => $idBlending]
        );
    }

    /**
     * Crear cabecera de despacho. Retorna el ID.
     */
    public static function crear_despacho(
        int $idEmpleadoRegistro,
        int $idCliente,
        int $idEmpresa,
        string $correlativo,
        int $numeroCorrelativo,
        ?int $idPuntoDestino = null,
    ): int {
        return DB::table('despacho')->insertGetId([
            'id_cliente' => $idCliente,
            'id_punto_destino' => $idPuntoDestino,
            'id_empresa' => $idEmpresa,
            'id_empleado_registro' => $idEmpleadoRegistro,
            'correlativo' => $correlativo,
            'numero_correlativo' => $numeroCorrelativo,
            'es_anulado' => 0,
            'esta_finalizado' => 0,
            'created_at' => now()->toDateTimeString(),
        ]);
    }

    /**
     * Insertar un item en despacho_detalle.
     */
    public static function insertar_despacho_detalle(
        int $idDespacho,
        ?int $idBlending,
        ?int $idLoteMineral,
        float $pesoTomado,
        ?string $codigoPreliminar = null,
    ): int {
        return DB::table('despacho_detalle')->insertGetId([
            'id_despacho' => $idDespacho,
            'id_blending' => $idBlending,
            'id_lote_mineral' => $idLoteMineral,
            'peso_tomado' => $pesoTomado,
            'peso_actual' => $pesoTomado,
            'codigo_preliminar' => $codigoPreliminar,
        ]);
    }

    /**
     * Obtener la cantidad de unidades/detalles que consumen un despacho_detalle (para calcular numero_particion).
     */
    public static function count_distribuciones_por_despacho_detalle(int $idDespachoDetalle): int
    {
        $row = DB::selectOne(
            'SELECT COUNT(*) AS total FROM distribucion_detalle WHERE id_despacho_detalle = :id',
            ['id' => $idDespachoDetalle]
        );

        return (int) ($row->total ?? 0);
    }

    /**
     * Verificar si un despacho_detalle ya está asignado a una recepcion_unidad.
     */
    public static function existe_detalle_en_recepcion_unidad(int $idRecepcionUnidad, int $idDespachoDetalle): bool
    {
        $row = DB::selectOne(
            'SELECT COUNT(*) AS total FROM distribucion_detalle
             WHERE id_recepcion_unidad = :id_ru AND id_despacho_detalle = :id_dd',
            ['id_ru' => $idRecepcionUnidad, 'id_dd' => $idDespachoDetalle]
        );

        return (int) ($row->total ?? 0) > 0;
    }

    /**
     * Decrementar peso_actual de un despacho_detalle.
     */
    public static function decrementar_peso_actual_despacho_detalle(int $idDespachoDetalle, float $delta): bool
    {
        return DB::table('despacho_detalle')
            ->where('id', $idDespachoDetalle)
            ->update(['peso_actual' => DB::raw('peso_actual - '.(float) $delta)]) > 0;
    }

    /**
     * Obtener un despacho_detalle por su ID (para validaciones).
     *
     * @return array<string, mixed>|null
     */
    public static function get_despacho_detalle(int $id): ?array
    {
        $row = DB::selectOne('SELECT * FROM despacho_detalle WHERE id = :id', ['id' => $id]);
        if (! $row) {
            return null;
        }
        $row->id = (int) $row->id;
        $row->id_despacho = (int) $row->id_despacho;
        $row->peso_tomado = (float) $row->peso_tomado;
        $row->peso_actual = (float) $row->peso_actual;

        return (array) $row;
    }

    /**
     * Obtener los despacho_detalle de un despacho que aún no están asignados a la recepcion_unidad.
     *
     * @return array<int, object>
     */
    public static function get_lotes_disponibles_para_distribucion(int $idDespacho, int $idRecepcionUnidad): array
    {
        $sql = "
            SELECT
                dd.id,
                dd.id_despacho,
                dd.id_lote_mineral,
                dd.id_blending,
                dd.peso_tomado,
                dd.peso_actual,
                CASE
                    WHEN dd.id_lote_mineral IS NOT NULL THEN 'LOTE'
                    ELSE 'BLEND'
                END AS tipo_item,
                lm.correlativo AS lote_correlativo,
                bl.correlativo AS blending_correlativo,
                p.razon_social AS proveedor_razon_social
            FROM despacho_detalle dd
            LEFT JOIN lote_mineral lm ON lm.id = dd.id_lote_mineral
            LEFT JOIN blending bl ON bl.id = dd.id_blending
            LEFT JOIN proveedor p ON p.id = lm.id_proveedor_minero
            WHERE dd.id_despacho = :id_despacho
              AND dd.peso_actual > 0
              AND dd.id NOT IN (
                  SELECT ddid.id_despacho_detalle
                  FROM distribucion_detalle ddid
                  WHERE ddid.id_recepcion_unidad = :id_ru
              )
            ORDER BY dd.id ASC
        ";

        return DB::select($sql, [
            'id_despacho' => $idDespacho,
            'id_ru' => $idRecepcionUnidad,
        ]);
    }

    /**
     * Insertar un detalle en `distribucion_detalle` vinculado a `recepcion_unidad`.
     */
    public static function insertar_distribucion_detalle(
        int $idRecepcionUnidad,
        int $idDespachoDetalle,
        ?int $numeroParticion,
        float $pesoTomado,
    ): int {
        return DB::table('distribucion_detalle')->insertGetId([
            'id_recepcion_unidad' => $idRecepcionUnidad,
            'id_despacho_detalle' => $idDespachoDetalle,
            'numero_particion' => $numeroParticion,
            'peso_tomado' => $pesoTomado,
        ]);
    }

    /**
     * Actualizar la fecha de llegada al cliente en `recepcion_unidad`.
     */
    public static function update_distribucion_fecha_llegada(int $idRecepcionUnidad, string $fecha): bool
    {
        return DB::table('recepcion_unidad')
            ->where('id', $idRecepcionUnidad)
            ->update(['fecha_llegada_cliente' => $fecha]) > 0;
    }

    /**
     * Actualizar los datos reportados por el cliente para un detalle de `distribucion_detalle`.
     *
     * @param  array<string, mixed>  $datos
     */
    public static function update_detalle_datos_cliente(int $idDetalle, array $datos): bool
    {
        return DB::table('distribucion_detalle')
            ->where('id', $idDetalle)
            ->update($datos) > 0;
    }

    /**
     * Insertar `recepcion_unidad` automática para una programación de despacho.
     *
     * @param  array<string, mixed>  $data
     */
    public static function crear_recepcion_unidad_despacho(array $data): int
    {
        $bloqueados = CamposBloqueadosHelper::calcular($data);
        if (! empty($bloqueados)) {
            $data['campos_bloqueados'] = json_encode($bloqueados);
        }

        return DB::table('recepcion_unidad')->insertGetId($data);
    }

    /**
     * Compatibilidad con `RecepcionVisitasService`: si la `recepcion_unidad`
     * pertenece a un despacho (`id_despacho IS NOT NULL`), devuelve su propio ID.
     */
    public static function get_distribucion_id_for_recepcion_unidad(int $idRecepcionUnidad): ?int
    {
        $row = DB::table('recepcion_unidad')
            ->where('id', $idRecepcionUnidad)
            ->whereNotNull('id_despacho')
            ->value('id');

        return $row !== null ? (int) $row : null;
    }

    /**
     * Obtener fila cruda de `recepcion_unidad`.
     */
    public static function get_recepcion_unidad_raw(int $idRecepcionUnidad): ?object
    {
        return DB::table('recepcion_unidad')->where('id', $idRecepcionUnidad)->first();
    }

    /**
     * Verificar si ya existe otra unidad de despacho en este despacho con la misma fecha_estimada_llegada.
     *
     * @return array<int, object>
     */
    public static function get_distribuciones_con_misma_fecha_estimada(int $idDespacho, string $fechaEstimada, ?int $idExcluir = null): array
    {
        $sql = '
        SELECT id, id_vehiculo, fecha_estimada_llegada, estado_despacho AS estado
        FROM recepcion_unidad
        WHERE id_despacho = :id_despacho
          AND fecha_estimada_llegada = :fecha
        ';
        $params = ['id_despacho' => $idDespacho, 'fecha' => $fechaEstimada];
        if ($idExcluir !== null) {
            $sql .= ' AND id <> :id_excluir';
            $params['id_excluir'] = $idExcluir;
        }
        $sql .= ';';

        return DB::select($sql, $params);
    }

    /**
     * Obtener una unidad de despacho (`recepcion_unidad` con `id_despacho IS NOT NULL`) por su ID.
     *
     * @return array<string, mixed>|null
     */
    public static function get_distribucion(int $id): ?array
    {
        $sql = '
        SELECT
            ru.id,
            ru.id AS id_recepcion_unidad,
            ru.id_despacho,
            ru.id_sucursal,
            ru.id_empresa_transporte,
            ru.id_vehiculo,
            ru.id_vehiculo_carreta,
            ru.id_empleado_autoriza AS id_empleado_registro,
            ru.fecha_estimada_llegada,
            ru.fecha_llegada_cliente,
            ru.log_cambios,
            ru.created_at,
            ru.estado_despacho AS estado,
            ru.estado_despacho,
            ru.estado AS recepcion_estado
        FROM recepcion_unidad ru
        WHERE ru.id = :id
          AND ru.id_despacho IS NOT NULL
        LIMIT 1
        ';
        $row = DB::selectOne($sql, ['id' => $id]);
        if (! $row) {
            return null;
        }
        $row->id = (int) $row->id;
        $row->id_recepcion_unidad = (int) $row->id_recepcion_unidad;
        $row->id_despacho = (int) $row->id_despacho;
        $row->id_sucursal = $row->id_sucursal !== null ? (int) $row->id_sucursal : null;
        $row->id_empresa_transporte = $row->id_empresa_transporte !== null ? (int) $row->id_empresa_transporte : null;
        $row->id_vehiculo = $row->id_vehiculo !== null ? (int) $row->id_vehiculo : null;
        $row->id_vehiculo_carreta = $row->id_vehiculo_carreta !== null ? (int) $row->id_vehiculo_carreta : null;
        $row->id_empleado_registro = $row->id_empleado_registro !== null ? (int) $row->id_empleado_registro : null;
        $row->log_cambios = $row->log_cambios ? json_decode($row->log_cambios, true) : null;

        return (array) $row;
    }

    /**
     * Verificar si todas las unidades de despacho del despacho están en el estado esperado (para Anular).
     */
    public static function all_distribuciones_en_estado(int $idDespacho, string $estadoEsperado): bool
    {
        $row = DB::selectOne('
            SELECT
                COUNT(*) AS total,
                SUM(CASE WHEN estado_despacho = :estado THEN 1 ELSE 0 END) AS ok
            FROM recepcion_unidad
            WHERE id_despacho = :id_despacho
        ', ['id_despacho' => $idDespacho, 'estado' => $estadoEsperado]);

        if (! $row || (int) $row->total === 0) {
            return true;
        }

        return (int) $row->total === (int) $row->ok;
    }

    /**
     * Obtener un despacho por ID (cabecera básica).
     */
    public static function get_despacho_basico(int $id): ?object
    {
        return DB::table('despacho')->where('id', $id)->first();
    }

    /**
     * Marcar despacho como anulado.
     */
    public static function anular_despacho(int $id, int $idEmpleadoAnulacion): bool
    {
        return DB::table('despacho')
            ->where('id', $id)
            ->where('es_anulado', 0)
            ->update([
                'es_anulado' => 1,
                'id_empleado_anulacion' => $idEmpleadoAnulacion,
                'fecha_hora_anulacion' => now()->toDateTimeString(),
            ]) > 0;
    }

    /**
     * Marcar despacho como finalizado (`esta_finalizado = 1`, `id_empleado_fin`,
     * y `fecha_hora_fin` protegido con `Schema::hasColumn`).
     */
    public static function finalizar_despacho(int $id, int $idEmpleadoFin): bool
    {
        $updates = [
            'esta_finalizado' => 1,
            'id_empleado_fin' => $idEmpleadoFin,
        ];

        if (self::has_fecha_hora_fin_column()) {
            $updates['fecha_hora_fin'] = now()->toDateTimeString();
        }

        return DB::table('despacho')
            ->where('id', $id)
            ->where('es_anulado', 0)
            ->update($updates) > 0;
    }

    /**
     * Restaurar peso_actual de los despacho_detalle y de los lotes/blends (al Anular).
     */
    public static function restaurar_peso_actual_despacho_detalles(int $idDespacho): void
    {
        DB::statement('
            UPDATE despacho_detalle dd
            INNER JOIN distribucion_detalle ddt ON ddt.id_despacho_detalle = dd.id
            INNER JOIN recepcion_unidad ru ON ru.id = ddt.id_recepcion_unidad
            SET dd.peso_actual = dd.peso_actual + ddt.peso_tomado
            WHERE ru.id_despacho = :id
        ', ['id' => $idDespacho]);
    }

    /**
     * Actualizar una `recepcion_unidad` (estado, estado_despacho, log_cambios, etc.).
     *
     * @param  array<string, mixed>  $updates
     */
    public static function update_recepcion_unidad(int $id, array $updates): bool
    {
        return DB::table('recepcion_unidad')
            ->where('id', $id)
            ->update($updates) >= 0;
    }

    /**
     * Contar detalles de `distribucion_detalle` de un `despacho_detalle` que aún no
     * tienen fecha de llegada o ley del cliente para el elemento indicado.
     */
    public static function count_distribuciones_incompletas_para_ley(int $idDespachoDetalle, bool $esOro): int
    {
        $columnaLey = $esOro ? 'ddt.ley_oro_cliente' : 'ddt.ley_plata_cliente';

        return DB::table('distribucion_detalle as ddt')
            ->join('recepcion_unidad as ru', 'ru.id', '=', 'ddt.id_recepcion_unidad')
            ->where('ddt.id_despacho_detalle', $idDespachoDetalle)
            ->where(function ($q) use ($columnaLey) {
                $q->whereNull('ru.fecha_llegada_cliente')
                    ->orWhereNull($columnaLey)
                    ->orWhere($columnaLey, '<=', 0);
            })
            ->count();
    }

    /**
     * Obtener un detalle de `distribucion_detalle` con la info del lote/blending.
     *
     * @return array<string, mixed>|null
     */
    public static function get_detalle_by_id_with_lote(int $idDetalle): ?array
    {
        $sql = "
            SELECT
                ddt.id,
                ddt.id_recepcion_unidad,
                ddt.id_despacho_detalle,
                ddt.numero_particion,
                ddt.peso_tomado,
                tb.id AS id_ticket_balanza,
                ddt.peso_tara,
                ddt.fecha_hora_peso_tara,
                ddt.peso_bruto,
                ddt.fecha_hora_peso_bruto,
                ddt.peso_neto,
                ddt.peso_tara_confirmado,
                ddt.peso_bruto_confirmado,
                ddt.observaciones,
                ddt.peso_neto_cliente,
                ddt.codigo_cliente,
                ddt.ley_oro_cliente,
                ddt.ley_plata_cliente,
                ddt.ley_humedad_cliente,
                dd.id_lote_mineral AS detalle_id_lote_mineral,
                dd.id_blending AS detalle_id_blending,
                lm.correlativo AS lote_correlativo,
                lm.ley_humedad AS lote_ley_humedad,
                lm.ley_oro AS lote_ley_oro,
                lm.ley_plata AS lote_ley_plata,
                b.correlativo AS blending_correlativo,
                b.ley_humedad AS blending_ley_humedad,
                b.ley_oro AS blending_ley_oro,
                b.ley_plata AS blending_ley_plata,
                COALESCE(p.razon_social, '—') AS proveedor_razon_social,
                d.correlativo AS despacho_correlativo
            FROM distribucion_detalle ddt
            INNER JOIN despacho_detalle dd ON dd.id = ddt.id_despacho_detalle
            INNER JOIN despacho d ON d.id = dd.id_despacho
            LEFT JOIN lote_mineral lm ON lm.id = dd.id_lote_mineral
            LEFT JOIN proveedor p ON p.id = lm.id_proveedor_minero
            LEFT JOIN blending b ON b.id = dd.id_blending
            ".TicketBalanzaData::join_activo_distribucion_detalle('ddt.id', 'tb')."
            WHERE ddt.id = :id
            LIMIT 1
        ";

        $row = DB::selectOne($sql, ['id' => $idDetalle]);
        if (! $row) {
            return null;
        }
        $row->id = (int) $row->id;
        $row->id_recepcion_unidad = (int) $row->id_recepcion_unidad;
        $row->id_despacho_detalle = (int) $row->id_despacho_detalle;
        $row->peso_tara_confirmado = (bool) ($row->peso_tara_confirmado ?? false);
        $row->peso_bruto_confirmado = (bool) ($row->peso_bruto_confirmado ?? false);

        return (array) $row;
    }

    /**
     * Actualizar el pesaje (tara/bruto/neto) de un detalle en `distribucion_detalle`.
     */
    public static function update_detalle_pesaje(
        int $idDetalle,
        ?float $pesoTara,
        ?float $pesoBruto,
        ?float $pesoNeto,
        ?bool $confirmarTara = null,
        ?bool $confirmarBruto = null
    ): bool {
        $sets = [];
        $params = [];

        if ($pesoTara !== null) {
            $sets[] = 'peso_tara = ?';
            $sets[] = 'fecha_hora_peso_tara = NOW()';
            $params[] = round($pesoTara, 3);
        }
        if ($pesoBruto !== null) {
            $sets[] = 'peso_bruto = ?';
            $sets[] = 'fecha_hora_peso_bruto = NOW()';
            $params[] = round($pesoBruto, 3);
        }
        if ($pesoNeto !== null) {
            $sets[] = 'peso_neto = ?';
            $params[] = round($pesoNeto, 3);
        }

        if ($confirmarTara === true) {
            $sets[] = 'peso_tara_confirmado = 1';
        } elseif ($confirmarTara === false) {
            $sets[] = 'peso_tara_confirmado = 0';
        }
        if ($confirmarBruto === true) {
            $sets[] = 'peso_bruto_confirmado = 1';
        } elseif ($confirmarBruto === false) {
            $sets[] = 'peso_bruto_confirmado = 0';
        }

        $taraChanged = $pesoTara !== null;
        $taraUnconfirmed = $confirmarTara === false;
        if ($taraChanged || $taraUnconfirmed) {
            $sets[] = 'peso_bruto = NULL';
            $sets[] = 'fecha_hora_peso_bruto = NULL';
            $sets[] = 'peso_neto = NULL';
            $sets[] = 'peso_bruto_confirmado = 0';
        }

        $params[] = $idDetalle;
        $sql = 'UPDATE distribucion_detalle SET '.implode(', ', $sets).' WHERE id = ?';

        return DB::update($sql, $params) > 0;
    }

    /**
     * Generar un nuevo ticket_balanza y devolver {id, correlativo}.
     *
     * @return array{id:int, correlativo:string}
     */
    public static function generar_ticket_balanza(?int $idDistribucionDetalle = null): array
    {
        $ticketData = CorrelativoHelper::generar(
            tabla: 'ticket_balanza',
            prefijo: '',
            filtros: [],
            longitudCeros: 0,
            reseteo: Periodo::Diario,
            formatoFecha: 'dmy',
            incluirPrefijo: false,
        );

        $values = [
            'correlativo' => $ticketData['correlativo'],
            'numero_correlativo' => $ticketData['numero_correlativo'],
            'id_distribucion_detalle' => $idDistribucionDetalle,
            'created_at' => now(),
        ];
        if (TicketBalanzaData::has_esta_anulado()) {
            $values['esta_anulado'] = 0;
        }

        $id = DB::table('ticket_balanza')->insertGetId($values);

        return [
            'id' => (int) $id,
            'correlativo' => (string) $ticketData['correlativo'],
        ];
    }

    /**
     * Actualizar ley final y flag de confirmación de un despacho_detalle.
     */
    public static function actualizar_ley_final_despacho_detalle(
        int $idDetalle,
        string $elemento,
        float $leyFinal,
        bool $confirmada
    ): bool {
        $campoLey = strtolower($elemento) === 'oro' ? 'ley_oro_final' : 'ley_plata_final';
        $campoConf = strtolower($elemento) === 'oro' ? 'ley_oro_final_confirmada' : 'ley_plata_final_confirmada';

        return DB::table('despacho_detalle')
            ->where('id', $idDetalle)
            ->update([
                $campoLey => round($leyFinal, 3),
                $campoConf => $confirmada,
            ]) >= 0;
    }

    public static function update_detalle_observaciones(int $idDetalle, ?string $observaciones): bool
    {
        return DB::table('distribucion_detalle')
            ->where('id', $idDetalle)
            ->update(['observaciones' => $observaciones]) >= 0;
    }
}
