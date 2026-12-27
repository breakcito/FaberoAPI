<?php

namespace App\Modules\GuiasPrimerTramo\Data;

use App\Data\LotesMineralDisponiblesData;
use App\Data\TicketBalanzaData;
use App\Shared\Enums\_Generic\EstadoBase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class GuiasPrimerTramoData
{
    /**
     * Proyección base SELECT + JOINs unificados sobre `guia` y `recepcion_unidad`.
     */
    private static function base_select_sql(): string
    {
        return '
        SELECT
            g.id,
            g.id_empleado_registro,
            g.id_recepcion_unidad,
            g.id_punto_origen,
            po.direccion AS punto_origen_direccion,
            g.id_punto_destino,
            pd.direccion AS punto_destino_direccion,
            g.momento,
            g.emisor,
            g.id_empresa_emisora,
            emp.razon_social AS empresa_emisora_razon_social,
            g.id_cliente_emisor,
            cl.razon_social AS cliente_razon_social,
            cl.ruc AS cliente_documento,
            cl.correo AS cliente_correo,
            g.id_proveedor_emisor,
            g.id_proveedor_emisor AS id_proveedor,
            p.razon_social AS proveedor_razon_social,
            IFNULL(p.ruc, p.dni) AS proveedor_documento,
            p.correo AS proveedor_correo,
            g.id_concesion,
            c.nombre AS concesion_nombre,
            ru.id_sucursal,
            ru.id_ticket_recepcion_unidades,
            tk.correlativo as codigo_ticket_ingreso,
            ru.tipo_ingreso AS recepcion_tipo_ingreso,
            suc.nombre AS sucursal_nombre,
            ru.id_conductor,
            NULLIF(TRIM(CONCAT_WS(" ", cd.nombre, cd.apellido)), "") AS conductor_nombre,
            cd.dni AS conductor_dni,
            cd.numero_licencia AS conductor_licencia,
            ru.id_vehiculo,
            v.placa AS vehiculo_placa,
            ru.id_empresa_transporte,
            et.razon_social AS empresa_transporte_razon_social,
            ru.id_vehiculo_carreta,
            vc.placa AS vehiculo_carreta_placa,
            g.motivo_traslado,
            g.fecha_inicio_traslado,
            g.fecha_emision,
            g.fecha_en_planta,
            g.guia_remitente,
            g.guia_transportista,
            g.sin_guia_transportista,
            g.documentos,
            g.con_no_conformidad,
            g.peso_guia_remision,
            g.peso_vehicular_total,
            g.correo_enviado,
            g.fecha_hora_correo_enviado,
            g.estado,
            g.created_at
        FROM guia g
        LEFT JOIN recepcion_unidad ru ON ru.id = g.id_recepcion_unidad
        LEFT JOIN sucursal suc ON suc.id = ru.id_sucursal
        LEFT JOIN proveedor p ON p.id = g.id_proveedor_emisor
        LEFT JOIN cliente cl ON cl.id = g.id_cliente_emisor
        LEFT JOIN empresa emp ON emp.id = g.id_empresa_emisora
        LEFT JOIN concesion c ON c.id = g.id_concesion
        LEFT JOIN conductor cd ON cd.id = ru.id_conductor
        LEFT JOIN vehiculo v ON v.id = ru.id_vehiculo
        LEFT JOIN empresa_transporte et ON et.id = ru.id_empresa_transporte
        LEFT JOIN vehiculo vc ON vc.id = ru.id_vehiculo_carreta
        LEFT JOIN punto_guia po ON po.id = g.id_punto_origen
        LEFT JOIN punto_guia pd ON pd.id = g.id_punto_destino
        LEFT JOIN ticket_recepcion_unidades tk on tk.id = ru.id_ticket_recepcion_unidades
        ';
    }

    /**
     * Normaliza tipos de una fila de `guia` y adjunta sus lotes.
     */
    private static function hydrate_guia_row(object $row): void
    {
        $row->documentos = isset($row->documentos) ? json_decode($row->documentos, true) ?? [] : [];
        $row->log_cambios = [];
        $row->sin_guia_transportista = (bool) $row->sin_guia_transportista;
        $row->con_no_conformidad = (bool) ($row->con_no_conformidad ?? false);
        $row->peso_guia_remision = $row->peso_guia_remision !== null ? (float) $row->peso_guia_remision : 0.0;
        $row->peso_vehicular_total = $row->peso_vehicular_total !== null ? (float) $row->peso_vehicular_total : 0.0;
        $row->correo_enviado = (bool) ($row->correo_enviado ?? false);
        $row->fecha_hora_correo_enviado = $row->fecha_hora_correo_enviado !== null
            ? (string) $row->fecha_hora_correo_enviado
            : null;
        $row->id_recepcion_unidad = $row->id_recepcion_unidad !== null ? (int) $row->id_recepcion_unidad : null;
        $row->id_empleado_registro = $row->id_empleado_registro !== null ? (int) $row->id_empleado_registro : null;
        $row->id_punto_origen = $row->id_punto_origen !== null ? (int) $row->id_punto_origen : null;
        $row->id_punto_destino = $row->id_punto_destino !== null ? (int) $row->id_punto_destino : null;
        $row->id_empresa_emisora = $row->id_empresa_emisora !== null ? (int) $row->id_empresa_emisora : null;
        $row->id_cliente_emisor = $row->id_cliente_emisor !== null ? (int) $row->id_cliente_emisor : null;
        $row->id_proveedor_emisor = $row->id_proveedor_emisor !== null ? (int) $row->id_proveedor_emisor : null;
        $row->id_proveedor = $row->id_proveedor !== null ? (int) $row->id_proveedor : null;
        $row->id_concesion = $row->id_concesion !== null ? (int) $row->id_concesion : null;
        $row->id_sucursal = $row->id_sucursal !== null ? (int) $row->id_sucursal : null;
        $row->id_conductor = $row->id_conductor !== null ? (int) $row->id_conductor : null;
        $row->id_vehiculo = $row->id_vehiculo !== null ? (int) $row->id_vehiculo : null;
        $row->id_empresa_transporte = $row->id_empresa_transporte !== null ? (int) $row->id_empresa_transporte : null;
        $row->id_vehiculo_carreta = $row->id_vehiculo_carreta !== null ? (int) $row->id_vehiculo_carreta : null;
        $row->lotes = self::get_lotes_guia((int) $row->id);
    }

    /**
     * Marca una guía como enviada por correo y registra la fecha/hora del último envío.
     */
    public static function marcar_correo_enviado(int $id): void
    {
        DB::table('guia')
            ->where('id', $id)
            ->update([
                'correo_enviado' => 1,
                'fecha_hora_correo_enviado' => now()->toDateTimeString(),
            ]);
    }

    /**
     * Obtener listado de guías filtradas por sucursal (vía `recepcion_unidad`).
     */
    public static function get_guias(array $filters): array
    {
        $sql = self::base_select_sql().' WHERE ru.id_sucursal = :id_sucursal';
        $params = ['id_sucursal' => (int) $filters['id_sucursal']];

        if (! empty($filters['id_proveedor'])) {
            $sql .= ' AND g.id_proveedor_emisor = :id_proveedor';
            $params['id_proveedor'] = (int) $filters['id_proveedor'];
        }

        if (! empty($filters['momento'])) {
            $sql .= ' AND g.momento = :momento';
            $params['momento'] = $filters['momento'];
        }

        if (! empty($filters['emisor'])) {
            $sql .= ' AND g.emisor = :emisor';
            $params['emisor'] = $filters['emisor'];
        }

        if (! empty($filters['fecha_inicio'])) {
            $sql .= ' AND DATE(COALESCE(g.fecha_emision, g.fecha_en_planta, g.created_at)) >= :fecha_inicio';
            $params['fecha_inicio'] = $filters['fecha_inicio'];
        }

        if (! empty($filters['fecha_fin'])) {
            $sql .= ' AND DATE(COALESCE(g.fecha_emision, g.fecha_en_planta, g.created_at)) <= :fecha_fin';
            $params['fecha_fin'] = $filters['fecha_fin'];
        }

        if (! empty($filters['guia_remitente'])) {
            $sql .= ' AND g.guia_remitente LIKE :guia_remitente';
            $params['guia_remitente'] = '%'.$filters['guia_remitente'].'%';
        }

        $sql .= ' ORDER BY g.created_at DESC;';

        $rows = DB::select($sql, $params);

        foreach ($rows as $row) {
            self::hydrate_guia_row($row);
        }

        return $rows;
    }

    /**
     * Obtener una guía por id con todos sus lotes.
     */
    public static function get_guia_by_id(int $id): ?array
    {
        $sql = self::base_select_sql().' WHERE g.id = :id LIMIT 1';
        $row = DB::selectOne($sql, ['id' => $id]);

        if (! $row) {
            return null;
        }

        self::hydrate_guia_row($row);

        return (array) $row;
    }

    /**
     * Obtener el registro crudo de `guia` por id.
     */
    public static function get_guia_raw(int $id): ?object
    {
        return DB::table('guia')->where('id', $id)->first();
    }

    /**
     * Insertar una fila en `guia` y devolver su id.
     */
    public static function insert_guia(array $values): int
    {
        return (int) DB::table('guia')->insertGetId($values);
    }

    /**
     * Actualizar una fila en `guia`.
     */
    public static function update_guia(int $id, array $values): void
    {
        DB::table('guia')->where('id', $id)->update($values);
    }

    /**
     * Obtener los items (lote o partición) asociados a una guía con shape unificado.
     */
    public static function get_lotes_guia(int $idGuia): array
    {
        $sql = '
        SELECT
            lg.id,
            lg.id_guia,
            lg.id_guia AS id_guia_primer_tramo,
            lg.id_lote_mineral,
            lg.id_particion_lote_mineral,
            lg.created_at,
            lg.log_cambios,
            CASE
                WHEN lg.id_particion_lote_mineral IS NOT NULL THEN "PARTICION"
                ELSE "LOTE"
            END AS tipo_item,
            COALESCE(plm.correlativo, lm.correlativo) AS correlativo,
            lm.tipo_producto,
            lm.tipo_mineral,
            COALESCE(lg.peso_inicial, plm.peso_inicial, lm.peso_inicial) AS peso_inicial,
            COALESCE(lg.peso_final, plm.peso_final, lm.peso_final) AS peso_final,
            COALESCE(lg.peso_neto, plm.peso_neto, lm.peso_neto) AS peso_neto,
            COALESCE(plm.peso_inicial, lm.peso_inicial) AS balanza_peso_inicial,
            COALESCE(plm.peso_final, lm.peso_final) AS balanza_peso_final,
            COALESCE(plm.peso_neto, lm.peso_neto) AS balanza_peso_neto,
            COALESCE(tbp.id, tbl.id) AS id_ticket_balanza,
            COALESCE(tbp.correlativo, tbl.correlativo) AS ticket_correlativo
        FROM lote_guia lg
        LEFT JOIN lote_mineral lm ON lm.id = lg.id_lote_mineral
        LEFT JOIN particion_lote_mineral plm ON plm.id = lg.id_particion_lote_mineral
        '.TicketBalanzaData::join_activo_particion('plm.id', 'tbp').'
        '.TicketBalanzaData::join_activo_lote('lm.id', 'tbl').'
        WHERE lg.id_guia = :id_guia
        ORDER BY lg.id ASC
        ';

        $rows = DB::select($sql, ['id_guia' => $idGuia]);

        foreach ($rows as $row) {
            $row->id_guia = (int) $row->id_guia;
            $row->id_guia_primer_tramo = (int) $row->id_guia_primer_tramo;
            $row->id_lote_mineral = $row->id_lote_mineral !== null ? (int) $row->id_lote_mineral : null;
            $row->id_particion_lote_mineral = $row->id_particion_lote_mineral !== null ? (int) $row->id_particion_lote_mineral : null;
            $row->id_ticket_balanza = $row->id_ticket_balanza !== null ? (int) $row->id_ticket_balanza : null;
            $row->peso_inicial = $row->peso_inicial !== null ? (float) $row->peso_inicial : null;
            $row->peso_final = $row->peso_final !== null ? (float) $row->peso_final : null;
            $row->peso_neto = $row->peso_neto !== null ? (float) $row->peso_neto : null;
            $row->balanza_peso_inicial = $row->balanza_peso_inicial !== null ? (float) $row->balanza_peso_inicial : null;
            $row->balanza_peso_final = $row->balanza_peso_final !== null ? (float) $row->balanza_peso_final : null;
            $row->balanza_peso_neto = $row->balanza_peso_neto !== null ? (float) $row->balanza_peso_neto : null;
            $row->log_cambios = isset($row->log_cambios) ? json_decode($row->log_cambios, true) ?? [] : [];
        }

        return $rows;
    }

    /**
     * Filas crudas de `lote_guia` para una guía.
     */
    public static function get_lotes_guia_raw(int $idGuia): Collection
    {
        return DB::table('lote_guia')->where('id_guia', $idGuia)->get();
    }

    /**
     * Insertar múltiples filas en `lote_guia`.
     */
    public static function insert_lotes_guia(array $rows): void
    {
        DB::table('lote_guia')->insert($rows);
    }

    /**
     * Actualizar una fila de `lote_guia`.
     */
    public static function update_lote_guia(int $id, array $values): void
    {
        DB::table('lote_guia')->where('id', $id)->update($values);
    }

    /**
     * Eliminar una fila de `lote_guia`.
     */
    public static function delete_lote_guia(int $id): void
    {
        DB::table('lote_guia')->where('id', $id)->delete();
    }

    /**
     * Busca una fila existente de `lote_guia` para una guía e item dado.
     */
    public static function get_lote_guia_existente(int $idGuia, ?int $idLoteMineral, ?int $idParticion): ?object
    {
        return DB::table('lote_guia')
            ->where('id_guia', $idGuia)
            ->where(function ($q) use ($idLoteMineral, $idParticion) {
                if ($idParticion !== null) {
                    $q->where('id_particion_lote_mineral', $idParticion);
                } else {
                    $q->where('id_lote_mineral', $idLoteMineral)
                        ->whereNull('id_particion_lote_mineral');
                }
            })
            ->first();
    }

    /**
     * Verifica si un lote o partición ya está asociado a una guía.
     */
    public static function existe_lote_en_guia(int $idGuia, ?int $idLoteMineral, ?int $idParticion): bool
    {
        $query = DB::table('lote_guia')->where('id_guia', $idGuia);

        if ($idParticion !== null) {
            $query->where('id_particion_lote_mineral', $idParticion);
        } else {
            $query->where('id_lote_mineral', $idLoteMineral)
                ->whereNull('id_particion_lote_mineral');
        }

        return $query->exists();
    }

    /**
     * Obtener un lote_mineral crudo por id.
     */
    public static function get_lote_mineral_raw(int $id): ?object
    {
        return DB::table('lote_mineral')->where('id', $id)->first();
    }

    /**
     * Verificar si un lote_mineral existe y está activo.
     */
    public static function lote_mineral_activo_exists(int $id): bool
    {
        return DB::table('lote_mineral')
            ->where('id', $id)
            ->where('estado', EstadoBase::Activo->value)
            ->exists();
    }

    /**
     * Obtener una partición cruda por id.
     */
    public static function get_particion_raw(int $id): ?object
    {
        return DB::table('particion_lote_mineral')->where('id', $id)->first();
    }

    /**
     * Verificar si una partición existe y está activa.
     */
    public static function particion_activa_exists(int $id): bool
    {
        return DB::table('particion_lote_mineral')
            ->where('id', $id)
            ->where('estado', EstadoBase::Activo->value)
            ->exists();
    }

    /**
     * Obtener el proveedor minero heredado y correlativo de una partición.
     */
    public static function get_particion_con_proveedor(int $idParticion): ?object
    {
        return DB::table('particion_lote_mineral as plm')
            ->join('lote_mineral as lm', 'lm.id', '=', 'plm.id_lote_mineral')
            ->select('lm.id_proveedor_minero', 'plm.correlativo')
            ->where('plm.id', $idParticion)
            ->first();
    }

    /**
     * Obtener la razón social de un proveedor.
     */
    public static function get_proveedor_razon_social(int $idProveedor): ?string
    {
        $row = DB::table('proveedor')->select('razon_social')->where('id', $idProveedor)->first();

        return $row && $row->razon_social ? (string) $row->razon_social : null;
    }

    /**
     * Buscar guía activa duplicada por combinación exacta (remitente + transportista/sin_transportista).
     */
    public static function buscar_duplicado_combinacion(
        string $guiaRemitente,
        ?string $guiaTransportista,
        bool $sinGuiaTransportista,
        ?int $idExcluir = null
    ): ?object {
        $query = DB::table('guia')
            ->where('estado', EstadoBase::Activo->value)
            ->where('guia_remitente', $guiaRemitente);

        if ($sinGuiaTransportista || $guiaTransportista === null || trim($guiaTransportista) === '') {
            $query->where(function ($q) {
                $q->whereNull('guia_transportista')
                    ->orWhere('guia_transportista', '');
            });
        } else {
            $query->where('guia_transportista', $guiaTransportista);
        }

        if ($idExcluir !== null) {
            $query->where('id', '<>', $idExcluir);
        }

        return $query->first();
    }

    /**
     * Buscar guía activa duplicada por `guia_remitente`.
     */
    public static function buscar_duplicado_remitente(string $guiaRemitente, ?int $idExcluir = null): ?object
    {
        $query = DB::table('guia')
            ->where('estado', EstadoBase::Activo->value)
            ->where('guia_remitente', $guiaRemitente);

        if ($idExcluir !== null) {
            $query->where('id', '<>', $idExcluir);
        }

        return $query->first();
    }

    /**
     * Buscar guía activa duplicada por `guia_transportista`.
     */
    public static function buscar_duplicado_transportista(string $guiaTransportista, ?int $idExcluir = null): ?object
    {
        $query = DB::table('guia')
            ->where('estado', EstadoBase::Activo->value)
            ->where('guia_transportista', trim($guiaTransportista));

        if ($idExcluir !== null) {
            $query->where('id', '<>', $idExcluir);
        }

        return $query->first();
    }

    /**
     * Unidades (recepciones de unidad) que todavía tienen items de mineral,
     * proveedores, clientes o despachos pendientes de asociar a una guía.
     *
     * @return array<int, array{
     *     id: int,
     *     placa: ?string,
     *     fecha_hora_ingreso: ?string,
     *     tipo_ingreso: ?string,
     *     id_vehiculo: ?int,
     *     id_vehiculo_carreta: ?int,
     *     id_empresa_transporte: ?int,
     *     id_conductor: ?int,
     *     id_despacho: ?int,
     *     despacho_correlativo: ?string,
     *     despacho_id_empresa: ?int,
     *     despacho_id_cliente: ?int,
     *     despacho_cliente_razon_social: ?string,
     *     despacho_id_punto_destino: ?int,
     *     proveedores_pendientes: array<int, array{id_proveedor: int, razon_social: string, ruc: ?string}>,
     *     clientes_pendientes: array<int, array{id_cliente: int, razon_social: string, ruc: ?string}>
     * }>
     */
    public static function get_unidades_disponibles(?int $idSucursal = null): array
    {
        $sqlLotes = '
        SELECT DISTINCT
            r.id,
            v.placa,
            r.fecha_hora_ingreso
        FROM lote_mineral l
        INNER JOIN recepcion_unidad r ON r.id = l.id_recepcion_unidad
        INNER JOIN vehiculo v ON v.id = r.id_vehiculo
        LEFT JOIN lote_guia g ON g.id_lote_mineral = l.id
        WHERE l.tiene_particion = 0
          AND g.id IS NULL
          AND r.es_recepcion_ficticia = 0
        ';

        $sqlParticiones = '
        SELECT DISTINCT
            ru.id,
            v.placa,
            ru.fecha_hora_ingreso
        FROM particion_lote_mineral p
        INNER JOIN lote_mineral lm ON lm.id = p.id_lote_mineral
        '.LotesMineralDisponiblesData::join_unidad_particion_resuelta('p', 'unp').'
        INNER JOIN recepcion_unidad ru ON ru.id = unp.id_unidad_resuelta
        INNER JOIN vehiculo v ON v.id = ru.id_vehiculo
        LEFT JOIN lote_guia g ON g.id_particion_lote_mineral = p.id
        WHERE g.id IS NULL
        ';

        $sqlProveedores = '
        SELECT DISTINCT
            r.id,
            v.placa,
            COALESCE(r.fecha_hora_ingreso, r.fecha_estimada_llegada, r.created_at) AS fecha_hora_ingreso
        FROM recepcion_unidad r
        INNER JOIN proveedor_recepcion pr ON pr.id_recepcion_unidad = r.id
        LEFT JOIN vehiculo v ON v.id = r.id_vehiculo
        WHERE r.es_recepcion_ficticia = 0
          AND NOT EXISTS (
              SELECT 1
              FROM guia g
              WHERE g.id_recepcion_unidad = r.id
                AND g.emisor = \'Proveedor\'
                AND g.id_proveedor_emisor = pr.id_proveedor_minero
                AND (g.estado IS NULL OR g.estado <> :estado_eliminado_prov)
          )
        ';

        $sqlDespachos = '
        SELECT DISTINCT
            r.id,
            v.placa,
            COALESCE(r.fecha_hora_ingreso, r.fecha_estimada_llegada, r.created_at) AS fecha_hora_ingreso
        FROM recepcion_unidad r
        LEFT JOIN vehiculo v ON v.id = r.id_vehiculo
        WHERE r.es_recepcion_ficticia = 0
          AND r.tipo_ingreso = \'Despacho de Mineral\'
          AND NOT EXISTS (
              SELECT 1
              FROM guia g
              WHERE g.id_recepcion_unidad = r.id
                AND g.emisor = \'Empresa\'
                AND (g.estado IS NULL OR g.estado <> :estado_eliminado_desp)
          )
        ';

        $params = [
            'estado_eliminado_prov' => EstadoBase::Eliminado->value,
            'estado_eliminado_desp' => EstadoBase::Eliminado->value,
        ];

        $bloques = [$sqlLotes, $sqlParticiones];

        if ($idSucursal !== null) {
            $sqlLotes .= ' AND r.id_sucursal = :id_sucursal_lotes';
            $sqlParticiones .= ' AND ru.id_sucursal = :id_sucursal_particiones';
            $sqlProveedores .= ' AND r.id_sucursal = :id_sucursal_prov';
            $sqlDespachos .= ' AND r.id_sucursal = :id_sucursal_desp';
            $params['id_sucursal_lotes'] = $idSucursal;
            $params['id_sucursal_particiones'] = $idSucursal;
            $params['id_sucursal_prov'] = $idSucursal;
            $params['id_sucursal_desp'] = $idSucursal;
            $bloques = [$sqlLotes, $sqlParticiones];
        }

        $bloques[] = $sqlProveedores;
        $bloques[] = $sqlDespachos;

        if (Schema::hasTable('cliente_recepcion')) {
            $sqlClientes = '
            SELECT DISTINCT
                r.id,
                v.placa,
                COALESCE(r.fecha_hora_ingreso, r.fecha_estimada_llegada, r.created_at) AS fecha_hora_ingreso
            FROM recepcion_unidad r
            INNER JOIN cliente_recepcion cr ON cr.id_recepcion_unidad = r.id
            LEFT JOIN vehiculo v ON v.id = r.id_vehiculo
            WHERE r.es_recepcion_ficticia = 0
              AND NOT EXISTS (
                  SELECT 1
                  FROM guia g
                  WHERE g.id_recepcion_unidad = r.id
                    AND g.emisor = \'Cliente\'
                    AND g.id_cliente_emisor = cr.id_cliente
                    AND (g.estado IS NULL OR g.estado <> :estado_eliminado_cli)
              )
            ';
            $params['estado_eliminado_cli'] = EstadoBase::Eliminado->value;

            if ($idSucursal !== null) {
                $sqlClientes .= ' AND r.id_sucursal = :id_sucursal_cli';
                $params['id_sucursal_cli'] = $idSucursal;
            }

            $bloques[] = $sqlClientes;
        }

        $sql = 'SELECT * FROM ('.implode(' UNION ', $bloques).') AS u
                ORDER BY u.fecha_hora_ingreso DESC, u.id DESC';

        $rows = DB::select($sql, $params);

        $ids = [];
        $vistos = [];
        foreach ($rows as $row) {
            $id = (int) $row->id;
            if (isset($vistos[$id])) {
                continue;
            }
            $vistos[$id] = true;
            $ids[] = $id;
        }

        if ($ids === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));

        // 1. Datos de recepción, vehículo, transporte, conductor y despacho.
        $recepcionesRows = DB::select(
            "
            SELECT
                r.id,
                v.placa,
                r.tipo_ingreso,
                r.id_vehiculo,
                r.id_vehiculo_carreta,
                r.id_empresa_transporte,
                r.id_conductor,
                r.id_despacho,
                d.correlativo AS despacho_correlativo,
                d.id_empresa AS despacho_id_empresa,
                d.id_cliente AS despacho_id_cliente,
                dc.razon_social AS despacho_cliente_razon_social,
                d.id_punto_destino AS despacho_id_punto_destino,
                COALESCE(r.fecha_hora_ingreso, r.fecha_estimada_llegada, r.created_at) AS fecha_hora_ingreso
            FROM recepcion_unidad r
            LEFT JOIN vehiculo v ON v.id = r.id_vehiculo
            LEFT JOIN despacho d ON d.id = r.id_despacho
            LEFT JOIN cliente dc ON dc.id = d.id_cliente
            WHERE r.id IN ({$placeholders})
            ",
            $ids
        );

        $detallesPorId = [];
        foreach ($recepcionesRows as $r) {
            $detallesPorId[(int) $r->id] = $r;
        }

        // 2. Proveedores pendientes por unidad (proveedor_recepcion + lotes + particiones).
        $estadoEliminado = EstadoBase::Eliminado->value;
        $estadoActivo = EstadoBase::Activo->value;
        $proveedoresRows = DB::select(
            "
            SELECT DISTINCT
                pr.id_recepcion_unidad AS id_unidad,
                p.id AS id_proveedor,
                p.razon_social,
                p.ruc
            FROM proveedor_recepcion pr
            INNER JOIN proveedor p ON p.id = pr.id_proveedor_minero
            WHERE pr.id_recepcion_unidad IN ({$placeholders})
              AND NOT EXISTS (
                  SELECT 1
                  FROM guia g
                  WHERE g.id_recepcion_unidad = pr.id_recepcion_unidad
                    AND g.emisor = 'Proveedor'
                    AND g.id_proveedor_emisor = pr.id_proveedor_minero
                    AND (g.estado IS NULL OR g.estado <> ?)
              )
            UNION
            SELECT DISTINCT
                l.id_recepcion_unidad AS id_unidad,
                p.id AS id_proveedor,
                p.razon_social,
                p.ruc
            FROM lote_mineral l
            INNER JOIN proveedor p ON p.id = l.id_proveedor_minero
            LEFT JOIN lote_guia lg ON lg.id_lote_mineral = l.id
            WHERE l.id_recepcion_unidad IN ({$placeholders})
              AND l.tiene_particion = 0
              AND lg.id IS NULL
              AND (l.estado IS NULL OR l.estado = ?)
            UNION
            SELECT DISTINCT
                unp.id_unidad_resuelta AS id_unidad,
                p.id AS id_proveedor,
                p.razon_social,
                p.ruc
            FROM particion_lote_mineral pt
            INNER JOIN lote_mineral lm ON lm.id = pt.id_lote_mineral
            INNER JOIN proveedor p ON p.id = lm.id_proveedor_minero
            ".LotesMineralDisponiblesData::join_unidad_particion_resuelta('pt', 'unp')."
            LEFT JOIN lote_guia lg ON lg.id_particion_lote_mineral = pt.id
            WHERE unp.id_unidad_resuelta IN ({$placeholders})
              AND lg.id IS NULL
              AND (pt.estado IS NULL OR pt.estado = ?)
            ",
            array_merge($ids, [$estadoEliminado], $ids, [$estadoActivo], $ids, [$estadoActivo])
        );

        $proveedoresPorUnidad = [];
        foreach ($proveedoresRows as $pr) {
            $idU = (int) $pr->id_unidad;
            $idP = (int) $pr->id_proveedor;
            $proveedoresPorUnidad[$idU][$idP] = [
                'id_proveedor' => $idP,
                'razon_social' => (string) $pr->razon_social,
                'ruc' => $pr->ruc !== null ? (string) $pr->ruc : null,
            ];
        }

        // 3. Clientes pendientes por unidad (si existe la tabla cliente_recepcion).
        $clientesPorUnidad = [];
        if (Schema::hasTable('cliente_recepcion')) {
            $clientesRows = DB::select(
                "
                SELECT DISTINCT
                    cr.id_recepcion_unidad AS id_unidad,
                    c.id AS id_cliente,
                    c.razon_social,
                    c.ruc
                FROM cliente_recepcion cr
                INNER JOIN cliente c ON c.id = cr.id_cliente
                WHERE cr.id_recepcion_unidad IN ({$placeholders})
                  AND NOT EXISTS (
                      SELECT 1
                      FROM guia g
                      WHERE g.id_recepcion_unidad = cr.id_recepcion_unidad
                        AND g.emisor = 'Cliente'
                        AND g.id_cliente_emisor = cr.id_cliente
                        AND (g.estado IS NULL OR g.estado <> ?)
                  )
                ",
                array_merge($ids, [$estadoEliminado])
            );

            foreach ($clientesRows as $cr) {
                $idU = (int) $cr->id_unidad;
                $idC = (int) $cr->id_cliente;
                $clientesPorUnidad[$idU][$idC] = [
                    'id_cliente' => $idC,
                    'razon_social' => (string) $cr->razon_social,
                    'ruc' => $cr->ruc !== null ? (string) $cr->ruc : null,
                ];
            }
        }

        $unidades = [];
        foreach ($ids as $id) {
            $det = $detallesPorId[$id] ?? null;
            if (! $det) {
                continue;
            }

            $provs = array_values($proveedoresPorUnidad[$id] ?? []);
            usort($provs, static fn (array $a, array $b): int => strcasecmp($a['razon_social'], $b['razon_social']));

            $clis = array_values($clientesPorUnidad[$id] ?? []);
            usort($clis, static fn (array $a, array $b): int => strcasecmp($a['razon_social'], $b['razon_social']));

            $unidades[] = [
                'id' => $id,
                'placa' => $det->placa !== null ? (string) $det->placa : null,
                'fecha_hora_ingreso' => $det->fecha_hora_ingreso !== null ? (string) $det->fecha_hora_ingreso : null,
                'tipo_ingreso' => $det->tipo_ingreso !== null ? (string) $det->tipo_ingreso : null,
                'id_vehiculo' => $det->id_vehiculo !== null ? (int) $det->id_vehiculo : null,
                'id_vehiculo_carreta' => $det->id_vehiculo_carreta !== null ? (int) $det->id_vehiculo_carreta : null,
                'id_empresa_transporte' => $det->id_empresa_transporte !== null ? (int) $det->id_empresa_transporte : null,
                'id_conductor' => $det->id_conductor !== null ? (int) $det->id_conductor : null,
                'id_despacho' => $det->id_despacho !== null ? (int) $det->id_despacho : null,
                'despacho_correlativo' => $det->despacho_correlativo !== null ? (string) $det->despacho_correlativo : null,
                'despacho_id_empresa' => $det->despacho_id_empresa !== null ? (int) $det->despacho_id_empresa : null,
                'despacho_id_cliente' => $det->despacho_id_cliente !== null ? (int) $det->despacho_id_cliente : null,
                'despacho_cliente_razon_social' => $det->despacho_cliente_razon_social !== null ? (string) $det->despacho_cliente_razon_social : null,
                'despacho_id_punto_destino' => $det->despacho_id_punto_destino !== null ? (int) $det->despacho_id_punto_destino : null,
                'proveedores_pendientes' => $provs,
                'clientes_pendientes' => $clis,
            ];
        }

        return $unidades;
    }

    /**
     * Proveedores de una unidad que aún tienen mineral o guía pendiente de registrar.
     *
     * @return array<int, array{id_proveedor: int, razon_social: string, ruc: ?string}>
     */
    public static function get_proveedores_unidad(int $idUnidad): array
    {
        $proveedores = [];

        foreach (LotesMineralDisponiblesData::get_proveedores_carga_unidad_pendientes($idUnidad) as $item) {
            $proveedores[$item['id_proveedor']] = $item;
        }

        $rows = DB::select(
            '
            SELECT DISTINCT
                p.id AS id_proveedor,
                p.razon_social,
                p.ruc
            FROM proveedor_recepcion pr
            INNER JOIN proveedor p ON p.id = pr.id_proveedor_minero
            WHERE pr.id_recepcion_unidad = :id_unidad
              AND NOT EXISTS (
                  SELECT 1
                  FROM guia g
                  WHERE g.id_recepcion_unidad = pr.id_recepcion_unidad
                    AND g.emisor = \'Proveedor\'
                    AND g.id_proveedor_emisor = pr.id_proveedor_minero
                    AND (g.estado IS NULL OR g.estado <> :estado_eliminado)
              )
            ',
            [
                'id_unidad' => $idUnidad,
                'estado_eliminado' => EstadoBase::Eliminado->value,
            ]
        );

        foreach ($rows as $row) {
            $idProveedor = (int) $row->id_proveedor;
            if (! isset($proveedores[$idProveedor])) {
                $proveedores[$idProveedor] = [
                    'id_proveedor' => $idProveedor,
                    'razon_social' => (string) $row->razon_social,
                    'ruc' => $row->ruc !== null ? (string) $row->ruc : null,
                ];
            }
        }

        $resultado = array_values($proveedores);
        usort(
            $resultado,
            static fn (array $a, array $b): int => strcasecmp($a['razon_social'], $b['razon_social'])
        );

        return $resultado;
    }

    /**
     * Guías ACTIVAS de un proveedor dentro de una unidad.
     *
     * @return array<int, array{id: int}>
     */
    public static function get_guias_activas_unidad_proveedor(int $idUnidad, int $idProveedor, ?int $idExcluir = null): array
    {
        $sql = '
        SELECT DISTINCT
            g.id
        FROM guia g
        LEFT JOIN lote_guia lg ON lg.id_guia = g.id
        LEFT JOIN lote_mineral lm ON lm.id = lg.id_lote_mineral
        LEFT JOIN particion_lote_mineral plm ON plm.id = lg.id_particion_lote_mineral
        '.LotesMineralDisponiblesData::join_unidad_particion_resuelta('plm', 'unp', true).'
        WHERE g.estado = :estado_guia_activo
          AND g.id_proveedor_emisor = :id_proveedor
          AND (
              g.id_recepcion_unidad = :id_unidad_guia
              OR lm.id_recepcion_unidad = :id_unidad_lote
              OR unp.id_unidad_resuelta = :id_unidad_particion
          )
        ';

        $params = [
            'estado_guia_activo' => EstadoBase::Activo->value,
            'id_proveedor' => $idProveedor,
            'id_unidad_guia' => $idUnidad,
            'id_unidad_lote' => $idUnidad,
            'id_unidad_particion' => $idUnidad,
        ];

        if ($idExcluir !== null) {
            $sql .= ' AND g.id <> :id_excluir';
            $params['id_excluir'] = $idExcluir;
        }

        $rows = DB::select($sql, $params);

        $guias = [];
        foreach ($rows as $row) {
            $guias[] = ['id' => (int) $row->id];
        }

        return $guias;
    }

    /**
     * Obtener metadatos para los filtros de la página (proveedores según sucursal).
     */
    public static function get_filtros_metadata(int $idSucursal): array
    {
        $proveedores = DB::select('
            SELECT DISTINCT p.id, p.razon_social
            FROM guia g
            INNER JOIN recepcion_unidad ru ON ru.id = g.id_recepcion_unidad
            INNER JOIN proveedor p ON p.id = g.id_proveedor_emisor
            WHERE ru.id_sucursal = :id_sucursal
            ORDER BY p.razon_social ASC
        ', ['id_sucursal' => $idSucursal]);

        return [
            'proveedores' => $proveedores,
        ];
    }
}
