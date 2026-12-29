<?php

namespace App\Modules\RecepcionMineral\Data;

use App\Data\GuiasData;
use App\Data\TicketBalanzaData;
use App\Modules\RecepcionUnidades\Data\RecepcionUnidadesData;
use App\Shared\Enums\_Generic\EstadoBase;
use App\Shared\Enums\_Generic\EstadoPesaje;
use App\Shared\Enums\_Generic\MotivoTraslado;
use App\Shared\Enums\_Generic\Periodo;
use App\Shared\Enums\ValorizacionCompra\EstadoValorizacionCompra;
use App\Shared\Helpers\CorrelativoHelper;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class RecepcionMineralData
{
    /**
     * JOIN 1:1 a la guía de Entrada más relevante para un lote (o partición),
     * priorizando la guía cuyo proveedor emisor coincida con el proveedor del
     * lote; en su defecto toma una guía de entrada sin emisor o la primera
     * activa de la recepción.
     */
    private static function join_guia_entrada_lote(
        string $ruExpr,
        string $provExpr,
        string $guiaAlias = 'ge',
    ): string {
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
     * JOIN al PROVEEDOR PRINCIPAL de una recepción.
     *
     * `proveedor_recepcion` es 1:N (una fila por proveedor de la carga), así que
     * un JOIN directo a esa tabla MULTIPLICARÍA las filas de la consulta (y con
     * ellas los kilos de los dashboards). Esta derived table colapsa a UNA fila
     * por recepción — el primer proveedor registrado (`pr.id` ASC) — por lo que
     * el JOIN es 1:1 y NO altera ningún agregado.
     *
     * @param  string  $aliasRecepcion  Alias de `recepcion_unidad` en la consulta.
     * @param  string  $aliasSalida  Alias de la derived table en el SELECT.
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

    /**
     * Guía principal de una recepción aplicando la prioridad de negocio:
     * proveedor de la CARGA → proveedor principal de la recepción → primera
     * entrada del array `guias`.
     *
     * @param  array<int, array{id_proveedor: int, guia_remitente: string, guia_transportista: string, guia_remitente_archivo: ?array, guia_transportista_archivo: ?array}>  $guias
     * @return array{id_proveedor: int, guia_remitente: string, guia_transportista: string, guia_remitente_archivo: ?array, guia_transportista_archivo: ?array}|null
     */
    private static function guia_por_prioridad(array $guias, ?int $idProveedorCarga, ?int $idProveedorRecepcion): ?array
    {
        if (empty($guias)) {
            return null;
        }

        foreach ([$idProveedorCarga, $idProveedorRecepcion] as $idProveedor) {
            if ($idProveedor === null || $idProveedor <= 0) {
                continue;
            }
            foreach ($guias as $guia) {
                if ((int) $guia['id_proveedor'] === $idProveedor) {
                    return $guia;
                }
            }
        }

        return $guias[0];
    }

    /**
     * Hidratar el contrato de guías, proveedores y clientes de una recepción
     * usando la tabla unificada `guia`.
     *
     * @param  array<int, array<string, mixed>>  $guias
     * @param  array<int, array{id_proveedor: int, razon_social: string, ruc: ?string}>  $proveedores
     * @param  array<int, array{id_cliente: int, razon_social: string, ruc: ?string}>  $clientes
     * @param  int|null  $idProveedorCarga  Proveedor de la carga (lote padre), que tiene prioridad sobre el principal de la recepción.
     */
    private static function hidratar_contrato_guias(
        object $item,
        array $guias,
        array $proveedores,
        array $clientes = [],
        ?int $idProveedorCarga = null
    ): void {
        $item->guias = array_values($guias);
        $item->proveedores = array_values($proveedores);
        $item->clientes = array_values($clientes);

        $principal = $item->proveedores[0] ?? null;
        $item->id_proveedor_minero = $principal !== null ? $principal['id_proveedor'] : null;
        $item->proveedor_razon_social = $principal !== null ? $principal['razon_social'] : null;
        $item->proveedor_principal = $principal;

        $guia = self::guia_por_prioridad($item->guias, $idProveedorCarga, $item->id_proveedor_minero);
        $item->guia_remitente = ($guia['guia_remitente'] ?? '') !== '' ? $guia['guia_remitente'] : null;
        $item->guia_transportista = ($guia['guia_transportista'] ?? '') !== '' ? $guia['guia_transportista'] : null;
        $item->documentos_programacion = [
            'guia_remitente' => $guia['guia_remitente_archivo'] ?? null,
            'guia_transportista' => $guia['guia_transportista_archivo'] ?? null,
        ];
    }

    /**
     * Obtener el listado de recepciones para el módulo de mineral, filtradas por sucursal
     */
    public static function get_recepciones_mineral(array $filters)
    {
        $sql = '
        SELECT
            ru.id,
            ru.id_empleado_recepcion AS id_empleado_registro,
            CONCAT(emp_reg.nombre, " ", emp_reg.apellido) AS empleado_registro_nombre,
            ru.id_vehiculo,
            v.placa AS vehiculo_placa,
            NULL AS vehiculo_serie,
            ru.id_empresa_transporte,
            et.razon_social AS empresa_transporte_razon_social,
            ru.id_tipo_vehiculo,
            tv.nombre AS tipo_vehiculo_nombre,
            ru.id_conductor,
            CONCAT(c.nombre, " ", c.apellido) AS conductor_nombre_completo,
            c.dni AS conductor_dni,
            ru.tipo_ingreso,
            ru.id_vehiculo_carreta,
            vc.placa AS vehiculo_carreta_placa,
            ru.fecha_hora_ingreso,
            ru.fecha_hora_salida,
            ru.fecha_hora_inicio_pesaje,
            ru.fecha_hora_final_pesaje,
            ru.evidencias,
            ru.observacion,
            ru.estado,
            ru.estado_salida,
            ru.estado_pesaje,
            ru.id_sucursal AS id_sucursal,
            ru.id_despacho AS id_despacho,
            ru.fecha_llegada_cliente,
            ru.estado_despacho,
            dsp.correlativo AS despacho_correlativo,
            cli_dsp.razon_social AS despacho_cliente_nombre,
            pg_dsp.direccion AS despacho_destino_direccion,
            ru.es_recepcion_ficticia,
            ru.es_programacion,
            prp.id_proveedor_minero AS id_proveedor_minero,
            prr.razon_social AS proveedor_nombre_recepcion_unidad,
            ru.id_ticket_recepcion_unidades,
            tru.correlativo AS ticket_correlativo
        FROM
            recepcion_unidad ru
        '.self::join_proveedor_principal('ru').'
        LEFT JOIN despacho dsp ON dsp.id = ru.id_despacho
        LEFT JOIN cliente cli_dsp ON cli_dsp.id = dsp.id_cliente
        LEFT JOIN punto_guia pg_dsp ON pg_dsp.id = dsp.id_punto_destino
        LEFT JOIN empleado emp_reg ON emp_reg.id = ru.id_empleado_recepcion
        LEFT JOIN vehiculo v ON v.id = ru.id_vehiculo
        LEFT JOIN vehiculo vc ON vc.id = ru.id_vehiculo_carreta
        LEFT JOIN empresa_transporte et ON et.id = ru.id_empresa_transporte
        LEFT JOIN tipo_vehiculo tv ON tv.id = ru.id_tipo_vehiculo
        LEFT JOIN conductor c ON c.id = ru.id_conductor
        LEFT JOIN proveedor prr ON prr.id = prp.id_proveedor_minero
        LEFT JOIN ticket_recepcion_unidades tru ON tru.id = ru.id_ticket_recepcion_unidades
        WHERE ru.id_sucursal = :id_sucursal
          AND ru.estado = "En Planta"
        ';

        $params = ['id_sucursal' => (int) $filters['id_sucursal']];

        if (! empty($filters['estado_pesaje'])) {
            $sql .= ' AND ru.estado_pesaje = :estado_pesaje';
            $params['estado_pesaje'] = $filters['estado_pesaje'];
        } else {
            $sql .= ' AND ru.estado_pesaje IN ("Sin Pesar", "En Proceso")';
        }

        if (! empty($filters['fecha_inicio'])) {
            $sql .= ' AND DATE(COALESCE(ru.fecha_hora_ingreso, ru.created_at)) >= :fecha_inicio';
            $params['fecha_inicio'] = $filters['fecha_inicio'];
        }

        if (! empty($filters['fecha_fin'])) {
            $sql .= ' AND DATE(COALESCE(ru.fecha_hora_ingreso, ru.created_at)) <= :fecha_fin';
            $params['fecha_fin'] = $filters['fecha_fin'];
        }

        $sql .= ' AND ru.es_recepcion_ficticia = 0';

        $sql .= ' ORDER BY ru.fecha_hora_ingreso DESC;';

        $results = DB::select($sql, $params);

        // IDs de recepciones tipo Despacho para cargar sus detalles de distribución.
        $despachoIds = [];
        foreach ($results as $r) {
            if (($r->tipo_ingreso ?? null) === 'Despacho de Mineral') {
                $despachoIds[] = (int) $r->id;
            }
        }
        $distribucionesPorRecepcion = self::get_distribucion_detalles_by_recepciones($despachoIds);

        $idsRecepciones = array_map(static fn ($r) => (int) $r->id, $results);

        // Proveedores, clientes, guías y lotes de cada unidad en batch (evita N+1).
        $proveedoresPorRecepcion = RecepcionUnidadesData::get_proveedores_por_recepcion($idsRecepciones);
        $clientesPorRecepcion = RecepcionUnidadesData::get_clientes_por_recepcion($idsRecepciones);
        $guiasPorRecepcion = RecepcionUnidadesData::get_guias_por_recepcion($idsRecepciones, 'Entrada');
        $lotesPorRecepcion = self::get_lotes_by_recepciones($idsRecepciones, $proveedoresPorRecepcion);

        foreach ($results as $item) {
            if (isset($item->evidencias)) {
                $item->evidencias = json_decode($item->evidencias, true) ?? [];
            }
            $proveedores = $proveedoresPorRecepcion[(int) $item->id] ?? [];
            $clientes = $clientesPorRecepcion[(int) $item->id] ?? [];
            $guias = $guiasPorRecepcion[(int) $item->id] ?? [];
            self::hidratar_contrato_guias($item, $guias, $proveedores, $clientes);
            $item->id_despacho = isset($item->id_despacho) && $item->id_despacho !== null
                ? (int) $item->id_despacho
                : null;
            $item->lotes = $lotesPorRecepcion[(int) $item->id] ?? [];
            // Adjuntar los detalles de distribución (vacío si no es despacho o no hay detalles)
            $item->distribucion_detalles = $distribucionesPorRecepcion[(int) $item->id] ?? [];
        }

        return $results;
    }

    /**
     * Obtener los detalles de distribución para varias recepciones (solo aplica a recepciones tipo Despacho).
     *
     * @param  array<int, int>  $idRecepcionesUnidad
     * @return array<int, array<int, object>> indexado por id de recepción_unidad
     */
    public static function get_distribucion_detalles_by_recepciones(array $idRecepcionesUnidad): array
    {
        $out = [];
        if (empty($idRecepcionesUnidad)) {
            return $out;
        }

        $placeholders = implode(',', array_fill(0, count($idRecepcionesUnidad), '?'));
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
                ddt.id_recepcion_unidad AS recepcion_unidad_id,
                dd.id_lote_mineral AS detalle_id_lote_mineral,
                dd.id_blending AS detalle_id_blending,
                dd.peso_tomado AS despacho_detalle_peso_tomado,
                dd.peso_actual AS despacho_detalle_peso_actual,
                dd.codigo_preliminar AS codigo_preliminar,
                lm.correlativo AS lote_correlativo,
                lm.ley_humedad AS lote_ley_humedad,
                b.correlativo AS blending_correlativo,
                b.ley_humedad AS blending_ley_humedad,
                pr.razon_social AS proveedor_razon_social,
                tb.correlativo AS ticket_correlativo,
                d.id AS id_despacho,
                d.correlativo AS despacho_correlativo,
                d.es_anulado AS despacho_es_anulado
            FROM distribucion_detalle ddt
            INNER JOIN despacho_detalle dd ON dd.id = ddt.id_despacho_detalle
            INNER JOIN despacho d ON d.id = dd.id_despacho
            LEFT JOIN lote_mineral lm ON lm.id = dd.id_lote_mineral
            LEFT JOIN blending b ON b.id = dd.id_blending
            LEFT JOIN proveedor pr ON pr.id = lm.id_proveedor_minero
            ".TicketBalanzaData::join_activo_distribucion_detalle('ddt.id', 'tb')."
            WHERE ddt.id_recepcion_unidad IN ($placeholders)
            ORDER BY ddt.id_recepcion_unidad, ddt.id ASC
        ";
        $rows = DB::select($sql, $idRecepcionesUnidad);

        foreach ($rows as $r) {
            self::normalizar_distribucion_detalle($r);
            $out[$r->recepcion_unidad_id][] = $r;
        }

        return $out;
    }

    /**
     * Obtener los detalles de distribución de una sola recepción de unidad.
     *
     * @return array<int, object>
     */
    public static function get_distribucion_detalles_by_recepcion(int $idRecepcionUnidad): array
    {
        return self::get_distribucion_detalles_by_recepciones([$idRecepcionUnidad])[$idRecepcionUnidad] ?? [];
    }

    /**
     * Obtener un detalle de distribución específico por su ID.
     */
    public static function get_distribucion_detalle_by_id(int $idDetalle): ?object
    {
        $sql = '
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
                ddt.id_recepcion_unidad AS recepcion_unidad_id,
                dd.id_lote_mineral AS detalle_id_lote_mineral,
                dd.id_blending AS detalle_id_blending,
                dd.peso_tomado AS despacho_detalle_peso_tomado,
                dd.peso_actual AS despacho_detalle_peso_actual,
                dd.codigo_preliminar AS codigo_preliminar,
                lm.correlativo AS lote_correlativo,
                lm.ley_humedad AS lote_ley_humedad,
                b.correlativo AS blending_correlativo,
                b.ley_humedad AS blending_ley_humedad,
                pr.razon_social AS proveedor_razon_social,
                tb.correlativo AS ticket_correlativo,
                d.id AS id_despacho,
                d.correlativo AS despacho_correlativo,
                d.es_anulado AS despacho_es_anulado
            FROM distribucion_detalle ddt
            INNER JOIN despacho_detalle dd ON dd.id = ddt.id_despacho_detalle
            INNER JOIN despacho d ON d.id = dd.id_despacho
            LEFT JOIN lote_mineral lm ON lm.id = dd.id_lote_mineral
            LEFT JOIN blending b ON b.id = dd.id_blending
            LEFT JOIN proveedor pr ON pr.id = lm.id_proveedor_minero
            '.TicketBalanzaData::join_activo_distribucion_detalle('ddt.id', 'tb').'
            WHERE ddt.id = :id
            LIMIT 1
        ';
        $row = DB::selectOne($sql, ['id' => $idDetalle]);
        if (! $row) {
            return null;
        }
        self::normalizar_distribucion_detalle($row);

        return $row;
    }

    private static function normalizar_distribucion_detalle(object $r): void
    {
        $r->id = (int) $r->id;
        $r->id_recepcion_unidad = (int) $r->id_recepcion_unidad;
        $r->id_despacho = isset($r->id_despacho) && $r->id_despacho !== null ? (int) $r->id_despacho : null;
        $r->id_despacho_detalle = (int) $r->id_despacho_detalle;
        $r->numero_particion = $r->numero_particion !== null ? (int) $r->numero_particion : null;
        $r->peso_tomado = (float) $r->peso_tomado;
        $r->id_ticket_balanza = $r->id_ticket_balanza !== null ? (int) $r->id_ticket_balanza : null;
        $r->peso_tara = $r->peso_tara !== null ? (float) $r->peso_tara : null;
        $r->fecha_hora_peso_tara = $r->fecha_hora_peso_tara !== null ? (string) $r->fecha_hora_peso_tara : null;
        $r->peso_bruto = $r->peso_bruto !== null ? (float) $r->peso_bruto : null;
        $r->fecha_hora_peso_bruto = $r->fecha_hora_peso_bruto !== null ? (string) $r->fecha_hora_peso_bruto : null;
        $r->peso_neto = $r->peso_neto !== null ? (float) $r->peso_neto : null;
        $r->peso_tara_confirmado = (bool) $r->peso_tara_confirmado;
        $r->peso_bruto_confirmado = (bool) $r->peso_bruto_confirmado;
        $r->lote_ley_humedad = $r->lote_ley_humedad !== null ? (float) $r->lote_ley_humedad : null;
        $r->blending_ley_humedad = $r->blending_ley_humedad !== null ? (float) $r->blending_ley_humedad : null;
        $r->despacho_detalle_peso_tomado = isset($r->despacho_detalle_peso_tomado) && $r->despacho_detalle_peso_tomado !== null
            ? (float) $r->despacho_detalle_peso_tomado
            : null;
        $r->despacho_detalle_peso_actual = isset($r->despacho_detalle_peso_actual) && $r->despacho_detalle_peso_actual !== null
            ? (float) $r->despacho_detalle_peso_actual
            : null;
        $r->ticket_correlativo = $r->ticket_correlativo !== null ? (string) $r->ticket_correlativo : null;
        $r->despacho_correlativo = $r->despacho_correlativo !== null ? (string) $r->despacho_correlativo : null;
        $r->despacho_es_anulado = (bool) $r->despacho_es_anulado;
        $r->detalle_id_lote_mineral = $r->detalle_id_lote_mineral !== null ? (int) $r->detalle_id_lote_mineral : null;
        $r->detalle_id_blending = $r->detalle_id_blending !== null ? (int) $r->detalle_id_blending : null;
        $r->observaciones = $r->observaciones !== null ? (string) $r->observaciones : null;
        $r->recepcion_unidad_id = (int) $r->recepcion_unidad_id;
    }

    /**
     * Normaliza pesos que en MySQL tienen DEFAULT 0 cuando aún no se registró
     * la fecha/hora de pesaje correspondiente, para que la UI distinga
     * correctamente un peso pendiente (`null`) de un peso efectivamente medido.
     */
    private static function normalizar_pesos_sin_fecha(object $item): void
    {
        $sinFechaInicial = ! isset($item->fecha_hora_peso_inicial) || $item->fecha_hora_peso_inicial === null;
        $sinFechaFinal = ! isset($item->fecha_hora_peso_final) || $item->fecha_hora_peso_final === null;

        $item->peso_inicial = ($sinFechaInicial && ($item->peso_inicial === null || (float) $item->peso_inicial <= 0))
            ? null
            : ($item->peso_inicial !== null ? (float) $item->peso_inicial : null);

        $item->peso_final = ($sinFechaFinal && ($item->peso_final === null || (float) $item->peso_final <= 0))
            ? null
            : ($item->peso_final !== null ? (float) $item->peso_final : null);

        $item->peso_neto = ($sinFechaFinal && ($item->peso_neto === null || (float) $item->peso_neto <= 0))
            ? null
            : ($item->peso_neto !== null ? (float) $item->peso_neto : null);
    }

    /**
     * Normaliza el JSON de evidencias de pesaje al formato fijo:
     * { "peso_inicial": object|null, "peso_final": object|null }.
     *
     * @return array{peso_inicial: array<string, mixed>|null, peso_final: array<string, mixed>|null}
     */
    public static function normalizar_evidencias_pesaje(mixed $raw): array
    {
        $decoded = is_string($raw) ? (json_decode($raw, true) ?? []) : (is_array($raw) ? $raw : []);

        $pesoInicial = is_array($decoded) && array_key_exists('peso_inicial', $decoded) && is_array($decoded['peso_inicial'])
            ? $decoded['peso_inicial']
            : null;
        $pesoFinal = is_array($decoded) && array_key_exists('peso_final', $decoded) && is_array($decoded['peso_final'])
            ? $decoded['peso_final']
            : null;

        return [
            'peso_inicial' => $pesoInicial,
            'peso_final' => $pesoFinal,
        ];
    }

    /**
     * @param  array<int, mixed>  $proveedores
     */
    private static function normalizar_lote(object $item, array $proveedores = []): void
    {
        $item->evidencias = self::normalizar_evidencias_pesaje($item->evidencias ?? null);
        $item->id_empresa = $item->id_empresa !== null ? (int) $item->id_empresa : null;
        $item->id_cliente = property_exists($item, 'id_cliente') && $item->id_cliente !== null
            ? (int) $item->id_cliente
            : null;
        $item->cliente_nombre = property_exists($item, 'cliente_nombre') && $item->cliente_nombre !== null
            ? (string) $item->cliente_nombre
            : null;
        $item->id_proveedor_minero_recepcion = $item->id_proveedor_minero_recepcion !== null
            ? (int) $item->id_proveedor_minero_recepcion
            : null;
        $item->proveedores_recepcion = array_values($proveedores);
        $item->id_punto_origen = $item->id_punto_origen !== null ? (int) $item->id_punto_origen : null;
        $item->esta_validado = isset($item->esta_validado) ? (bool) $item->esta_validado : false;
        $item->esta_valorizado = isset($item->esta_valorizado) ? (bool) $item->esta_valorizado : false;
        self::normalizar_pesos_sin_fecha($item);
        $item->peso_actual = $item->peso_actual !== null ? (float) $item->peso_actual : null;
        $item->tiene_particion = $item->tiene_particion !== null ? (bool) $item->tiene_particion : false;
        $item->particionado_desde_balanza = $item->particionado_desde_balanza !== null ? (bool) $item->particionado_desde_balanza : false;
        $item->particion_finalizada = $item->particion_finalizada !== null ? (bool) $item->particion_finalizada : false;
        $item->id_empleado_fin_particion = $item->id_empleado_fin_particion !== null ? (int) $item->id_empleado_fin_particion : null;
        $item->fecha_hora_fin_particion = $item->fecha_hora_fin_particion !== null ? (string) $item->fecha_hora_fin_particion : null;
        $item->id_vehiculo = $item->id_vehiculo !== null ? (int) $item->id_vehiculo : null;
        $item->id_empresa_transporte = $item->id_empresa_transporte !== null ? (int) $item->id_empresa_transporte : null;
        $item->id_tipo_vehiculo = $item->id_tipo_vehiculo !== null ? (int) $item->id_tipo_vehiculo : null;
        $item->id_conductor = $item->id_conductor !== null ? (int) $item->id_conductor : null;
        $item->log_cambios = isset($item->log_cambios)
            ? (is_string($item->log_cambios) ? (json_decode($item->log_cambios, true) ?? []) : ($item->log_cambios ?? []))
            : [];
    }

    /**
     * Consulta unificada de lotes de mineral (listado por recepciones o detalle por ID),
     * siguiendo el mismo patrón de EmpresasData::get_empresas().
     *
     * @param  array<int, int>|null  $recepcionUnidadIds
     * @param  array<int, array<int, mixed>>  $proveedoresPorRecepcion
     * @return array<int|string, mixed>|null
     */
    public static function get_lotes(
        ?int $id = null,
        ?array $recepcionUnidadIds = null,
        array $proveedoresPorRecepcion = [],
    ): ?array {
        if ($id === null && $recepcionUnidadIds !== null && empty($recepcionUnidadIds)) {
            return [];
        }

        $hasIdCliente = Schema::hasColumn('lote_mineral', 'id_cliente');
        $selectCliente = $hasIdCliente
            ? "lm.id_cliente,\n            cli.razon_social AS cliente_nombre,"
            : "NULL AS id_cliente,\n            NULL AS cliente_nombre,";
        $joinCliente = $hasIdCliente
            ? 'LEFT JOIN cliente cli ON cli.id = lm.id_cliente'
            : '';

        $sql = '
        SELECT
            lm.id,
            lm.id_recepcion_unidad,
            lm.id_empresa,
            emp_tit.razon_social AS empresa_nombre,
            lm.id_proveedor_minero,
            '.$selectCliente.'
            p.razon_social AS proveedor_nombre,
            p.telefono AS proveedor_telefono,
            COALESCE(prp.id_proveedor_minero, lm.id_proveedor_minero) AS id_proveedor_minero_recepcion,
            pr.razon_social AS proveedor_nombre_recepcion,
            lm.id_empleado_registro,
            CONCAT(emp.nombre, " ", emp.apellido) AS empleado_registro_nombre,
            ge.id_punto_origen,
            pg.direccion AS punto_origen_direccion,
            lm.correlativo,
            lm.numero_correlativo,
            ge.numero_contacto,
            lm.tipo_producto,
            lm.tipo_mineral,
            lm.observaciones,
            lm.fecha_muestreo,
            lm.esta_validado,
            lm.fecha_hora_validacion,
            lm.esta_valorizado,
            lm.log_cambios,
            lm.evidencias,
            lm.peso_inicial,
            lm.fecha_hora_peso_inicial,
            lm.peso_final,
            lm.fecha_hora_peso_final,
            lm.peso_neto,
            lm.peso_actual,
            lm.tiene_particion,
            lm.particionado_desde_balanza,
            lm.particion_finalizada,
            lm.id_empleado_fin_particion,
            lm.fecha_hora_fin_particion,
            lm.estado,
            ru.id_vehiculo,
            v_lote.placa AS vehiculo_placa,
            NULL AS vehiculo_serie,
            ru.id_empresa_transporte,
            et_lote.razon_social AS empresa_transporte_razon_social,
            ru.id_tipo_vehiculo,
            tv_lote.nombre AS tipo_vehiculo_nombre,
            ru.id_conductor,
            CONCAT(c_lote.nombre, " ", c_lote.apellido) AS conductor_nombre_completo,
            c_lote.dni AS conductor_dni,
            c_lote.numero_licencia AS conductor_licencia,
            lm.created_at
        FROM
            lote_mineral lm
        LEFT JOIN recepcion_unidad ru ON ru.id = lm.id_recepcion_unidad
        '.self::join_proveedor_principal('ru').'
        INNER JOIN empleado emp ON emp.id = lm.id_empleado_registro
        LEFT JOIN empresa emp_tit ON emp_tit.id = lm.id_empresa
        LEFT JOIN proveedor p ON p.id = lm.id_proveedor_minero
        '.$joinCliente.'
        LEFT JOIN proveedor pr ON pr.id = COALESCE(prp.id_proveedor_minero, lm.id_proveedor_minero)
        '.self::join_guia_entrada_lote('lm.id_recepcion_unidad', 'lm.id_proveedor_minero', 'ge').'
        LEFT JOIN punto_guia pg ON pg.id = ge.id_punto_origen
        LEFT JOIN vehiculo v_lote ON v_lote.id = ru.id_vehiculo
        LEFT JOIN empresa_transporte et_lote ON et_lote.id = ru.id_empresa_transporte
        LEFT JOIN tipo_vehiculo tv_lote ON tv_lote.id = ru.id_tipo_vehiculo
        LEFT JOIN conductor c_lote ON c_lote.id = ru.id_conductor
        WHERE 1 = 1
        ';

        $params = [];

        if ($id !== null) {
            $sql .= ' AND lm.id = ? LIMIT 1';
            $params[] = $id;

            $item = DB::selectOne($sql, $params);
            if (! $item) {
                return null;
            }

            $ruId = $item->id_recepcion_unidad !== null ? (int) $item->id_recepcion_unidad : null;
            $proveedores = $ruId !== null
                ? ($proveedoresPorRecepcion[$ruId] ?? RecepcionUnidadesData::get_proveedores_recepcion($ruId))
                : [];
            self::normalizar_lote($item, $proveedores);

            return (array) $item;
        }

        if ($recepcionUnidadIds !== null) {
            $ids = array_values(array_map('intval', $recepcionUnidadIds));
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $sql .= ' AND lm.id_recepcion_unidad IN ('.$placeholders.')';
            $params = $ids;
        }

        $sql .= ' AND (lm.estado IS NULL OR lm.estado != "Eliminado")';
        $sql .= ' ORDER BY lm.id_recepcion_unidad ASC, lm.correlativo ASC';

        $rows = DB::select($sql, $params);
        foreach ($rows as $item) {
            $ruId = $item->id_recepcion_unidad !== null ? (int) $item->id_recepcion_unidad : null;
            $proveedores = $ruId !== null ? ($proveedoresPorRecepcion[$ruId] ?? []) : [];
            self::normalizar_lote($item, $proveedores);
        }

        return $rows;
    }

    /**
     * Obtener los lotes de mineral asociados a una recepción de unidad
     *
     * @param  array<int, array{id_proveedor: int, razon_social: string, ruc: ?string}>|null  $proveedores
     *                                                                                                      Proveedores de la carga de la unidad (para sugerir en el pesaje).
     * @return array<int, object>
     */
    public static function get_lotes_by_recepcion(int $recepcionUnidadId, ?array $proveedores = null): array
    {
        $proveedoresLista = $proveedores ?? RecepcionUnidadesData::get_proveedores_recepcion($recepcionUnidadId);

        /** @var array<int, object> $rows */
        $rows = self::get_lotes(
            recepcionUnidadIds: [$recepcionUnidadId],
            proveedoresPorRecepcion: [$recepcionUnidadId => $proveedoresLista],
        ) ?? [];

        return $rows;
    }

    /**
     * Obtener lotes de múltiples recepciones en una sola consulta (evita N+1).
     *
     * @param  array<int, int>  $recepcionUnidadIds
     * @param  array<int, array<int, mixed>>  $proveedoresPorRecepcion
     * @return array<int, array<int, object>>
     */
    public static function get_lotes_by_recepciones(array $recepcionUnidadIds, array $proveedoresPorRecepcion = []): array
    {
        $out = [];
        if (empty($recepcionUnidadIds)) {
            return $out;
        }

        /** @var array<int, object> $rows */
        $rows = self::get_lotes(
            recepcionUnidadIds: $recepcionUnidadIds,
            proveedoresPorRecepcion: $proveedoresPorRecepcion,
        ) ?? [];

        foreach ($rows as $item) {
            $ruId = (int) $item->id_recepcion_unidad;
            $out[$ruId][] = $item;
        }

        return $out;
    }

    /**
     * Obtener un lote específico por su ID
     *
     * @return array<string, mixed>|null
     */
    public static function get_lote_by_id(int $id): ?array
    {
        return self::get_lotes(id: $id);
    }

    /**
     * Obtener una recepción de unidad específica por su ID con sus lotes
     */
    public static function get_recepcion_by_id_with_lotes(int $id)
    {
        $sql = '
        SELECT
            ru.id,
            ru.id_empleado_recepcion AS id_empleado_registro,
            CONCAT(emp_reg.nombre, " ", emp_reg.apellido) AS empleado_registro_nombre,
            ru.id_vehiculo,
            v.placa AS vehiculo_placa,
            NULL AS vehiculo_serie,
            ru.id_empresa_transporte,
            et.razon_social AS empresa_transporte_razon_social,
            ru.id_tipo_vehiculo,
            tv.nombre AS tipo_vehiculo_nombre,
            ru.id_conductor,
            CONCAT(c.nombre, " ", c.apellido) AS conductor_nombre_completo,
            c.dni AS conductor_dni,
            ru.tipo_ingreso,
            ru.id_vehiculo_carreta,
            vc.placa AS vehiculo_carreta_placa,
            ru.fecha_hora_ingreso,
            ru.fecha_hora_salida,
            ru.fecha_hora_inicio_pesaje,
            ru.fecha_hora_final_pesaje,
            ru.evidencias,
            ru.observacion,
            ru.estado,
            ru.estado_salida,
            ru.estado_pesaje,
            ru.id_sucursal AS id_sucursal,
            ru.id_despacho AS id_despacho,
            ru.fecha_llegada_cliente,
            ru.estado_despacho,
            dsp.correlativo AS despacho_correlativo,
            cli_dsp.razon_social AS despacho_cliente_nombre,
            pg_dsp.direccion AS despacho_destino_direccion,
            ru.es_recepcion_ficticia,
            ru.es_programacion,
            prp.id_proveedor_minero AS id_proveedor_minero,
            ru.id_ticket_recepcion_unidades,
            tru.correlativo AS ticket_correlativo
        FROM
            recepcion_unidad ru
        '.self::join_proveedor_principal('ru').'
        LEFT JOIN despacho dsp ON dsp.id = ru.id_despacho
        LEFT JOIN cliente cli_dsp ON cli_dsp.id = dsp.id_cliente
        LEFT JOIN punto_guia pg_dsp ON pg_dsp.id = dsp.id_punto_destino
        LEFT JOIN empleado emp_reg ON emp_reg.id = ru.id_empleado_recepcion
        LEFT JOIN vehiculo v ON v.id = ru.id_vehiculo
        LEFT JOIN vehiculo vc ON vc.id = ru.id_vehiculo_carreta
        LEFT JOIN empresa_transporte et ON et.id = ru.id_empresa_transporte
        LEFT JOIN tipo_vehiculo tv ON tv.id = ru.id_tipo_vehiculo
        LEFT JOIN conductor c ON c.id = ru.id_conductor
        LEFT JOIN ticket_recepcion_unidades tru ON tru.id = ru.id_ticket_recepcion_unidades
        WHERE ru.id = :id
        LIMIT 1
        ';

        $item = DB::selectOne($sql, ['id' => $id]);

        if ($item) {
            if (isset($item->evidencias)) {
                $item->evidencias = json_decode($item->evidencias, true) ?? [];
            }
            $proveedores = RecepcionUnidadesData::get_proveedores_recepcion($id);
            $clientes = RecepcionUnidadesData::get_clientes_recepcion($id);
            $guias = RecepcionUnidadesData::get_guias($id, 'Entrada');
            self::hidratar_contrato_guias($item, $guias, $proveedores, $clientes);
            $item->id_despacho = isset($item->id_despacho) && $item->id_despacho !== null
                ? (int) $item->id_despacho
                : null;
            $item->lotes = self::get_lotes_by_recepcion($id, $proveedores);
            if (($item->tipo_ingreso ?? null) === 'Despacho de Mineral') {
                $item->distribucion_detalles = self::get_distribucion_detalles_by_recepcion($id);
            } else {
                $item->distribucion_detalles = [];
            }

            return (array) $item;
        }

        return null;
    }

    /**
     * Obtener el resumen de balanza con UNION ALL de:
     *   - Bloque A: lote_mineral pesados en recepciones (Recepción de Mineral).
     *   - Bloque B: distribucion_detalle pesadas en despachos (Despacho de Mineral).
     *
     * El campo `tipo_pesaje` (`LOTE_RECEPCION` | `DISTRIBUCION_DETALLE`) discrimina la fila.
     * El campo `origen_tipo` (`LOTE` | `BLENDING`) sólo aplica a Bloque B e indica de qué se
     * generó el despacho_detalle (id_lote_mineral vs id_blending).
     */
    public static function get_resumen_balanza(array $filters): array
    {
        $estadoPesado = EstadoPesaje::Pesado->value;
        $idSucursal = (int) $filters['id_sucursal'];
        $hasIdCliente = Schema::hasColumn('lote_mineral', 'id_cliente');
        $cliIdSelectA = $hasIdCliente ? 'lm.id_cliente' : 'NULL';
        $cliNomSelectA = $hasIdCliente ? 'cli_a.razon_social' : 'NULL';
        $cliJoinA = $hasIdCliente ? 'LEFT JOIN cliente cli_a ON cli_a.id = lm.id_cliente' : '';
        $cliIdSelectC = $hasIdCliente ? 'lm.id_cliente' : 'NULL';
        $cliNomSelectC = $hasIdCliente ? 'cli_c.razon_social' : 'NULL';
        $cliJoinC = $hasIdCliente ? 'LEFT JOIN cliente cli_c ON cli_c.id = lm.id_cliente' : '';

        // ────────────────────────────────────────────────────────────────────
        // Bloque A: LOTE_RECEPCION (lote_mineral pesados al recibir mineral)
        // ────────────────────────────────────────────────────────────────────
        $sqlA = "
        SELECT
            'LOTE_RECEPCION'                            AS tipo_pesaje,
            'LOTE'                                     AS origen_tipo,
            NULL                                       AS id_distribucion_detalle,
            NULL                                       AS id_distribucion,
            NULL                                       AS id_despacho,
            NULL                                       AS id_despacho_detalle,
            NULL                                       AS despacho_correlativo,
            NULL                                       AS numero_particion,
            NULL                                       AS origen_correlativo,
            NULL                                       AS id_lote_origen,
            NULL                                       AS id_blending_origen,
            CONCAT('L-', lm.id)                         AS id_row,

            lm.id                                      AS id_lote,
            lm.particionado_desde_balanza,
            lm.particion_finalizada,
            lm.correlativo                             AS lote_correlativo,
            lm.numero_correlativo                      AS lote_numero_correlativo,
            ge_a.numero_contacto                       AS lote_numero_contacto,
            lm.tipo_producto                           AS lote_tipo_producto,
            lm.tipo_mineral                            AS lote_tipo_mineral,
            lm.evidencias                              AS lote_evidencias,
            lm.log_cambios                             AS lote_log_cambios,
            lm.created_at                              AS lote_fecha_creacion,
            lm.peso_inicial,
            lm.fecha_hora_peso_inicial,
                        lm.peso_final,
            lm.fecha_hora_peso_final,
            lm.peso_neto                               AS peso_neto,
            -- Aliases canónicos: para RECEPCIÓN el camión llega cargado (BRUTO = inicial)
            -- y retorna vacío (TARA = final).
            lm.peso_inicial                            AS peso_bruto,
            lm.fecha_hora_peso_inicial                 AS fecha_hora_peso_bruto,
            lm.peso_final                              AS peso_tara,
            lm.fecha_hora_peso_final                   AS fecha_hora_peso_tara,
            tb_a.id                                    AS id_ticket_balanza,
            tb_a.correlativo                           AS ticket_correlativo,
            COALESCE(lm.fecha_hora_fin_particion, lm.created_at) AS fecha_pesaje,

            COALESCE(ru.tipo_ingreso, 'Recepción de Mineral') AS tipo_ingreso,
            ru.id                                      AS id_recepcion_unidad,
            ru.fecha_hora_ingreso,
            ru.fecha_hora_inicio_pesaje,
            ru.fecha_hora_salida,
            ru.id_vehiculo_carreta,
            vc.placa                                   AS vehiculo_carreta_placa,
            ru.estado_pesaje,

            ru.id_vehiculo,
            v.placa                                    AS vehiculo_placa,

            ru.id_empresa_transporte,
            et.razon_social                            AS empresa_transporte_razon_social,

            ru.id_tipo_vehiculo,
            tv.nombre                                  AS tipo_vehiculo_nombre,

            p.id                                       AS id_proveedor,
            p.razon_social                             AS proveedor_razon_social,

            COALESCE(prp.id_proveedor_minero, lm.id_proveedor_minero) AS id_proveedor_minero_recepcion,
            pr.razon_social                            AS proveedor_nombre_recepcion,

            {$cliIdSelectA}                            AS id_cliente,
            {$cliNomSelectA}                           AS cliente_razon_social,

            lm.id_empresa                              AS id_empresa,
            emp_a.razon_social                         AS empresa_razon_social,

            pg.id                                      AS id_punto_origen,
            pg.direccion                               AS punto_origen_direccion,

            ru.id_conductor,
            CONCAT(c.nombre, ' ', c.apellido)          AS conductor_nombre_completo,
            c.dni                                      AS conductor_dni,
            c.numero_licencia                          AS conductor_licencia,

            CONCAT(emp_reg.nombre, ' ', emp_reg.apellido) AS empleado_registro_nombre,

            lm.observaciones                           AS observaciones,
            NULL                                       AS observacion_peso_inicial,
            NULL                                       AS observacion_peso_final,
            -- Campos exclusive de filas PARTICION (bloque C).
            NULL                                       AS id_particion,
            NULL                                       AS particion_letra,
            NULL                                       AS particion_correlativo,
            NULL                                       AS particion_evidencias,
            CAST(NULL AS DECIMAL(20,4))                AS lote_peso_neto_total,
            CAST(NULL AS SIGNED)                       AS particiones_total
        FROM lote_mineral lm
        -- LEFT JOIN porque el lote padre particionado tiene id_recepcion_unidad = NULL.
        LEFT JOIN recepcion_unidad ru ON ru.id = lm.id_recepcion_unidad
        ".self::join_proveedor_principal('ru')."
        LEFT JOIN vehiculo v          ON v.id = ru.id_vehiculo
        LEFT JOIN vehiculo vc         ON vc.id = ru.id_vehiculo_carreta
        LEFT JOIN empresa_transporte et ON et.id = ru.id_empresa_transporte
        LEFT JOIN tipo_vehiculo tv    ON tv.id = ru.id_tipo_vehiculo
        LEFT JOIN proveedor p        ON p.id = lm.id_proveedor_minero
        LEFT JOIN proveedor pr       ON pr.id = COALESCE(prp.id_proveedor_minero, lm.id_proveedor_minero)
        {$cliJoinA}
        LEFT JOIN empresa emp_a      ON emp_a.id = lm.id_empresa
        ".self::join_guia_entrada_lote('lm.id_recepcion_unidad', 'lm.id_proveedor_minero', 'ge_a')."
        LEFT JOIN punto_guia pg      ON pg.id = ge_a.id_punto_origen
        LEFT JOIN conductor c        ON c.id = ru.id_conductor
        LEFT JOIN empleado emp_reg   ON emp_reg.id = ru.id_empleado_recepcion
        ".TicketBalanzaData::join_activo_lote('lm.id', 'tb_a')."
        WHERE lm.id_recepcion_unidad IS NOT NULL
          AND ru.id_sucursal = :id_sucursal_a
          AND ru.estado_pesaje = :estado_pesaje_a
          AND (ru.es_recepcion_ficticia = 0 OR ru.es_recepcion_ficticia IS NULL)
          AND ru.tipo_ingreso IN ('Recepción de Mineral', 'Otros Servicios')
          AND (lm.estado IS NULL OR lm.estado != 'Eliminado')
          AND lm.peso_final IS NOT NULL
          AND lm.peso_neto > 0
          -- Solo se listan lotes SIN particiones activas cuya unidad esté Pesado.
          -- Los lotes particionados (de balanza o documentarios) se listan por
          -- cada partición activa en el Bloque C.
          AND (lm.tiene_particion = 0 OR lm.tiene_particion IS NULL)
          AND NOT EXISTS (
              SELECT 1
              FROM particion_lote_mineral p_ex
              WHERE p_ex.id_lote_mineral = lm.id
                AND p_ex.estado = 'Activo'
          )
        ";

        $paramsA = [
            'id_sucursal_a' => $idSucursal,
            'estado_pesaje_a' => $estadoPesado,
        ];

        if (! empty($filters['fecha_inicio'])) {
            $sqlA .= ' AND DATE(lm.created_at) >= :fecha_inicio_a';
            $paramsA['fecha_inicio_a'] = $filters['fecha_inicio'];
        }
        if (! empty($filters['fecha_fin'])) {
            $sqlA .= ' AND DATE(lm.created_at) <= :fecha_fin_a';
            $paramsA['fecha_fin_a'] = $filters['fecha_fin'];
        }
        if (! empty($filters['tipo_ingreso'])) {
            $sqlA .= ' AND ru.tipo_ingreso = :tipo_ingreso_a';
            $paramsA['tipo_ingreso_a'] = $filters['tipo_ingreso'];
        }
        if (! empty($filters['placa'])) {
            $sqlA .= ' AND v.placa = :placa_a';
            $paramsA['placa_a'] = $filters['placa'];
        }
        if (! empty($filters['lote_correlativo'])) {
            $sqlA .= ' AND lm.correlativo LIKE :lote_correlativo_a';
            $paramsA['lote_correlativo_a'] = '%'.$filters['lote_correlativo'].'%';
        }
        if (! empty($filters['id_empresa_transporte'])) {
            $sqlA .= ' AND ru.id_empresa_transporte = :id_empresa_transporte_a';
            $paramsA['id_empresa_transporte_a'] = (int) $filters['id_empresa_transporte'];
        }

        // ────────────────────────────────────────────────────────────────────
        // Bloque B: DISTRIBUCION_DETALLE (despachos ya pesados)
        //   origen_tipo = 'LOTE' cuando dd.id_lote_mineral IS NOT NULL
        //   origen_tipo = 'BLENDING' cuando dd.id_blending IS NOT NULL
        // ────────────────────────────────────────────────────────────────────
        $sqlB = "
        SELECT
            'DISTRIBUCION_DETALLE'                     AS tipo_pesaje,
            CASE WHEN dd.id_lote_mineral IS NOT NULL THEN 'LOTE' ELSE 'BLENDING' END AS origen_tipo,
            ddt.id                                     AS id_distribucion_detalle,
            NULL                                       AS id_distribucion,
            ds.id                                      AS id_despacho,
            dd.id                                      AS id_despacho_detalle,
            ds.correlativo                             AS despacho_correlativo,
            ddt.numero_particion,
            COALESCE(lm_origen.correlativo, b_origen.correlativo) AS origen_correlativo,
            dd.id_lote_mineral                         AS id_lote_origen,
            dd.id_blending                             AS id_blending_origen,
            CONCAT('D-', ddt.id)                       AS id_row,

            NULL                                       AS id_lote,
            0                                          AS particionado_desde_balanza,
            0                                          AS particion_finalizada,
            NULL                                       AS lote_correlativo,
            NULL                                       AS lote_numero_correlativo,
            NULL                                       AS lote_numero_contacto,
            NULL                                       AS lote_tipo_producto,
            NULL                                       AS lote_tipo_mineral,
            NULL                                       AS lote_evidencias,
            NULL                                       AS lote_log_cambios,
            ds.created_at                              AS lote_fecha_creacion,
            -- Aliases LOTE-style: el modal de edición los consume (peso_inicial/final).
            ddt.peso_tara                              AS peso_inicial,
            ddt.fecha_hora_peso_tara                   AS fecha_hora_peso_inicial,
            ddt.peso_bruto                             AS peso_final,
            ddt.fecha_hora_peso_bruto                  AS fecha_hora_peso_final,
            ddt.peso_neto,
            -- Aliases canónicos (orden debe coincidir con Bloque A: peso_bruto antes de peso_tara)
            ddt.peso_bruto                             AS peso_bruto,
            ddt.fecha_hora_peso_bruto                  AS fecha_hora_peso_bruto,
            ddt.peso_tara                              AS peso_tara,
            ddt.fecha_hora_peso_tara                   AS fecha_hora_peso_tara,
            tb_b.id                                    AS id_ticket_balanza,
            tb_b.correlativo                           AS ticket_correlativo,
            COALESCE(ddt.fecha_hora_peso_bruto, ddt.fecha_hora_peso_tara, ds.created_at) AS fecha_pesaje,

            ru.tipo_ingreso,
            ru.id                                      AS id_recepcion_unidad,
            ru.fecha_hora_ingreso,
            ru.fecha_hora_inicio_pesaje,
            ru.fecha_hora_salida,
            ru.id_vehiculo_carreta,
            vc.placa                                   AS vehiculo_carreta_placa,
            ru.estado_pesaje,

            ru.id_vehiculo,
            v.placa                                    AS vehiculo_placa,

            ru.id_empresa_transporte,
            et.razon_social                            AS empresa_transporte_razon_social,

            ru.id_tipo_vehiculo,
            tv.nombre                                  AS tipo_vehiculo_nombre,

            p_origen.id                                AS id_proveedor,
            p_origen.razon_social                      AS proveedor_razon_social,

            COALESCE(prp.id_proveedor_minero, lm_origen.id_proveedor_minero) AS id_proveedor_minero_recepcion,
            pr.razon_social                            AS proveedor_nombre_recepcion,

            ds.id_cliente                              AS id_cliente,
            cli_b.razon_social                         AS cliente_razon_social,

            ds.id_empresa                              AS id_empresa,
            emp_b.razon_social                         AS empresa_razon_social,

            pg_origen.id                               AS id_punto_origen,
            pg_origen.direccion                        AS punto_origen_direccion,

            ru.id_conductor,
            CONCAT(c.nombre, ' ', c.apellido)          AS conductor_nombre_completo,
            c.dni                                      AS conductor_dni,
            c.numero_licencia                          AS conductor_licencia,

            CONCAT(emp_reg.nombre, ' ', emp_reg.apellido) AS empleado_registro_nombre,

            ddt.observaciones                          AS observaciones,
            NULL                                       AS observacion_peso_inicial,
            NULL                                       AS observacion_peso_final,
            -- Campos exclusive de filas PARTICION (bloque C).
            NULL                                       AS id_particion,
            NULL                                       AS particion_letra,
            NULL                                       AS particion_correlativo,
            NULL                                       AS particion_evidencias,
            CAST(NULL AS DECIMAL(20,4))                AS lote_peso_neto_total,
            CAST(NULL AS SIGNED)                       AS particiones_total
        FROM distribucion_detalle ddt
        INNER JOIN recepcion_unidad ru       ON ru.id = ddt.id_recepcion_unidad
        INNER JOIN despacho_detalle dd       ON dd.id = ddt.id_despacho_detalle
        INNER JOIN despacho ds               ON ds.id = dd.id_despacho
        ".self::join_proveedor_principal('ru')."
        LEFT JOIN vehiculo v                 ON v.id = ru.id_vehiculo
        LEFT JOIN vehiculo vc                ON vc.id = ru.id_vehiculo_carreta
        LEFT JOIN empresa_transporte et      ON et.id = ru.id_empresa_transporte
        LEFT JOIN tipo_vehiculo tv           ON tv.id = ru.id_tipo_vehiculo
        LEFT JOIN lote_mineral lm_origen     ON lm_origen.id = dd.id_lote_mineral
        LEFT JOIN blending b_origen          ON b_origen.id = dd.id_blending
        LEFT JOIN proveedor p_origen         ON p_origen.id = lm_origen.id_proveedor_minero
        LEFT JOIN proveedor pr               ON pr.id = COALESCE(prp.id_proveedor_minero, lm_origen.id_proveedor_minero)
        LEFT JOIN cliente cli_b              ON cli_b.id = ds.id_cliente
        LEFT JOIN empresa emp_b              ON emp_b.id = ds.id_empresa
        ".self::join_guia_entrada_lote('lm_origen.id_recepcion_unidad', 'lm_origen.id_proveedor_minero', 'ge_b')."
        LEFT JOIN punto_guia pg_origen       ON pg_origen.id = ge_b.id_punto_origen
        LEFT JOIN conductor c                ON c.id = ru.id_conductor
        LEFT JOIN empleado emp_reg           ON emp_reg.id = ru.id_empleado_recepcion
        ".TicketBalanzaData::join_activo_distribucion_detalle('ddt.id', 'tb_b')."
        WHERE ru.id_sucursal = :id_sucursal_b
          AND ru.estado_pesaje = :estado_pesaje_b
          AND (ru.es_recepcion_ficticia = 0 OR ru.es_recepcion_ficticia IS NULL)
          AND ru.tipo_ingreso = 'Despacho de Mineral'
          AND ddt.peso_tara_confirmado = 1
          AND ddt.peso_bruto_confirmado = 1
          AND ddt.peso_neto IS NOT NULL
          AND ddt.peso_neto > 0
          AND ds.es_anulado = 0
        ";

        $paramsB = [
            'id_sucursal_b' => $idSucursal,
            'estado_pesaje_b' => $estadoPesado,
        ];

        if (! empty($filters['fecha_inicio'])) {
            $sqlB .= ' AND DATE(COALESCE(ddt.fecha_hora_peso_bruto, ddt.fecha_hora_peso_tara, ds.created_at)) >= :fecha_inicio_b';
            $paramsB['fecha_inicio_b'] = $filters['fecha_inicio'];
        }
        if (! empty($filters['fecha_fin'])) {
            $sqlB .= ' AND DATE(COALESCE(ddt.fecha_hora_peso_bruto, ddt.fecha_hora_peso_tara, ds.created_at)) <= :fecha_fin_b';
            $paramsB['fecha_fin_b'] = $filters['fecha_fin'];
        }
        if (! empty($filters['tipo_ingreso']) && $filters['tipo_ingreso'] !== 'Despacho de Mineral') {
            $sqlB .= ' AND 1=0'; // filtro excluye este bloque
        }
        if (! empty($filters['placa'])) {
            $sqlB .= ' AND v.placa = :placa_b';
            $paramsB['placa_b'] = $filters['placa'];
        }
        if (! empty($filters['lote_correlativo'])) {
            // Aplica a la columna de origen del despacho_detalle (sea lote o blending).
            $sqlB .= ' AND (lm_origen.correlativo LIKE :lote_correlativo_b1 OR b_origen.correlativo LIKE :lote_correlativo_b2)';
            $paramsB['lote_correlativo_b1'] = '%'.$filters['lote_correlativo'].'%';
            $paramsB['lote_correlativo_b2'] = '%'.$filters['lote_correlativo'].'%';
        }
        if (! empty($filters['id_empresa_transporte'])) {
            $sqlB .= ' AND ru.id_empresa_transporte = :id_empresa_transporte_b';
            $paramsB['id_empresa_transporte_b'] = (int) $filters['id_empresa_transporte'];
        }

        // ────────────────────────────────────────────────────────────────────
        // Bloque C: PARTICION (lote padre particionado desde balanza).
        //   Cada partición es una fila propia del resumen: tiene su unidad real
        //   (vehículo, conductor, transporte), su ticket y sus pesos. Los datos
        //   no-peso (proveedor, zona, producto, mineral, condición) se heredan
        //   del lote padre.
        // ────────────────────────────────────────────────────────────────────
        $sqlC = "
        SELECT
            'PARTICION'                                   AS tipo_pesaje,
            'LOTE'                                        AS origen_tipo,
            NULL                                          AS id_distribucion_detalle,
            NULL                                          AS id_distribucion,
            NULL                                          AS id_despacho,
            NULL                                          AS id_despacho_detalle,
            NULL                                          AS despacho_correlativo,
            NULL                                          AS numero_particion,
            NULL                                          AS origen_correlativo,
            NULL                                          AS id_lote_origen,
            NULL                                          AS id_blending_origen,
            CONCAT('P-', p.id)                            AS id_row,

            lm.id                                         AS id_lote,
            lm.particionado_desde_balanza,
            lm.particion_finalizada,
            lm.correlativo                                AS lote_correlativo,
            lm.numero_correlativo                         AS lote_numero_correlativo,
            ge_c.numero_contacto                          AS lote_numero_contacto,
            lm.tipo_producto                              AS lote_tipo_producto,
            lm.tipo_mineral                               AS lote_tipo_mineral,
            lm.evidencias                                 AS lote_evidencias,
            lm.log_cambios                                AS lote_log_cambios,
            lm.created_at                                 AS lote_fecha_creacion,

            p.peso_inicial,
            p.fecha_hora_peso_inicial,
            p.peso_final,
            p.fecha_hora_peso_final,
            p.peso_neto                                   AS peso_neto,

            p.peso_inicial                                AS peso_bruto,
            p.fecha_hora_peso_inicial                     AS fecha_hora_peso_bruto,
            p.peso_final                                  AS peso_tara,
            p.fecha_hora_peso_final                       AS fecha_hora_peso_tara,

            tb_c.id                                       AS id_ticket_balanza,
            tb_c.correlativo                              AS ticket_correlativo,
            COALESCE(p.fecha_hora_peso_inicial, p.fecha_hora_peso_final, lm.created_at) AS fecha_pesaje,

            ru.tipo_ingreso,
            ru.id                                         AS id_recepcion_unidad,
            ru.fecha_hora_ingreso,
            ru.fecha_hora_inicio_pesaje,
            ru.fecha_hora_salida,
            ru.id_vehiculo_carreta,
            vc.placa                                      AS vehiculo_carreta_placa,
            ru.estado_pesaje,

            ru.id_vehiculo,
            v.placa                                       AS vehiculo_placa,
            ru.id_empresa_transporte,
            et.razon_social                               AS empresa_transporte_razon_social,
            ru.id_tipo_vehiculo,
            tv.nombre                                     AS tipo_vehiculo_nombre,

            prov.id                                       AS id_proveedor,
            prov.razon_social                             AS proveedor_razon_social,
            COALESCE(prp.id_proveedor_minero, lm.id_proveedor_minero) AS id_proveedor_minero_recepcion,
            pr.razon_social                               AS proveedor_nombre_recepcion,
            {$cliIdSelectC}                               AS id_cliente,
            {$cliNomSelectC}                              AS cliente_razon_social,
            lm.id_empresa                                 AS id_empresa,
            emp_c.razon_social                            AS empresa_razon_social,
            pg.id                                         AS id_punto_origen,
            pg.direccion                                  AS punto_origen_direccion,
            ru.id_conductor,
            CONCAT(c.nombre, ' ', c.apellido)             AS conductor_nombre_completo,
            c.dni                                         AS conductor_dni,
            c.numero_licencia                             AS conductor_licencia,
            CONCAT(emp_reg.nombre, ' ', emp_reg.apellido) AS empleado_registro_nombre,

            lm.observaciones                              AS observaciones,
            NULL                                          AS observacion_peso_inicial,
            NULL                                          AS observacion_peso_final,

            p.id                                          AS id_particion,
            p.particion                                   AS particion_letra,
            p.correlativo                                 AS particion_correlativo,
            p.evidencias                                  AS particion_evidencias,
            lm.peso_neto                                  AS lote_peso_neto_total,
            (SELECT COUNT(*)
               FROM particion_lote_mineral pc
              WHERE pc.id_lote_mineral = lm.id
                AND pc.estado = 'Activo')                AS particiones_total
        FROM particion_lote_mineral p
        INNER JOIN lote_mineral lm  ON lm.id = p.id_lote_mineral
        INNER JOIN recepcion_unidad ru ON ru.id = p.id_recepcion_unidad
        ".self::join_proveedor_principal('ru')."
        LEFT JOIN vehiculo v          ON v.id = ru.id_vehiculo
        LEFT JOIN vehiculo vc         ON vc.id = ru.id_vehiculo_carreta
        LEFT JOIN empresa_transporte et ON et.id = ru.id_empresa_transporte
        LEFT JOIN tipo_vehiculo tv    ON tv.id = ru.id_tipo_vehiculo
        LEFT JOIN proveedor prov      ON prov.id = lm.id_proveedor_minero
        LEFT JOIN proveedor pr        ON pr.id = COALESCE(prp.id_proveedor_minero, lm.id_proveedor_minero)
        {$cliJoinC}
        LEFT JOIN empresa emp_c       ON emp_c.id = lm.id_empresa
        ".self::join_guia_entrada_lote('COALESCE(p.id_recepcion_unidad, lm.id_recepcion_unidad)', 'lm.id_proveedor_minero', 'ge_c')."
        LEFT JOIN punto_guia pg       ON pg.id = ge_c.id_punto_origen
        LEFT JOIN conductor c         ON c.id = ru.id_conductor
        LEFT JOIN empleado emp_reg    ON emp_reg.id = ru.id_empleado_recepcion
        ".TicketBalanzaData::join_activo_particion('p.id', 'tb_c')."
        WHERE p.estado = 'Activo'
          AND (lm.estado IS NULL OR lm.estado != 'Eliminado')
          AND p.peso_final IS NOT NULL
          AND p.peso_neto > 0
          AND ru.id_sucursal = :id_sucursal_c
          AND ru.estado_pesaje = :estado_pesaje_c
          AND ru.tipo_ingreso IN ('Recepción de Mineral', 'Otros Servicios')
        ";

        $paramsC = [
            'id_sucursal_c' => $idSucursal,
            'estado_pesaje_c' => $estadoPesado,
        ];

        if (! empty($filters['fecha_inicio'])) {
            $sqlC .= ' AND DATE(lm.created_at) >= :fecha_inicio_c';
            $paramsC['fecha_inicio_c'] = $filters['fecha_inicio'];
        }
        if (! empty($filters['fecha_fin'])) {
            $sqlC .= ' AND DATE(lm.created_at) <= :fecha_fin_c';
            $paramsC['fecha_fin_c'] = $filters['fecha_fin'];
        }
        if (! empty($filters['tipo_ingreso'])) {
            $sqlC .= ' AND ru.tipo_ingreso = :tipo_ingreso_c';
            $paramsC['tipo_ingreso_c'] = $filters['tipo_ingreso'];
        }
        if (! empty($filters['placa'])) {
            $sqlC .= ' AND v.placa = :placa_c';
            $paramsC['placa_c'] = $filters['placa'];
        }
        if (! empty($filters['lote_correlativo'])) {
            // El filtro es por el correlativo del LOTE PADRE (muestra todas sus
            // particiones) o por el correlativo propio de la partición.
            $sqlC .= ' AND (lm.correlativo LIKE :lote_correlativo_c OR p.correlativo LIKE :lote_correlativo_c2)';
            $paramsC['lote_correlativo_c'] = '%'.$filters['lote_correlativo'].'%';
            $paramsC['lote_correlativo_c2'] = '%'.$filters['lote_correlativo'].'%';
        }
        if (! empty($filters['id_empresa_transporte'])) {
            $sqlC .= ' AND ru.id_empresa_transporte = :id_empresa_transporte_c';
            $paramsC['id_empresa_transporte_c'] = (int) $filters['id_empresa_transporte'];
        }

        // Unificar params y SQL
        $sql = $sqlA."\n UNION ALL \n".$sqlB."\n UNION ALL \n".$sqlC."\n ORDER BY COALESCE(fecha_hora_inicio_pesaje, fecha_hora_ingreso) DESC, id_recepcion_unidad DESC, fecha_pesaje DESC";
        $params = array_merge($paramsA, $paramsB, $paramsC);

        $results = DB::select($sql, $params);

        // Cargar en bloque la valorización viva (Propuesta / Aprobado) de cada lote.
        // Un lote queda bloqueado si se valorizó directamente o si se valorizó
        // alguna de sus particiones (el COALESCE del query resuelve al padre).
        $idsLotes = [];
        foreach ($results as $item) {
            if ($item->tipo_pesaje !== 'DISTRIBUCION_DETALLE' && ! empty($item->id_lote)) {
                $idsLotes[(int) $item->id_lote] = true;
            }
        }
        $valorizacionesPorLote = self::get_valorizaciones_vivas_por_lotes(array_keys($idsLotes));

        foreach ($results as $item) {
            // JSON decode condicional
            if (isset($item->lote_evidencias) && is_string($item->lote_evidencias)) {
                $item->lote_evidencias = json_decode($item->lote_evidencias, true) ?? [];
            } else {
                $item->lote_evidencias = $item->lote_evidencias ?? null;
            }
            if (isset($item->particion_evidencias) && is_string($item->particion_evidencias)) {
                $item->particion_evidencias = json_decode($item->particion_evidencias, true) ?? [];
            } else {
                $item->particion_evidencias = $item->particion_evidencias ?? null;
            }
            if (isset($item->lote_log_cambios) && is_string($item->lote_log_cambios)) {
                $item->lote_log_cambios = json_decode($item->lote_log_cambios, true) ?? [];
            } else {
                $item->lote_log_cambios = $item->lote_log_cambios ?? null;
            }

            // Casteos numéricos
            $item->id_cliente = isset($item->id_cliente) && $item->id_cliente !== null ? (int) $item->id_cliente : null;
            $item->cliente_razon_social = isset($item->cliente_razon_social) && $item->cliente_razon_social !== null ? (string) $item->cliente_razon_social : null;
            $item->id_empresa = isset($item->id_empresa) && $item->id_empresa !== null ? (int) $item->id_empresa : null;
            $item->empresa_razon_social = isset($item->empresa_razon_social) && $item->empresa_razon_social !== null ? (string) $item->empresa_razon_social : null;
            $item->id_punto_origen = $item->id_punto_origen !== null ? (int) $item->id_punto_origen : null;
            $item->esta_validado = isset($item->esta_validado) ? (bool) $item->esta_validado : false;
            $item->esta_valorizado = isset($item->esta_valorizado) ? (bool) $item->esta_valorizado : false;
            $item->peso_inicial = $item->peso_inicial !== null ? (float) $item->peso_inicial : null;
            $item->peso_final = $item->peso_final !== null ? (float) $item->peso_final : null;
            $item->peso_neto = $item->peso_neto !== null ? (float) $item->peso_neto : null;
            $item->peso_tara = $item->peso_tara !== null ? (float) $item->peso_tara : null;
            $item->peso_bruto = $item->peso_bruto !== null ? (float) $item->peso_bruto : null;
            $item->lote_peso_neto_total = $item->lote_peso_neto_total !== null ? (float) $item->lote_peso_neto_total : null;
            $item->particiones_total = $item->particiones_total !== null ? (int) $item->particiones_total : null;
            $item->id_recepcion_unidad = (int) $item->id_recepcion_unidad;
            $item->id_ticket_balanza = $item->id_ticket_balanza !== null ? (int) $item->id_ticket_balanza : null;
            $item->ticket_correlativo = isset($item->ticket_correlativo) && $item->ticket_correlativo !== null ? (string) $item->ticket_correlativo : null;
            $item->id_despacho = $item->id_despacho !== null ? (int) $item->id_despacho : null;
            $item->id_despacho_detalle = $item->id_despacho_detalle !== null ? (int) $item->id_despacho_detalle : null;
            $item->id_distribucion = null;
            $item->id_punto_origen = $item->id_punto_origen !== null ? (int) $item->id_punto_origen : null;
            $item->id_distribucion_detalle = $item->id_distribucion_detalle !== null ? (int) $item->id_distribucion_detalle : null;
            $item->id_lote_origen = $item->id_lote_origen !== null ? (int) $item->id_lote_origen : null;
            $item->id_blending_origen = $item->id_blending_origen !== null ? (int) $item->id_blending_origen : null;
            $item->numero_particion = $item->numero_particion !== null ? (int) $item->numero_particion : null;
            $item->id_particion = $item->id_particion !== null ? (int) $item->id_particion : null;
            $item->particionado_desde_balanza = ! empty($item->particionado_desde_balanza);
            $item->particion_finalizada = ! empty($item->particion_finalizada);
            $item->valorizacion = $valorizacionesPorLote[(int) $item->id_lote] ?? null;
        }

        return $results;
    }

    /**
     * Valorización viva (Propuesta o Aprobado) que referencia directamente un
     * lote mineral en `valorizacion_compramineral_detalle.id_lote_mineral`.
     */
    public static function get_valorizacion_viva_por_lote(int $idLoteMineral): ?array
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
                'id_lote' => $idLoteMineral,
                'estado_propuesta' => EstadoValorizacionCompra::Propuesta->value,
                'estado_aprobado' => EstadoValorizacionCompra::Aprobado->value,
            ]
        );

        return $row ? self::map_valorizacion_viva($row) : null;
    }

    /**
     * Valorizaciones vivas (Propuesta o Aprobado) indexadas por lote mineral.
     * Si un lote tiene más de una, se conserva la más reciente.
     *
     * @param  int[]  $idsLotes
     * @return array<int, array{id: int, correlativo: string|null, estado: string, elemento_quimico: string|null}>
     */
    public static function get_valorizaciones_vivas_por_lotes(array $idsLotes): array
    {
        $idsLotes = array_values(array_unique(array_map('intval', $idsLotes)));
        if (empty($idsLotes)) {
            return [];
        }

        $placeholders = [];
        $params = [
            'estado_propuesta' => EstadoValorizacionCompra::Propuesta->value,
            'estado_aprobado' => EstadoValorizacionCompra::Aprobado->value,
        ];
        foreach ($idsLotes as $i => $idLote) {
            $key = 'id_lote_'.$i;
            $placeholders[] = ':'.$key;
            $params[$key] = $idLote;
        }

        $rows = DB::select(
            'SELECT vcd.id_lote_mineral AS id_lote,
                    vc.id, vc.correlativo, vc.estado, vcd.elemento_quimico
               FROM valorizacion_compramineral_detalle vcd
               INNER JOIN valorizacion_compra vc ON vc.id = vcd.id_valorizacion_compra
              WHERE vcd.id_lote_mineral IN ('.implode(', ', $placeholders).')
                AND vc.estado IN (:estado_propuesta, :estado_aprobado)
              ORDER BY vc.id DESC',
            $params
        );

        $porLote = [];
        foreach ($rows as $row) {
            $idLote = (int) $row->id_lote;
            if (isset($porLote[$idLote])) {
                continue; // ya se conservó la más reciente (ORDER BY vc.id DESC)
            }
            $porLote[$idLote] = self::map_valorizacion_viva($row);
        }

        return $porLote;
    }

    /**
     * Normaliza una fila de valorización viva al contrato devuelto al frontend.
     */
    private static function map_valorizacion_viva(object $row): array
    {
        return [
            'id' => (int) $row->id,
            'correlativo' => $row->correlativo !== null ? (string) $row->correlativo : null,
            'estado' => (string) $row->estado,
            'elemento_quimico' => $row->elemento_quimico !== null ? (string) $row->elemento_quimico : null,
        ];
    }

    /**
     * Obtener metadatos únicos para los filtros de la sucursal
     */
    public static function get_resumen_filtros(int $idSucursal): array
    {
        // 1. Obtener lotes de la sucursal
        $lotesSql = '
        SELECT DISTINCT lm.id, lm.correlativo
        FROM lote_mineral lm
        LEFT JOIN recepcion_unidad ru ON ru.id = lm.id_recepcion_unidad
        WHERE (
            -- Lote regular: tiene unidad y pertenece a la sucursal.
            (lm.id_recepcion_unidad IS NOT NULL
             AND ru.id_sucursal = :id_sucursal
             AND ru.estado_pesaje = "Pesado"
             AND (ru.es_recepcion_ficticia = 0 OR ru.es_recepcion_ficticia IS NULL))
            OR
            -- Lote padre particionado y finalizado: no tiene unidad directa,
            -- pero sus particiones hijas sí están en unidades de la sucursal.
            (lm.particionado_desde_balanza = 1
             AND lm.particion_finalizada = 1
             AND lm.id_recepcion_unidad IS NULL
             AND EXISTS (
                 SELECT 1
                 FROM particion_lote_mineral p
                 INNER JOIN recepcion_unidad ru2 ON ru2.id = p.id_recepcion_unidad
                 WHERE p.id_lote_mineral = lm.id
                   AND ru2.id_sucursal = :id_sucursal_2
                   AND ru2.estado_pesaje = "Pesado"
                   AND (ru2.es_recepcion_ficticia = 0 OR ru2.es_recepcion_ficticia IS NULL)
             ))
        )
          AND (lm.estado IS NULL OR lm.estado != "Eliminado")
        ORDER BY lm.correlativo DESC;
        ';
        $lotes = DB::select($lotesSql, [
            'id_sucursal' => $idSucursal,
            'id_sucursal_2' => $idSucursal,
        ]);

        // 2. Obtener vehículos de la sucursal (de la recepción de unidad)
        $vehiculosSql = '
        SELECT DISTINCT v.id, v.placa
        FROM vehiculo v
        INNER JOIN recepcion_unidad ru ON ru.id_vehiculo = v.id
        WHERE ru.id_sucursal = :id_sucursal
          AND ru.estado_pesaje = "Pesado"
          AND (ru.es_recepcion_ficticia = 0 OR ru.es_recepcion_ficticia IS NULL)
          AND ru.tipo_ingreso IN ("Recepción de Mineral", "Otros Servicios", "Despacho de Mineral")
        ORDER BY v.placa ASC;
        ';
        $vehiculos = DB::select($vehiculosSql, ['id_sucursal' => $idSucursal]);

        // 3. Obtener condiciones de ingreso de la sucursal
        $condicionesSql = '
        SELECT DISTINCT ru.tipo_ingreso
        FROM recepcion_unidad ru
        WHERE ru.id_sucursal = :id_sucursal
          AND ru.tipo_ingreso IS NOT NULL
          AND ru.tipo_ingreso != ""
        ORDER BY ru.tipo_ingreso ASC;
        ';
        $condiciones = DB::select($condicionesSql, ['id_sucursal' => $idSucursal]);

        return [
            'lotes' => $lotes,
            'vehiculos' => $vehiculos,
            'condiciones_ingreso' => array_column($condiciones, 'tipo_ingreso'),
        ];
    }

    /**
     * Obtener la información completa para el Ticket de Balanza en formato PDF
     */
    public static function get_ticket_balanza_info(int $loteId)
    {
        $sql = "
        SELECT
            lot.id AS id_lote,
            lot.correlativo AS correlativo,
            tb.id AS ticket_numero,
            tb.correlativo AS ticket_correlativo,
            tb.created_at AS fecha_impresion,

            CASE WHEN du.unidad_id IS NOT NULL THEN veh_unidad.placa ELSE vh.placa END AS placa,

            lot.tipo_producto,
            lot.tipo_mineral,

            gui.guia_remitente AS guia_remision,
            gui.peso_guia_remision AS peso_guia_remision,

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

            -- sucursal (Destino)
            sc.nombre AS nombre_sucursal,
            sc.direccion AS direccion_sucursal,
            dep_sc.nombre AS departamento_sucursal,
            prv_sc.nombre AS provincia_sucursal,
            dis_sc.nombre AS distrito_sucursal,

            -- ORIGEN: concesion de la guia; si la guia no trae, usar la del proveedor
            cns_origen.nombre          AS nombre_concesion,
            cns_origen.codigo_reinfo   AS codigo_reinfo_concesion,
            dep_cori.nombre            AS departamento_concesion,
            prv_cori.nombre            AS provincia_concesion,
            dis_cori.nombre            AS distrito_concesion,
            pg.direccion               AS punto_origen_direccion,
            dep_pg.nombre              AS departamento_punto_origen,
            prv_pg.nombre              AS provincia_punto_origen,
            dis_pg.nombre              AS distrito_punto_origen,

            -- observaciones
            COALESCE(ddt.observaciones, lot.observaciones) AS observaciones,
            NULL AS observacion_peso_inicial,
            NULL AS observacion_peso_final,

            -- pesos y sus fechas (priorizar distribucion_detalle si existe pesaje, sino caer al lote)
            COALESCE(ddt.peso_bruto, lot.peso_inicial) AS peso_bruto,
            COALESCE(ddt.fecha_hora_peso_bruto, lot.fecha_hora_peso_inicial) AS fecha_hora_peso_bruto,
            COALESCE(ddt.peso_tara, lot.peso_final) AS peso_tara,
            COALESCE(ddt.fecha_hora_peso_tara, lot.fecha_hora_peso_final) AS fecha_hora_peso_tara,
            COALESCE(ddt.peso_neto, lot.peso_neto) AS peso_neto,

            -- Datos de despacho (último despacho activo del lote)
            desp_info.despacho_correlativo AS despacho_correlativo,
            desp_info.cliente_nombre AS planta_destino_nombre,

            -- operador
            CONCAT(COALESCE(eml.apellido, ''), ' ', COALESCE(eml.nombre, '')) AS operador,
            eml.dni AS dni_operador,
            cr.nombre AS cargo_operador

        FROM lote_mineral lot
        ".TicketBalanzaData::join_activo_lote('lot.id', 'tb')."
        LEFT JOIN guia gui ON gui.id = COALESCE(
            (
                SELECT ltg2.id_guia
                FROM lote_guia ltg2
                INNER JOIN guia g_ltg ON g_ltg.id = ltg2.id_guia
                WHERE ltg2.id_lote_mineral = lot.id
                  AND (g_ltg.estado IS NULL OR g_ltg.estado != 'Eliminado')
                ORDER BY ltg2.id DESC
                LIMIT 1
            ),
            (
                SELECT g2.id
                FROM guia g2
                WHERE g2.id_recepcion_unidad = lot.id_recepcion_unidad
                  AND g2.momento = 'Entrada'
                  AND (g2.estado IS NULL OR g2.estado != 'Eliminado')
                  AND (
                      lot.id_proveedor_minero IS NULL
                      OR g2.id_proveedor_emisor = lot.id_proveedor_minero
                      OR g2.id_proveedor_emisor IS NULL
                  )
                ORDER BY
                    CASE
                        WHEN lot.id_proveedor_minero IS NOT NULL AND g2.id_proveedor_emisor = lot.id_proveedor_minero THEN 0
                        ELSE 1
                    END,
                    g2.id ASC
                LIMIT 1
            )
        )
        LEFT JOIN recepcion_unidad rec ON rec.id = lot.id_recepcion_unidad
        LEFT JOIN vehiculo vh ON vh.id = rec.id_vehiculo
        LEFT JOIN proveedor pr ON pr.id = COALESCE(gui.id_proveedor_emisor, lot.id_proveedor_minero)
        LEFT JOIN conductor cnd ON cnd.id = rec.id_conductor
        LEFT JOIN empresa_transporte emp ON emp.id = rec.id_empresa_transporte
        LEFT JOIN sucursal sc ON sc.id = rec.id_sucursal
        LEFT JOIN departamento dep_sc ON dep_sc.id = sc.id_departamento
        LEFT JOIN provincia prv_sc ON prv_sc.id = sc.id_provincia
        LEFT JOIN distrito dis_sc ON dis_sc.id = sc.id_distrito
        LEFT JOIN concesion cns_origen
            ON cns_origen.id = COALESCE(
                gui.id_concesion,
                (
                    SELECT cp2.id_concesion
                    FROM concesion_proveedor cp2
                    WHERE cp2.id_proveedor = pr.id
                    ORDER BY cp2.id ASC
                    LIMIT 1
                )
            )
        LEFT JOIN departamento dep_cori ON dep_cori.id = cns_origen.id_departamento
        LEFT JOIN provincia    prv_cori ON prv_cori.id = cns_origen.id_provincia
        LEFT JOIN distrito     dis_cori ON dis_cori.id = cns_origen.id_distrito
        LEFT JOIN punto_guia pg ON pg.id = gui.id_punto_origen
        LEFT JOIN departamento dep_pg ON dep_pg.id = pg.id_departamento
        LEFT JOIN provincia    prv_pg ON prv_pg.id = pg.id_provincia
        LEFT JOIN distrito     dis_pg ON dis_pg.id = pg.id_distrito
        -- Último pesaje con ticket del lote (de despacho si existe)
        LEFT JOIN (
            SELECT dd.id_lote_mineral, ddt.peso_tara, ddt.fecha_hora_peso_tara, ddt.peso_bruto, ddt.fecha_hora_peso_bruto, ddt.peso_neto, ddt.observaciones
            FROM distribucion_detalle ddt
            INNER JOIN despacho_detalle dd ON dd.id = ddt.id_despacho_detalle
            WHERE dd.id_lote_mineral = ? AND EXISTS (
                SELECT 1 FROM ticket_balanza tb_ddt
                WHERE tb_ddt.id_distribucion_detalle = ddt.id".TicketBalanzaData::condicion_activo('tb_ddt')."
            )
            ORDER BY ddt.id DESC
            LIMIT 1
        ) ddt ON ddt.id_lote_mineral = lot.id
        -- Último despacho activo del lote
        LEFT JOIN (
            SELECT
                dd.id_lote_mineral,
                d.correlativo AS despacho_correlativo,
                cli.razon_social AS cliente_nombre
            FROM distribucion_detalle ddt
            INNER JOIN despacho_detalle dd ON dd.id = ddt.id_despacho_detalle
            INNER JOIN despacho d ON d.id = dd.id_despacho
            LEFT JOIN cliente cli ON cli.id = d.id_cliente
            WHERE dd.id_lote_mineral = ?
            ORDER BY d.created_at DESC, ddt.id DESC
            LIMIT 1
        ) desp_info ON desp_info.id_lote_mineral = lot.id
        -- Unidad del despacho (cuando el pesaje fue vía distribucion_detalle)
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
            WHERE dd.id_lote_mineral = ?
              AND EXISTS (
                  SELECT 1 FROM ticket_balanza tb_du
                  WHERE tb_du.id_distribucion_detalle = ddt_unidad.id".TicketBalanzaData::condicion_activo('tb_du')."
              )
            ORDER BY ddt_unidad.id DESC
            LIMIT 1
        ) du ON du.id_lote_mineral = lot.id
        LEFT JOIN vehiculo veh_unidad ON veh_unidad.id = du.unidad_vehiculo_id
        LEFT JOIN empresa_transporte emp_unidad ON emp_unidad.id = du.unidad_emp_trans_id
        LEFT JOIN conductor cnd_unidad ON cnd_unidad.id = du.unidad_conductor_id
        LEFT JOIN empleado eml ON eml.id = lot.id_empleado_registro
        LEFT JOIN cargo cr ON cr.id = eml.id_cargo
        WHERE lot.id = ?
        LIMIT 1
        ";

        $item = DB::selectOne($sql, [$loteId, $loteId, $loteId, $loteId]);
        if ($item) {
            $item->peso_bruto = $item->peso_bruto !== null ? (float) $item->peso_bruto : null;
            $item->peso_tara = $item->peso_tara !== null ? (float) $item->peso_tara : null;
            $item->peso_neto = $item->peso_neto !== null ? (float) $item->peso_neto : null;
            $item->peso_guia_remision = isset($item->peso_guia_remision) && $item->peso_guia_remision !== null && (float) $item->peso_guia_remision > 0
                ? (float) $item->peso_guia_remision
                : null;
            $item->despacho_correlativo = $item->despacho_correlativo !== null ? (string) $item->despacho_correlativo : null;
            $item->planta_destino_nombre = $item->planta_destino_nombre !== null ? (string) $item->planta_destino_nombre : null;

            // Ticket de RECEPCIÓN: las guías salen de la guía de primer tramo
            // donde se registró el lote (o su partición).
            GuiasData::aplicar_guia_recepcion($item, $loteId);

            return (array) $item;
        }

        return null;
    }

    /**
     * Obtener la información completa para el Ticket de Balanza en formato PDF partiendo
     * de una `distribucion_detalle` (filas del Bloque B del Resumen de Balanza).
     *
     * Funciona tanto cuando el despacho_detalle proviene de un lote_mineral como de un
     * blending. El `correlativo` mostrado es el del origen (lote o blending).
     */
    public static function get_ticket_balanza_info_by_distribucion_detalle(int $idDistribucionDetalle)
    {
        $sql = "
        SELECT
            ddt.id AS id_distribucion_detalle,
            ddt.id_recepcion_unidad AS id_recepcion_unidad,

            COALESCE(lm.id, b.id)                    AS id_lote,
            COALESCE(lm.correlativo, b.correlativo)  AS correlativo,
            CASE WHEN lm.id IS NOT NULL THEN 'LOTE' ELSE 'BLENDING' END AS origen_tipo,

            tb.id AS ticket_numero,
            tb.correlativo AS ticket_correlativo,
            tb.created_at AS fecha_impresion,

            veh.placa AS placa,

            lm.tipo_producto,
            lm.tipo_mineral,

            gui.guia_remitente AS guia_remision,
            gui.peso_guia_remision AS peso_guia_remision,

            pr.ruc AS ruc_proveedor,
            pr.razon_social AS proveedor,

            CONCAT(COALESCE(cnd.apellido, ''), ' ', COALESCE(cnd.nombre, '')) AS conductor,
            cnd.numero_licencia AS licencia_conductor,

            emp.razon_social AS empresa_transporte,

            CASE WHEN gui.sin_guia_transportista = 1 OR gui.guia_transportista IS NULL OR gui.guia_transportista = '' THEN NULL ELSE gui.guia_transportista END AS guia_transporte,

            -- En DESPACHO: origen = dirección de la sucursal; destino = punto_guia del despacho.
            sc.nombre AS nombre_sucursal,
            sc.direccion AS direccion_sucursal,
            sc.direccion AS origen_direccion,
            dep_sc.nombre AS departamento_sucursal,
            prv_sc.nombre AS provincia_sucursal,
            dis_sc.nombre AS distrito_sucursal,

            pg_dest.direccion AS destino_direccion,
            dep_dest.nombre AS departamento_destino,
            prv_dest.nombre AS provincia_destino,
            dis_dest.nombre AS distrito_destino,

            cns_origen.nombre          AS nombre_concesion,
            cns_origen.codigo_reinfo   AS codigo_reinfo_concesion,
            dep_cori.nombre            AS departamento_concesion,
            prv_cori.nombre            AS provincia_concesion,
            dis_cori.nombre            AS distrito_concesion,
            pg_origen.direccion        AS punto_origen_direccion,

            ddt.observaciones AS observaciones,
            NULL AS observacion_peso_inicial,
            NULL AS observacion_peso_final,

            ddt.peso_bruto,
            ddt.fecha_hora_peso_bruto,
            ddt.peso_tara,
            ddt.fecha_hora_peso_tara,
            ddt.peso_neto,

            1 AS es_despacho,
            d.correlativo AS despacho_correlativo,
            cli.razon_social AS planta_destino_nombre,
            cli.razon_social AS cliente_nombre,
            cli.ruc AS cliente_ruc,

            CONCAT(COALESCE(eml.apellido, ''), ' ', COALESCE(eml.nombre, '')) AS operador,
            eml.dni AS dni_operador,
            cr.nombre AS cargo_operador,

            ddt.numero_particion

        FROM distribucion_detalle ddt
        ".TicketBalanzaData::join_activo_distribucion_detalle('ddt.id', 'tb')."
        INNER JOIN recepcion_unidad rec ON rec.id = ddt.id_recepcion_unidad
        INNER JOIN despacho_detalle dd ON dd.id = ddt.id_despacho_detalle
        INNER JOIN despacho d ON d.id = dd.id_despacho
        LEFT JOIN cliente cli ON cli.id = d.id_cliente
        LEFT JOIN punto_guia pg_dest ON pg_dest.id = d.id_punto_destino
        LEFT JOIN departamento dep_dest ON dep_dest.id = pg_dest.id_departamento
        LEFT JOIN provincia prv_dest ON prv_dest.id = pg_dest.id_provincia
        LEFT JOIN distrito dis_dest ON dis_dest.id = pg_dest.id_distrito
        LEFT JOIN lote_mineral lm ON lm.id = dd.id_lote_mineral
        LEFT JOIN blending b ON b.id = dd.id_blending
        LEFT JOIN lote_guia ltg ON ltg.id_lote_mineral = lm.id
        LEFT JOIN guia gui ON gui.id = ltg.id_guia
        LEFT JOIN vehiculo veh ON veh.id = rec.id_vehiculo
        LEFT JOIN proveedor pr ON pr.id = COALESCE(gui.id_proveedor_emisor, lm.id_proveedor_minero)
        LEFT JOIN conductor cnd ON cnd.id = rec.id_conductor
        LEFT JOIN empresa_transporte emp ON emp.id = rec.id_empresa_transporte
        LEFT JOIN sucursal sc ON sc.id = rec.id_sucursal
        LEFT JOIN departamento dep_sc ON dep_sc.id = sc.id_departamento
        LEFT JOIN provincia prv_sc ON prv_sc.id = sc.id_provincia
        LEFT JOIN distrito dis_sc ON dis_sc.id = sc.id_distrito
        LEFT JOIN concesion cns_origen ON cns_origen.id = COALESCE(
            gui.id_concesion,
            (
                SELECT cp2.id_concesion
                FROM concesion_proveedor cp2
                WHERE cp2.id_proveedor = pr.id
                ORDER BY cp2.id ASC
                LIMIT 1
            )
        )
        LEFT JOIN departamento dep_cori ON dep_cori.id = cns_origen.id_departamento
        LEFT JOIN provincia    prv_cori ON prv_cori.id = cns_origen.id_provincia
        LEFT JOIN distrito     dis_cori ON dis_cori.id = cns_origen.id_distrito
        LEFT JOIN punto_guia pg_origen ON pg_origen.id = gui.id_punto_origen
        LEFT JOIN empleado eml ON eml.id = rec.id_empleado_recepcion
        LEFT JOIN cargo cr ON cr.id = eml.id_cargo
        WHERE ddt.id = ? AND tb.id IS NOT NULL
        LIMIT 1
        ";

        $item = DB::selectOne($sql, [$idDistribucionDetalle]);
        if ($item) {
            $item->peso_bruto = $item->peso_bruto !== null ? (float) $item->peso_bruto : null;
            $item->peso_tara = $item->peso_tara !== null ? (float) $item->peso_tara : null;
            $item->peso_neto = $item->peso_neto !== null ? (float) $item->peso_neto : null;
            $item->peso_guia_remision = isset($item->peso_guia_remision) && $item->peso_guia_remision !== null && (float) $item->peso_guia_remision > 0
                ? (float) $item->peso_guia_remision
                : null;
            $item->es_despacho = true;
            $item->despacho_correlativo = $item->despacho_correlativo !== null ? (string) $item->despacho_correlativo : null;
            $item->planta_destino_nombre = $item->planta_destino_nombre !== null ? (string) $item->planta_destino_nombre : null;

            // Ticket de DESPACHO: la guía de salida asociada a la unidad de recepción.
            if ($item->id_lote !== null) {
                GuiasData::aplicar_guia_despacho(
                    $item,
                    (int) $item->id_lote,
                    (int) $item->id_recepcion_unidad
                );
            } else {
                $guiaSalida = GuiasData::get_guia_por_recepcion((int) $item->id_recepcion_unidad, 'Salida');
                $item->guia_remision = $guiaSalida['guia_remitente'] ?? null;
                $item->guia_transporte = ($guiaSalida && ! $guiaSalida['sin_guia_transportista'])
                    ? $guiaSalida['guia_transportista']
                    : null;
            }

            return (array) $item;
        }

        return null;
    }

    /**
     * Listar las particiones activas de un lote (incluye JOIN con ticket_balanza, recepcion_unidad
     * y lote_mineral padre para hidratar los campos no-peso que la UI necesita pre-cargar).
     *
     * @return array<int, object>
     */
    public static function get_particiones_by_lote(int $idLote): array
    {
        $hasIdCliente = Schema::hasColumn('lote_mineral', 'id_cliente');
        $selectCliente = $hasIdCliente
            ? "lm.id_cliente AS lote_id_cliente,\n            cli.razon_social AS lote_cliente_nombre,"
            : "NULL AS lote_id_cliente,\n            NULL AS lote_cliente_nombre,";
        $joinCliente = $hasIdCliente
            ? 'LEFT JOIN cliente cli ON cli.id = lm.id_cliente'
            : '';

        $sql = '
        SELECT
            p.id,
            p.id_lote_mineral,
            tb.id AS id_ticket_balanza,
            tb.correlativo AS ticket_correlativo,
            p.id_recepcion_unidad,
            ru.estado_pesaje AS recepcion_estado_pesaje,
            v.placa AS vehiculo_placa,
            p.correlativo,
            p.particion,
            p.peso_inicial,
            p.fecha_hora_peso_inicial,
            p.peso_final,
            p.fecha_hora_peso_final,
            p.peso_neto,
            p.estado,
            p.es_bloqueado,
            p.esta_validado,
            p.evidencias,
            -- Campos heredados del lote padre (para que el modal los muestre sin fetch extra)
            lm.id_proveedor_minero AS lote_id_proveedor_minero,
            pr.razon_social AS lote_proveedor_nombre,
            '.$selectCliente.'
            ge_p.id_punto_origen AS lote_id_punto_origen,
            pg.direccion AS lote_punto_origen_direccion,
            ge_p.numero_contacto AS lote_numero_contacto,
            lm.tipo_producto AS lote_tipo_producto,
            lm.tipo_mineral AS lote_tipo_mineral,
            lm.correlativo AS lote_correlativo,
            lm.observaciones AS lote_observaciones
        FROM particion_lote_mineral p
        '.TicketBalanzaData::join_activo_particion('p.id', 'tb').'
        LEFT JOIN recepcion_unidad ru ON ru.id = p.id_recepcion_unidad
        LEFT JOIN vehiculo v ON v.id = ru.id_vehiculo
        LEFT JOIN lote_mineral lm ON lm.id = p.id_lote_mineral
        LEFT JOIN proveedor pr ON pr.id = lm.id_proveedor_minero
        '.$joinCliente.'
        '.self::join_guia_entrada_lote('COALESCE(p.id_recepcion_unidad, lm.id_recepcion_unidad)', 'lm.id_proveedor_minero', 'ge_p').'
        LEFT JOIN punto_guia pg ON pg.id = ge_p.id_punto_origen
        WHERE p.id_lote_mineral = :id_lote
          AND p.estado = "Activo"
        ORDER BY p.particion ASC
        ';

        $rows = DB::select($sql, ['id_lote' => $idLote]);

        foreach ($rows as $r) {
            $r->id = (int) $r->id;
            $r->id_lote_mineral = (int) $r->id_lote_mineral;
            $r->id_ticket_balanza = $r->id_ticket_balanza !== null ? (int) $r->id_ticket_balanza : null;
            $r->id_recepcion_unidad = $r->id_recepcion_unidad !== null ? (int) $r->id_recepcion_unidad : null;
            $r->recepcion_estado_pesaje = $r->recepcion_estado_pesaje !== null ? (string) $r->recepcion_estado_pesaje : null;
            $r->vehiculo_placa = $r->vehiculo_placa !== null ? (string) $r->vehiculo_placa : null;
            $r->ticket_correlativo = $r->ticket_correlativo !== null ? (string) $r->ticket_correlativo : null;
            self::normalizar_pesos_sin_fecha($r);
            $r->es_bloqueado = (bool) $r->es_bloqueado;
            $r->esta_validado = (bool) $r->esta_validado;
            $r->evidencias = self::normalizar_evidencias_pesaje($r->evidencias ?? null);
            // Aplanar campos heredados del padre en el mismo objeto para que la UI los use directo.
            $r->id_proveedor_minero = $r->lote_id_proveedor_minero !== null ? (int) $r->lote_id_proveedor_minero : null;
            $r->proveedor_nombre = $r->lote_proveedor_nombre !== null ? (string) $r->lote_proveedor_nombre : null;
            $r->id_cliente = $r->lote_id_cliente !== null ? (int) $r->lote_id_cliente : null;
            $r->cliente_nombre = $r->lote_cliente_nombre !== null ? (string) $r->lote_cliente_nombre : null;
            $r->id_punto_origen = $r->lote_id_punto_origen !== null ? (int) $r->lote_id_punto_origen : null;
            $r->punto_origen_direccion = $r->lote_punto_origen_direccion !== null ? (string) $r->lote_punto_origen_direccion : null;
            $r->numero_contacto = $r->lote_numero_contacto !== null ? (string) $r->lote_numero_contacto : null;
            $r->tipo_producto = $r->lote_tipo_producto !== null ? (string) $r->lote_tipo_producto : null;
            $r->tipo_mineral = $r->lote_tipo_mineral !== null ? (string) $r->lote_tipo_mineral : null;
            $r->lote_correlativo = $r->lote_correlativo !== null ? (string) $r->lote_correlativo : null;
            $r->observaciones = $r->lote_observaciones !== null ? (string) $r->lote_observaciones : null;
        }

        return $rows;
    }

    /**
     * Actualizar los datos propios de una partición (pesos y evidencias).
     * NO toca las fechas de pesaje: son el registro histórico del pesaje.
     *
     * @param  array{peso_inicial?: float|null, peso_final?: float|null, peso_neto?: float|null, evidencias?: array<int, mixed>|null}  $data
     */
    public static function actualizar_particion(int $idParticion, array $data): void
    {
        $update = [];

        if (array_key_exists('peso_inicial', $data)) {
            $update['peso_inicial'] = $data['peso_inicial'] !== null ? (float) $data['peso_inicial'] : null;
        }
        if (array_key_exists('peso_final', $data)) {
            $update['peso_final'] = $data['peso_final'] !== null ? (float) $data['peso_final'] : null;
        }
        if (array_key_exists('peso_neto', $data)) {
            $update['peso_neto'] = $data['peso_neto'] !== null ? (float) $data['peso_neto'] : null;
        }
        if (array_key_exists('evidencias', $data)) {
            $update['evidencias'] = $data['evidencias'];
        }

        if (empty($update)) {
            return;
        }

        DB::table('particion_lote_mineral')
            ->where('id', $idParticion)
            ->update($update);
    }

    /**
     * Recalcular el peso neto agregado del lote padre a partir del sumatorio de
     * los peso_neto de sus particiones activas (misma regla que
     * `finalizar_particion_lote`).
     */
    public static function recalcular_peso_neto_lote_padre(int $idLote): float
    {
        $total = (float) DB::table('particion_lote_mineral')
            ->where('id_lote_mineral', $idLote)
            ->where('estado', EstadoBase::Activo->value)
            ->sum('peso_neto');

        DB::table('lote_mineral')->where('id', $idLote)->update([
            'peso_neto' => round($total, 2),
            'peso_actual' => round($total, 2),
        ]);

        return round($total, 2);
    }

    /**
     * Obtener una partición específica por su ID con JOIN a lote padre y unidad.
     */
    public static function get_particion_by_id(int $idParticion)
    {
        $hasIdCliente = Schema::hasColumn('lote_mineral', 'id_cliente');
        $selectCliente = $hasIdCliente
            ? "lm.id_cliente,\n            lm.cliente_legacy AS cliente_nombre,"
            : "NULL AS id_cliente,\n            NULL AS cliente_nombre,";
        $subSelectCliente = $hasIdCliente
            ? 'l.id_cliente, cli.razon_social AS cliente_legacy,'
            : 'NULL AS id_cliente, NULL AS cliente_legacy,';
        $subJoinCliente = $hasIdCliente
            ? 'LEFT JOIN cliente cli ON cli.id = l.id_cliente'
            : '';

        $sql = '
        SELECT
            p.id,
            p.id_lote_mineral,
            tb.id AS id_ticket_balanza,
            tb.correlativo AS ticket_correlativo,
            p.id_recepcion_unidad,
            p.correlativo,
            p.particion,
            p.peso_inicial,
            p.fecha_hora_peso_inicial,
            p.peso_final,
            p.fecha_hora_peso_final,
            p.peso_neto,
            p.estado,
            p.es_bloqueado,
            p.esta_validado,
            p.evidencias,
            -- Datos heredados del lote padre (para hidratar el modal)
            lm.id_proveedor_minero,
            lm.proveedor_legacy AS proveedor_nombre,
            '.$selectCliente.'
            ge_p.id_punto_origen,
            pg.direccion AS punto_origen_direccion,
            ge_p.numero_contacto,
            lm.tipo_producto,
            lm.tipo_mineral,
            lm.observaciones
        FROM particion_lote_mineral p
        '.TicketBalanzaData::join_activo_particion('p.id', 'tb').'
        LEFT JOIN (
            SELECT
                l.id, l.id_recepcion_unidad, l.id_proveedor_minero, p.razon_social AS proveedor_legacy,
                '.$subSelectCliente.'
                l.tipo_producto, l.tipo_mineral, l.observaciones
            FROM lote_mineral l
            LEFT JOIN proveedor p ON p.id = l.id_proveedor_minero
            '.$subJoinCliente.'
        ) lm ON lm.id = p.id_lote_mineral
        '.self::join_guia_entrada_lote('COALESCE(p.id_recepcion_unidad, lm.id_recepcion_unidad)', 'lm.id_proveedor_minero', 'ge_p').'
        LEFT JOIN punto_guia pg ON pg.id = ge_p.id_punto_origen
        WHERE p.id = :id
        LIMIT 1
        ';

        $item = DB::selectOne($sql, ['id' => $idParticion]);
        if (! $item) {
            return null;
        }

        $item->id = (int) $item->id;
        $item->id_lote_mineral = (int) $item->id_lote_mineral;
        $item->id_ticket_balanza = $item->id_ticket_balanza !== null ? (int) $item->id_ticket_balanza : null;
        $item->id_recepcion_unidad = $item->id_recepcion_unidad !== null ? (int) $item->id_recepcion_unidad : null;
        self::normalizar_pesos_sin_fecha($item);
        $item->es_bloqueado = (bool) $item->es_bloqueado;
        $item->esta_validado = (bool) $item->esta_validado;
        $item->id_proveedor_minero = $item->id_proveedor_minero !== null ? (int) $item->id_proveedor_minero : null;
        $item->id_cliente = property_exists($item, 'id_cliente') && $item->id_cliente !== null ? (int) $item->id_cliente : null;
        $item->cliente_nombre = property_exists($item, 'cliente_nombre') && $item->cliente_nombre !== null ? (string) $item->cliente_nombre : null;
        $item->id_punto_origen = $item->id_punto_origen !== null ? (int) $item->id_punto_origen : null;
        $item->ticket_correlativo = $item->ticket_correlativo !== null ? (string) $item->ticket_correlativo : null;
        $item->observaciones = isset($item->observaciones) && $item->observaciones !== null ? (string) $item->observaciones : null;
        $item->evidencias = self::normalizar_evidencias_pesaje($item->evidencias ?? null);

        return $item;
    }

    /**
     * Query SQL DEDICADA para imprimir el Ticket de Balanza de una PARTICIÓN.
     *
     * A diferencia de `get_ticket_balanza_info(int $loteId)` (que pivota desde
     * `lote_mineral` y devuelve datos del lote padre), esta función pivota desde
     * `particion_lote_mineral` y devuelve:
     *  - Ticket propio de la PARTICIÓN (`tb.id = plm.id_ticket_balanza`).
     *  - Datos de la UNIDAD DESTINO de la partición (`rec.id = plm.id_recepcion_unidad`)
     *    para placa, conductor, transportista, sucursal y operador.
     *  - Proveedor con cascada: `lot.id_proveedor_minero` (lote padre, prioridad)
     *    → `gui.id_proveedor` (guía) → `prp.id_proveedor_minero` (proveedor
     *    principal de la unidad destino, fallback). Garantiza que TODAS las
     *    particiones del mismo lote padre muestren el mismo proveedor en su
     *    ticket, sin importar la unidad donde viva cada partición.
     *
     * Patrón espejo de `ValidacionDistribucionData::get_ticket_balanza_particion`
     * para que cada módulo imprima correctamente para su tipo de partición.
     *
     * @return array<string, mixed>|null
     */
    public static function get_ticket_balanza_info_particion(int $idParticion): ?array
    {
        $sql = "
        SELECT
            plm.id_lote_mineral AS id_lote,
            plm.correlativo AS correlativo,
            tb.id AS ticket_numero,
            tb.correlativo AS ticket_correlativo,
            tb.created_at AS fecha_impresion,

            vh.placa AS placa,

            lot.tipo_producto,
            lot.tipo_mineral,

            gui.guia_remitente AS guia_remision,
            gui.peso_guia_remision AS peso_guia_remision,

            pr.ruc AS ruc_proveedor,
            pr.razon_social AS proveedor,

            CONCAT(COALESCE(cnd.apellido, ''), ' ', COALESCE(cnd.nombre, '')) AS conductor,
            cnd.numero_licencia AS licencia_conductor,

            emp.razon_social AS empresa_transporte,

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
            pg.direccion               AS punto_origen_direccion,
            dep_pg.nombre              AS departamento_punto_origen,
            prv_pg.nombre              AS provincia_punto_origen,
            dis_pg.nombre              AS distrito_punto_origen,

            lot.observaciones AS observaciones,
            NULL AS observacion_peso_inicial,
            NULL AS observacion_peso_final,

            -- Aliases canónicos que consume el PDF del ticket: en RECEPCIÓN el
            -- BRUTO es la 1ra pesada y la TARA la 2da.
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
        ".TicketBalanzaData::join_activo_particion('plm.id', 'tb')."
        LEFT JOIN guia gui ON gui.id = COALESCE(
            (
                SELECT ltg_p.id_guia
                FROM lote_guia ltg_p
                INNER JOIN guia g_p ON g_p.id = ltg_p.id_guia
                WHERE ltg_p.id_particion_lote_mineral = plm.id
                  AND (g_p.estado IS NULL OR g_p.estado != 'Eliminado')
                ORDER BY ltg_p.id DESC
                LIMIT 1
            ),
            (
                SELECT ltg_l.id_guia
                FROM lote_guia ltg_l
                INNER JOIN guia g_l ON g_l.id = ltg_l.id_guia
                WHERE ltg_l.id_lote_mineral = lot.id
                  AND (g_l.estado IS NULL OR g_l.estado != 'Eliminado')
                ORDER BY ltg_l.id DESC
                LIMIT 1
            ),
            (
                SELECT g2.id
                FROM guia g2
                WHERE g2.id_recepcion_unidad = plm.id_recepcion_unidad
                  AND g2.momento = 'Entrada'
                  AND (g2.estado IS NULL OR g2.estado != 'Eliminado')
                  AND (
                      lot.id_proveedor_minero IS NULL
                      OR g2.id_proveedor_emisor = lot.id_proveedor_minero
                      OR g2.id_proveedor_emisor IS NULL
                  )
                ORDER BY
                    CASE
                        WHEN lot.id_proveedor_minero IS NOT NULL AND g2.id_proveedor_emisor = lot.id_proveedor_minero THEN 0
                        ELSE 1
                    END,
                    g2.id ASC
                LIMIT 1
            )
        )
        LEFT JOIN recepcion_unidad rec ON rec.id = plm.id_recepcion_unidad
        ".self::join_proveedor_principal('rec').'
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
        LEFT JOIN punto_guia pg ON pg.id = gui.id_punto_origen
        LEFT JOIN departamento dep_pg ON dep_pg.id = pg.id_departamento
        LEFT JOIN provincia    prv_pg ON prv_pg.id = pg.id_provincia
        LEFT JOIN distrito     dis_pg ON dis_pg.id = pg.id_distrito
        LEFT JOIN empleado eml ON eml.id = rec.id_empleado_recepcion
        LEFT JOIN cargo cr ON cr.id = eml.id_cargo
        WHERE plm.id = :id_particion
        LIMIT 1
        ';

        $item = DB::selectOne($sql, ['id_particion' => $idParticion]);
        if (! $item) {
            return null;
        }

        $item->peso_bruto = $item->peso_bruto !== null ? (float) $item->peso_bruto : null;
        $item->peso_tara = $item->peso_tara !== null ? (float) $item->peso_tara : null;
        $item->peso_neto = $item->peso_neto !== null ? (float) $item->peso_neto : null;
        $item->peso_guia_remision = isset($item->peso_guia_remision) && $item->peso_guia_remision !== null && (float) $item->peso_guia_remision > 0
            ? (float) $item->peso_guia_remision
            : null;

        // Ticket de RECEPCIÓN de la partición: la guía es la del primer tramo
        // donde se registró la partición (o su lote padre).
        GuiasData::aplicar_guia_recepcion(
            $item,
            (int) $item->id_lote,
            $idParticion
        );

        return (array) $item;
    }

    /**
     * Verificar si ya existe una partición activa del lote en la unidad indicada.
     */
    public static function existe_particion_en_unidad(int $idLote, int $idRecepcionUnidad): bool
    {
        $count = DB::table('particion_lote_mineral')
            ->where('id_lote_mineral', $idLote)
            ->where('id_recepcion_unidad', $idRecepcionUnidad)
            ->where('estado', 'Activo')
            ->count();

        return $count > 0;
    }

    /**
     * Suma de peso_neto de particiones activas de un lote.
     */
    public static function sum_peso_neto_particiones(int $idLote): float
    {
        $sum = DB::table('particion_lote_mineral')
            ->where('id_lote_mineral', $idLote)
            ->where('estado', 'Activo')
            ->sum('peso_neto');

        return $sum !== null ? (float) $sum : 0.0;
    }

    /**
     * Cantidad de particiones activas del lote SIN peso_final registrado.
     */
    public static function count_particiones_sin_peso_final(int $idLote): int
    {
        return DB::table('particion_lote_mineral')
            ->where('id_lote_mineral', $idLote)
            ->where('estado', 'Activo')
            ->whereNull('peso_final')
            ->count();
    }

    /**
     * Cantidad de particiones activas del lote (para UI de finalizar).
     */
    public static function count_particiones_activas(int $idLote): int
    {
        return DB::table('particion_lote_mineral')
            ->where('id_lote_mineral', $idLote)
            ->where('estado', 'Activo')
            ->count();
    }

    /**
     * Cantidad de particiones activas que viven en una unidad de recepción
     * específica. Usado por `cerrar_proceso` para exigir que la unidad tenga
     * al menos una partición cuando no hay lotes regulares.
     */
    public static function count_particiones_activas_by_unidad(int $idRecepcionUnidad): int
    {
        return DB::table('particion_lote_mineral')
            ->where('id_recepcion_unidad', $idRecepcionUnidad)
            ->where('estado', EstadoBase::Activo->value)
            ->count();
    }

    /**
     * Devuelve, para cada partición activa del lote padre, el estado de pesaje de su
     * unidad huésped (`recepcion_unidad.estado_pesaje`). Una partición cuyo
     * `id_recepcion_unidad` es NULL o apunta a una unidad inexistente se reporta
     * con `estado_pesaje = null`.
     *
     * Estructura de cada fila:
     *   { id_particion, particion, id_recepcion_unidad, estado_pesaje }
     *
     * Usado por `finalizar_particion_lote` para exigir que TODAS las particiones
     * vivan en unidades con `estado_pesaje = 'Pesado'`.
     */
    public static function get_particiones_estado_pesaje_unidades(int $idLote): array
    {
        $sql = '
        SELECT
            p.id              AS id_particion,
            p.particion      AS particion,
            p.id_recepcion_unidad,
            ru.estado_pesaje AS estado_pesaje
        FROM particion_lote_mineral p
        LEFT JOIN recepcion_unidad ru ON ru.id = p.id_recepcion_unidad
        WHERE p.id_lote_mineral = :id_lote
          AND p.estado = "Activo"
        ORDER BY p.particion ASC
        ';

        $rows = DB::select($sql, ['id_lote' => $idLote]);

        return array_map(static function ($r) {
            return [
                'id_particion' => (int) $r->id_particion,
                'particion' => (string) $r->particion,
                'id_recepcion_unidad' => $r->id_recepcion_unidad !== null ? (int) $r->id_recepcion_unidad : null,
                'estado_pesaje' => $r->estado_pesaje !== null ? (string) $r->estado_pesaje : null,
            ];
        }, $rows);
    }

    /**
     * Lotes padre particionados desde balanza con particiones activas (para el header global).
     * Filtra por sucursal buscando a través de las recepciones de sus particiones activas.
     *
     * Usa EXISTS en lugar de INNER JOIN para evitar el producto cartesiano (un padre con
     * N particiones generaba N filas, obligando a un SELECT DISTINCT que rompía el
     * ORDER BY por lm.created_at en MySQL).
     */
    public static function get_lotes_padre_particionados_by_sucursal(int $idSucursal): array
    {
        $sql = '
        SELECT
            lm.id,
            lm.correlativo,
            lm.numero_correlativo,
            lm.id_empresa,
            lm.particionado_desde_balanza,
            lm.particion_finalizada,
            lm.id_empleado_fin_particion,
            lm.fecha_hora_fin_particion,
            lm.tipo_producto,
            lm.tipo_mineral,
            lm.tiene_particion,
            lm.created_at,
            (
                SELECT ru_t.tipo_ingreso
                FROM particion_lote_mineral p_t
                INNER JOIN recepcion_unidad ru_t ON ru_t.id = p_t.id_recepcion_unidad
                WHERE p_t.id_lote_mineral = lm.id
                  AND p_t.estado = "Activo"
                  AND ru_t.tipo_ingreso IS NOT NULL
                ORDER BY p_t.id ASC
                LIMIT 1
            ) AS tipo_ingreso,
            (
                SELECT COUNT(*)
                FROM particion_lote_mineral p
                WHERE p.id_lote_mineral = lm.id AND p.estado = "Activo"
            ) AS total_particiones,
            (
                SELECT COUNT(*)
                FROM particion_lote_mineral p
                WHERE p.id_lote_mineral = lm.id
                  AND p.estado = "Activo"
                  AND p.peso_final IS NULL
            ) AS particiones_sin_peso_final
        FROM lote_mineral lm
        WHERE lm.particionado_desde_balanza = 1
          AND (lm.particion_finalizada = 0 OR lm.particion_finalizada IS NULL)
          AND (lm.estado IS NULL OR lm.estado != "Eliminado")
          AND EXISTS (
              SELECT 1
              FROM particion_lote_mineral p
              INNER JOIN recepcion_unidad ru ON ru.id = p.id_recepcion_unidad
              WHERE p.id_lote_mineral = lm.id
                AND p.estado = "Activo"
                AND ru.id_sucursal = :id_sucursal
          )
        ORDER BY lm.created_at DESC
        ';

        return DB::select($sql, ['id_sucursal' => $idSucursal]);
    }

    /**
     * Listar despachos disponibles (no anulados y no finalizados) con cliente,
     * punto destino y detalles (peso aproximado vs peso ya cargado en balanza).
     *
     * @return array<int, object>
     */
    public static function get_despachos_disponibles(): array
    {
        $sql = '
        SELECT
            d.id,
            d.id_empresa,
            d.id_cliente,
            c.razon_social AS cliente_razon_social,
            c.ruc AS cliente_ruc,
            d.id_punto_destino,
            pg.direccion AS punto_destino_direccion,
            d.correlativo,
            d.numero_correlativo,
            d.esta_finalizado,
            d.es_anulado,
            d.created_at
        FROM despacho d
        LEFT JOIN cliente c ON c.id = d.id_cliente
        LEFT JOIN punto_guia pg ON pg.id = d.id_punto_destino
        WHERE d.es_anulado = 0
          AND d.esta_finalizado = 0
        ORDER BY d.id DESC
        ';

        $despachos = DB::select($sql);
        if (empty($despachos)) {
            return [];
        }

        $idsDespacho = array_map(static fn ($d) => (int) $d->id, $despachos);
        $placeholders = implode(',', array_fill(0, count($idsDespacho), '?'));

        $detallesSql = "
        SELECT
            dd.id,
            dd.id_despacho,
            dd.id_lote_mineral,
            dd.id_blending,
            dd.codigo_preliminar,
            dd.peso_tomado AS peso_aproximado,
            dd.peso_actual,
            lm.correlativo AS lote_correlativo,
            lm.ley_humedad AS lote_ley_humedad,
            b.correlativo AS blending_correlativo,
            b.ley_humedad AS blending_ley_humedad,
            pr.razon_social AS proveedor_razon_social,
            COALESCE(cargas.peso_cargado, 0) AS peso_cargado,
            COALESCE(cargas.peso_asignado, 0) AS peso_asignado,
            COALESCE(cargas.cantidad_cargas, 0) AS cantidad_cargas
        FROM despacho_detalle dd
        LEFT JOIN lote_mineral lm ON lm.id = dd.id_lote_mineral
        LEFT JOIN blending b ON b.id = dd.id_blending
        LEFT JOIN proveedor pr ON pr.id = lm.id_proveedor_minero
        LEFT JOIN (
            SELECT
                ddt.id_despacho_detalle,
                SUM(CASE WHEN ddt.peso_bruto_confirmado = 1 AND ddt.peso_neto IS NOT NULL THEN ddt.peso_neto ELSE 0 END) AS peso_cargado,
                SUM(COALESCE(ddt.peso_tomado, 0)) AS peso_asignado,
                COUNT(*) AS cantidad_cargas
            FROM distribucion_detalle ddt
            GROUP BY ddt.id_despacho_detalle
        ) cargas ON cargas.id_despacho_detalle = dd.id
        WHERE dd.id_despacho IN ($placeholders)
        ORDER BY dd.id_despacho, dd.id ASC
        ";

        $detallesRows = DB::select($detallesSql, $idsDespacho);
        $detallesPorDespacho = [];
        foreach ($detallesRows as $det) {
            $det->id = (int) $det->id;
            $det->id_despacho = (int) $det->id_despacho;
            $det->id_lote_mineral = $det->id_lote_mineral !== null ? (int) $det->id_lote_mineral : null;
            $det->id_blending = $det->id_blending !== null ? (int) $det->id_blending : null;
            $det->tipo_item = $det->id_lote_mineral !== null ? 'LOTE' : 'BLENDING';
            $det->peso_aproximado = (float) ($det->peso_aproximado ?? 0);
            $det->peso_actual = (float) ($det->peso_actual ?? 0);
            $det->peso_cargado = (float) ($det->peso_cargado ?? 0);
            $det->peso_asignado = (float) ($det->peso_asignado ?? 0);
            $det->peso_pendiente = max(0, $det->peso_aproximado - $det->peso_cargado);
            $det->cantidad_cargas = (int) ($det->cantidad_cargas ?? 0);
            $det->lote_ley_humedad = $det->lote_ley_humedad !== null ? (float) $det->lote_ley_humedad : null;
            $det->blending_ley_humedad = $det->blending_ley_humedad !== null ? (float) $det->blending_ley_humedad : null;
            $detallesPorDespacho[$det->id_despacho][] = $det;
        }

        foreach ($despachos as $d) {
            $d->id = (int) $d->id;
            $d->id_empresa = $d->id_empresa !== null ? (int) $d->id_empresa : null;
            $d->id_cliente = $d->id_cliente !== null ? (int) $d->id_cliente : null;
            $d->id_punto_destino = $d->id_punto_destino !== null ? (int) $d->id_punto_destino : null;
            $d->esta_finalizado = (bool) $d->esta_finalizado;
            $d->es_anulado = (bool) $d->es_anulado;
            $d->detalles = $detallesPorDespacho[$d->id] ?? [];
        }

        return $despachos;
    }

    public static function get_despacho_by_id(int $idDespacho): ?object
    {
        return DB::table('despacho')->where('id', $idDespacho)->first();
    }

    public static function get_despacho_detalle_by_id(int $idDespachoDetalle): ?object
    {
        return DB::table('despacho_detalle')->where('id', $idDespachoDetalle)->first();
    }

    /**
     * Crea un registro nuevo en `ticket_balanza` con correlativo diario.
     *
     * @return array{id: int, correlativo: string, numero_correlativo: int}
     */
    public static function crear_ticket_balanza(
        ?int $idLoteMineral = null,
        ?int $idParticionLoteMineral = null,
        ?int $idDistribucionDetalle = null,
    ): array {
        $correlativoTicketData = CorrelativoHelper::generar(
            tabla: 'ticket_balanza',
            prefijo: '',
            filtros: [],
            longitudCeros: 0,
            reseteo: Periodo::Diario,
            formatoFecha: 'dmy',
            incluirPrefijo: false,
        );

        $values = [
            'correlativo' => $correlativoTicketData['correlativo'],
            'numero_correlativo' => $correlativoTicketData['numero_correlativo'],
            'id_lote_mineral' => $idLoteMineral,
            'id_particion_lote_mineral' => $idParticionLoteMineral,
            'id_distribucion_detalle' => $idDistribucionDetalle,
            'created_at' => now(),
        ];

        if (Schema::hasColumn('ticket_balanza', 'esta_anulado')) {
            $values['esta_anulado'] = 0;
        }

        $ticketId = DB::table('ticket_balanza')->insertGetId($values);

        return [
            'id' => (int) $ticketId,
            'correlativo' => (string) $correlativoTicketData['correlativo'],
            'numero_correlativo' => (int) $correlativoTicketData['numero_correlativo'],
        ];
    }

    /**
     * Crea o actualiza progresivamente una guía de Entrada (`momento = 'Entrada'`)
     * para la unidad de recepción durante el pesaje de un lote o partición.
     *
     * @param  array{id_recepcion_unidad: int, id_empleado_registro: int|null, emisor: string, id_proveedor_emisor: int|null, id_cliente_emisor: int|null, id_punto_origen: int|null, numero_contacto?: string|null, guia_remitente: string|null, guia_transportista: string|null, id_lote_mineral?: int|null, id_particion_lote_mineral?: int|null}  $payload
     */
    public static function upsert_guia_entrada_progresiva(array $payload): ?int
    {
        $idRecepcionUnidad = (int) $payload['id_recepcion_unidad'];
        $guiaRemitente = isset($payload['guia_remitente']) && trim((string) $payload['guia_remitente']) !== ''
            ? trim((string) $payload['guia_remitente'])
            : null;
        $guiaTransportista = isset($payload['guia_transportista']) && trim((string) $payload['guia_transportista']) !== ''
            ? trim((string) $payload['guia_transportista'])
            : null;
        $hasNumeroContacto = array_key_exists('numero_contacto', $payload);
        $numeroContacto = isset($payload['numero_contacto']) && trim((string) $payload['numero_contacto']) !== ''
            ? trim((string) $payload['numero_contacto'])
            : null;
        $idPuntoOrigen = $payload['id_punto_origen'] ?? null;

        if ($guiaRemitente === null && $guiaTransportista === null && $idPuntoOrigen === null && $numeroContacto === null) {
            return null;
        }

        $emisor = in_array($payload['emisor'] ?? '', ['Proveedor', 'Cliente'], true)
            ? $payload['emisor']
            : 'Proveedor';
        $idProveedorEmisor = $emisor === 'Proveedor' ? ($payload['id_proveedor_emisor'] ?? null) : null;
        $idClienteEmisor = $emisor === 'Cliente' ? ($payload['id_cliente_emisor'] ?? null) : null;

        $baseQuery = static fn () => DB::table('guia')
            ->where('id_recepcion_unidad', $idRecepcionUnidad)
            ->where('momento', 'Entrada')
            ->where(static function ($q) {
                $q->whereNull('estado')
                    ->orWhere('estado', '!=', EstadoBase::Eliminado->value);
            });

        $existente = null;
        if ($emisor === 'Proveedor' && $idProveedorEmisor !== null) {
            $existente = $baseQuery()
                ->where('id_proveedor_emisor', (int) $idProveedorEmisor)
                ->orderBy('id', 'asc')
                ->first();
        } elseif ($emisor === 'Cliente' && $idClienteEmisor !== null) {
            $existente = $baseQuery()
                ->where('id_cliente_emisor', (int) $idClienteEmisor)
                ->orderBy('id', 'asc')
                ->first();
        }

        if (! $existente) {
            $existente = $baseQuery()
                ->whereNull('id_proveedor_emisor')
                ->whereNull('id_cliente_emisor')
                ->orderBy('id', 'asc')
                ->first();
        }

        if ($existente) {
            $update = [];
            if ($guiaRemitente !== null) {
                $update['guia_remitente'] = $guiaRemitente;
            }
            if ($guiaTransportista !== null) {
                $update['guia_transportista'] = $guiaTransportista;
                $update['sin_guia_transportista'] = 0;
            }
            if ($idPuntoOrigen !== null) {
                $update['id_punto_origen'] = (int) $idPuntoOrigen;
            }
            if ($hasNumeroContacto && $numeroContacto !== null) {
                $update['numero_contacto'] = $numeroContacto;
            }
            if ($idProveedorEmisor !== null && $existente->id_proveedor_emisor === null) {
                $update['emisor'] = 'Proveedor';
                $update['id_proveedor_emisor'] = (int) $idProveedorEmisor;
            }
            if ($idClienteEmisor !== null && $existente->id_cliente_emisor === null) {
                $update['emisor'] = 'Cliente';
                $update['id_cliente_emisor'] = (int) $idClienteEmisor;
            }
            if (! empty($update)) {
                DB::table('guia')->where('id', $existente->id)->update($update);
            }
            $idGuia = (int) $existente->id;
        } else {
            $idGuia = (int) DB::table('guia')->insertGetId([
                'id_empleado_registro' => $payload['id_empleado_registro'] ?? null,
                'id_recepcion_unidad' => $idRecepcionUnidad,
                'id_punto_origen' => $idPuntoOrigen !== null ? (int) $idPuntoOrigen : null,
                'id_punto_destino' => null,
                'momento' => 'Entrada',
                'emisor' => $emisor,
                'id_empresa_emisora' => null,
                'id_cliente_emisor' => $idClienteEmisor !== null ? (int) $idClienteEmisor : null,
                'id_proveedor_emisor' => $idProveedorEmisor !== null ? (int) $idProveedorEmisor : null,
                'motivo_traslado' => MotivoTraslado::VentaSujetaConfirmacion->value,
                'numero_contacto' => $numeroContacto,
                'guia_remitente' => $guiaRemitente,
                'guia_transportista' => $guiaTransportista,
                'sin_guia_transportista' => 0,
                'estado' => EstadoBase::Activo->value,
                'created_at' => now()->toDateTimeString(),
            ]);
        }

        $idLote = isset($payload['id_lote_mineral']) && $payload['id_lote_mineral'] !== null
            ? (int) $payload['id_lote_mineral']
            : null;
        $idParticion = isset($payload['id_particion_lote_mineral']) && $payload['id_particion_lote_mineral'] !== null
            ? (int) $payload['id_particion_lote_mineral']
            : null;

        if ($idLote !== null || $idParticion !== null) {
            $linkQuery = DB::table('lote_guia')->where('id_guia', $idGuia);
            if ($idParticion !== null) {
                $linkQuery->where('id_particion_lote_mineral', $idParticion);
            } else {
                $linkQuery->where('id_lote_mineral', $idLote)->whereNull('id_particion_lote_mineral');
            }
            if (! $linkQuery->exists()) {
                DB::table('lote_guia')->insert([
                    'id_guia' => $idGuia,
                    'id_lote_mineral' => $idParticion !== null ? null : $idLote,
                    'id_particion_lote_mineral' => $idParticion,
                    'created_at' => now()->toDateTimeString(),
                ]);
            }
        }

        return $idGuia;
    }

    /**
     * Reconcilia `proveedor_recepcion`, `cliente_recepcion` y las guías de Entrada
     * de una unidad al cerrar su proceso de pesaje, eliminando vínculos/guías de
     * empresas que ya no corresponden y asegurando las guías de las reales.
     *
     * @param  array<int, int>  $proveedoresIds
     * @param  array<int, int>  $clientesIds
     */
    public static function reconciliar_entidades_y_guias_recepcion(
        int $idRecepcionUnidad,
        string $tipoIngreso,
        array $proveedoresIds,
        array $clientesIds,
        ?int $idEmpleado = null,
    ): void {
        $proveedores = array_values(array_unique(array_filter(
            array_map('intval', $proveedoresIds),
            static fn (int $v): bool => $v > 0,
        )));
        $clientes = array_values(array_unique(array_filter(
            array_map('intval', $clientesIds),
            static fn (int $v): bool => $v > 0,
        )));

        $eliminarGuiasEntrada = static function (array $idsGuia): void {
            if (empty($idsGuia)) {
                return;
            }
            DB::table('lote_guia')->whereIn('id_guia', $idsGuia)->delete();
            DB::table('guia')->whereIn('id', $idsGuia)->delete();
        };

        $hasClienteRecepcion = Schema::hasTable('cliente_recepcion');

        if ($tipoIngreso === 'Otros Servicios') {
            DB::table('proveedor_recepcion')
                ->where('id_recepcion_unidad', $idRecepcionUnidad)
                ->delete();

            if ($hasClienteRecepcion) {
                RecepcionUnidadesData::sync_clientes_recepcion($idRecepcionUnidad, $clientes);
            }

            $guiasEntradaQuery = DB::table('guia')
                ->where('id_recepcion_unidad', $idRecepcionUnidad)
                ->where('momento', 'Entrada');

            if (! empty($clientes)) {
                $guiasEntradaQuery->where(static function ($q) use ($clientes) {
                    $q->whereNull('emisor')
                        ->orWhere('emisor', '!=', 'Cliente')
                        ->orWhereNull('id_cliente_emisor')
                        ->orWhereNotIn('id_cliente_emisor', $clientes);
                });
            }

            $guiasSobrantes = $guiasEntradaQuery
                ->pluck('id')
                ->map(static fn ($v): int => (int) $v)
                ->all();
            $eliminarGuiasEntrada($guiasSobrantes);

            if (! empty($clientes)) {
                RecepcionUnidadesData::asegurar_guias_entidades(
                    $idRecepcionUnidad,
                    [],
                    $clientes,
                    $idEmpleado,
                );
            }

            return;
        }

        if ($tipoIngreso === 'Despacho de Mineral') {
            DB::table('proveedor_recepcion')
                ->where('id_recepcion_unidad', $idRecepcionUnidad)
                ->delete();

            if (! empty($clientes) && $hasClienteRecepcion) {
                RecepcionUnidadesData::sync_clientes_recepcion($idRecepcionUnidad, $clientes);
            }

            $guiasProvHuerfanas = DB::table('guia')
                ->where('id_recepcion_unidad', $idRecepcionUnidad)
                ->where('momento', 'Entrada')
                ->where('emisor', 'Proveedor')
                ->pluck('id')
                ->map(static fn ($v): int => (int) $v)
                ->all();
            $eliminarGuiasEntrada($guiasProvHuerfanas);

            return;
        }

        // Recepción de Mineral (o tipo null tratado como recepción)
        RecepcionUnidadesData::sync_proveedores_recepcion($idRecepcionUnidad, $proveedores);

        if ($hasClienteRecepcion) {
            DB::table('cliente_recepcion')
                ->where('id_recepcion_unidad', $idRecepcionUnidad)
                ->delete();
        }

        $guiasEntradaQuery = DB::table('guia')
            ->where('id_recepcion_unidad', $idRecepcionUnidad)
            ->where('momento', 'Entrada');

        if (! empty($proveedores)) {
            $guiasEntradaQuery->where(static function ($q) use ($proveedores) {
                $q->whereNull('emisor')
                    ->orWhere('emisor', '!=', 'Proveedor')
                    ->orWhereNull('id_proveedor_emisor')
                    ->orWhereNotIn('id_proveedor_emisor', $proveedores);
            });
        }

        $guiasSobrantes = $guiasEntradaQuery
            ->pluck('id')
            ->map(static fn ($v): int => (int) $v)
            ->all();
        $eliminarGuiasEntrada($guiasSobrantes);

        if (! empty($proveedores)) {
            RecepcionUnidadesData::asegurar_guias_entidades(
                $idRecepcionUnidad,
                $proveedores,
                [],
                $idEmpleado,
            );
        }
    }

    /**
     * Obtener los IDs de clientes registrados en `cliente_recepcion` para una unidad.
     *
     * @return array<int, int>
     */
    public static function get_clientes_ids_recepcion(int $idRecepcionUnidad): array
    {
        if (! Schema::hasTable('cliente_recepcion')) {
            return [];
        }

        return DB::table('cliente_recepcion')
            ->where('id_recepcion_unidad', $idRecepcionUnidad)
            ->pluck('id_cliente')
            ->map(static fn ($v): int => (int) $v)
            ->all();
    }

    /**
     * Crea una carga (`distribucion_detalle`) vinculada directamente a `recepcion_unidad`.
     *
     * @param  array<string, mixed>  $data
     */
    public static function crear_distribucion_detalle(array $data): int
    {
        return (int) DB::table('distribucion_detalle')->insertGetId($data);
    }

    /**
     * Actualiza una carga (`distribucion_detalle`).
     *
     * @param  array<string, mixed>  $data
     */
    public static function actualizar_distribucion_detalle(int $idDetalle, array $data): void
    {
        DB::table('distribucion_detalle')
            ->where('id', $idDetalle)
            ->update($data);
    }

    public static function get_distribucion_detalle_raw(int $idDetalle): ?object
    {
        return DB::table('distribucion_detalle')->where('id', $idDetalle)->first();
    }

    public static function get_cliente_principal_recepcion(int $idRecepcionUnidad): ?int
    {
        $id = DB::table('cliente_recepcion')
            ->where('id_recepcion_unidad', $idRecepcionUnidad)
            ->orderBy('id', 'asc')
            ->value('id_cliente');

        return $id !== null ? (int) $id : null;
    }

    public static function get_proveedor_principal_recepcion(int $idRecepcionUnidad): ?int
    {
        $id = DB::table('proveedor_recepcion')
            ->where('id_recepcion_unidad', $idRecepcionUnidad)
            ->orderBy('id', 'asc')
            ->value('id_proveedor_minero');

        return $id !== null ? (int) $id : null;
    }

    public static function get_punto_guia_by_id(int $id): ?object
    {
        return DB::table('punto_guia')->where('id', $id)->first();
    }

    public static function get_proveedor_by_id(int $id): ?object
    {
        return DB::table('proveedor')->where('id', $id)->first();
    }

    public static function get_vehiculo_by_id(int $id): ?object
    {
        return DB::table('vehiculo')->where('id', $id)->first();
    }

    public static function get_empresa_transporte_by_id(int $id): ?object
    {
        return DB::table('empresa_transporte')->where('id', $id)->first();
    }

    public static function get_conductor_by_id(int $id): ?object
    {
        return DB::table('conductor')->where('id', $id)->first();
    }

    public static function get_recepcion_raw(int $id): ?object
    {
        return DB::table('recepcion_unidad')->where('id', $id)->first();
    }

    /**
     * Actualiza campos de transporte de una unidad de recepción.
     *
     * @param  array<string, mixed>  $data
     */
    public static function actualizar_recepcion_raw(int $id, array $data): void
    {
        DB::table('recepcion_unidad')->where('id', $id)->update($data);
    }

    /**
     * Obtener los IDs únicos de lotes activos vinculados a una unidad de recepción
     * (tanto lotes creados directamente en la unidad como lotes con partición activa en ella).
     *
     * @return array<int, int>
     */
    public static function get_lotes_activos_de_recepcion(int $idRecepcionUnidad): array
    {
        $lotesDirectos = DB::table('lote_mineral')
            ->where('id_recepcion_unidad', $idRecepcionUnidad)
            ->where(static function ($q) {
                $q->whereNull('estado')
                    ->orWhere('estado', '!=', EstadoBase::Eliminado->value);
            })
            ->pluck('id')
            ->map(static fn ($v): int => (int) $v)
            ->all();

        $lotesParticiones = DB::table('particion_lote_mineral')
            ->where('id_recepcion_unidad', $idRecepcionUnidad)
            ->where('estado', EstadoBase::Activo->value)
            ->pluck('id_lote_mineral')
            ->map(static fn ($v): int => (int) $v)
            ->all();

        return array_values(array_unique(array_merge($lotesDirectos, $lotesParticiones)));
    }

    /**
     * Reasigna proveedor o cliente en los lotes indicados tras un cambio de `tipo_ingreso`.
     *
     * @param  array<int, array{id_lote_mineral: int|string, id_proveedor_minero?: int|string|null, id_cliente?: int|string|null}>  $asignaciones
     */
    public static function actualizar_entidad_lotes_por_cambio_tipo(array $asignaciones, string $nuevoTipoIngreso): void
    {
        $hasIdCliente = Schema::hasColumn('lote_mineral', 'id_cliente');

        foreach ($asignaciones as $asig) {
            $idLote = (int) $asig['id_lote_mineral'];
            if ($idLote <= 0) {
                continue;
            }

            if ($nuevoTipoIngreso === 'Recepción de Mineral') {
                $update = [
                    'id_proveedor_minero' => isset($asig['id_proveedor_minero']) ? (int) $asig['id_proveedor_minero'] : null,
                ];
                if ($hasIdCliente) {
                    $update['id_cliente'] = null;
                }
                DB::table('lote_mineral')->where('id', $idLote)->update($update);
            } elseif ($nuevoTipoIngreso === 'Otros Servicios') {
                $update = [
                    'id_proveedor_minero' => null,
                ];
                if ($hasIdCliente) {
                    $update['id_cliente'] = isset($asig['id_cliente']) ? (int) $asig['id_cliente'] : null;
                }
                DB::table('lote_mineral')->where('id', $idLote)->update($update);
            }
        }
    }

    /**
     * Limpia registros previos en `proveedor_recepcion`, `cliente_recepcion` y
     * campos incompatibles de `guia` al cambiar el `tipo_ingreso` de una recepción,
     * y sincroniza los nuevos vínculos de cabecera si corresponden.
     *
     * @param  array<int, int>  $idsProveedores
     * @param  array<int, int>  $idsClientes
     */
    public static function limpiar_y_sincronizar_por_cambio_tipo_ingreso(
        int $idRecepcionUnidad,
        string $nuevoTipoIngreso,
        array $idsProveedores = [],
        array $idsClientes = [],
    ): void {
        $hasClienteRecepcion = Schema::hasTable('cliente_recepcion');

        DB::table('proveedor_recepcion')
            ->where('id_recepcion_unidad', $idRecepcionUnidad)
            ->delete();

        if ($hasClienteRecepcion) {
            DB::table('cliente_recepcion')
                ->where('id_recepcion_unidad', $idRecepcionUnidad)
                ->delete();
        }

        if ($nuevoTipoIngreso === 'Recepción de Mineral' && ! empty($idsProveedores)) {
            $unicos = array_values(array_unique(array_filter(array_map('intval', $idsProveedores), static fn (int $v): bool => $v > 0)));
            if (! empty($unicos)) {
                $rows = array_map(static fn (int $idProv): array => [
                    'id_recepcion_unidad' => $idRecepcionUnidad,
                    'id_proveedor_minero' => $idProv,
                ], $unicos);
                DB::table('proveedor_recepcion')->insert($rows);
            }
        } elseif ($nuevoTipoIngreso === 'Otros Servicios' && ! empty($idsClientes) && $hasClienteRecepcion) {
            $unicos = array_values(array_unique(array_filter(array_map('intval', $idsClientes), static fn (int $v): bool => $v > 0)));
            if (! empty($unicos)) {
                $rows = array_map(static fn (int $idCli): array => [
                    'id_recepcion_unidad' => $idRecepcionUnidad,
                    'id_cliente' => $idCli,
                ], $unicos);
                DB::table('cliente_recepcion')->insert($rows);
            }
        }

        $guiasIds = DB::table('guia')
            ->where('id_recepcion_unidad', $idRecepcionUnidad)
            ->where(static function ($q) {
                $q->whereNull('estado')
                    ->orWhere('estado', '!=', EstadoBase::Eliminado->value);
            })
            ->pluck('id')
            ->map(static fn ($v): int => (int) $v)
            ->all();

        if (! empty($guiasIds)) {
            $esDespacho = $nuevoTipoIngreso === 'Despacho de Mineral';
            $updateGuia = [
                'id_proveedor_emisor' => null,
                'id_cliente_emisor' => null,
                'id_empresa_emisora' => $esDespacho ? 1 : null,
                'id_punto_origen' => null,
                'id_punto_destino' => null,
                'id_concesion' => null,
                'emisor' => $esDespacho ? 'Empresa' : null,
                'motivo_traslado' => null,
                'momento' => $esDespacho ? 'Salida' : 'Entrada',
            ];
            if (Schema::hasColumn('guia', 'campos_bloqueados')) {
                $updateGuia['campos_bloqueados'] = null;
            }

            DB::table('guia')
                ->whereIn('id', $guiasIds)
                ->update($updateGuia);

            if ($nuevoTipoIngreso === 'Despacho de Mineral' && Schema::hasTable('lote_guia')) {
                DB::table('lote_guia')
                    ->whereIn('id_guia', $guiasIds)
                    ->delete();
            }
        }
    }
}
