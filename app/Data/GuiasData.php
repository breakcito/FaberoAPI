<?php

namespace App\Data;

use App\Shared\Enums\_Generic\EstadoBase;
use Illuminate\Support\Facades\DB;

/**
 * Resolución de las guías (remitente / transportista) que debe mostrar un
 * Ticket de Balanza sobre la tabla unificada `guia`.
 *
 *  - **RECEPCIÓN** (`momento = 'Entrada'`): enlazada por `lote_guia.id_guia`
 *    (partición o lote padre) o directamente por `guia.id_recepcion_unidad`.
 *
 *  - **DESPACHO** (`momento = 'Salida'`): enlazada por
 *    `guia.id_recepcion_unidad` (la unidad de recepción asociada al despacho en
 *    `distribucion_detalle.id_recepcion_unidad`).
 */
class GuiasData
{
    /**
     * Ticket de RECEPCIÓN: las guías salen de la tabla unificada `guia`.
     *
     * Orden de resolución:
     *   1. Guía enlazada a la partición (`lote_guia.id_guia`).
     *   2. Guía enlazada al lote padre (`lote_guia.id_guia`).
     *   3. Guía de la unidad de recepción (`momento = 'Entrada'`).
     *   4. Cualquier guía activa de la unidad de recepción.
     *
     * @param  object  $item  Fila del ticket (se modifica in situ).
     */
    public static function aplicar_guia_recepcion(
        object $item,
        int $idLote,
        ?int $idParticion = null
    ): void {
        $guia = null;

        if ($idParticion !== null) {
            $guia = self::get_guia_por_particion($idParticion);
        }
        if ($guia === null) {
            $guia = self::get_guia_por_lote($idLote);
        }
        if ($guia === null) {
            $idUnidad = self::get_id_recepcion_unidad($idLote, $idParticion);
            if ($idUnidad !== null) {
                $guia = self::get_guia_por_recepcion($idUnidad, 'Entrada')
                    ?? self::get_guia_por_recepcion($idUnidad);
            }
        }

        if ($guia === null) {
            $item->guia_remision = null;
            $item->guia_transporte = null;

            return;
        }

        $item->guia_remision = $guia['guia_remitente'];
        $item->guia_transporte = $guia['sin_guia_transportista']
            ? null
            : $guia['guia_transportista'];
    }

    /**
     * Ticket de DESPACHO: las guías salen de la tabla unificada `guia`.
     *
     * Orden de resolución:
     *   1. Guía de la unidad de recepción del despacho (`momento = 'Salida'`).
     *   2. Última guía de despacho del lote vía `distribucion_detalle.id_recepcion_unidad`.
     *   3. Guía de ingreso del lote (`lote_guia.id_guia`).
     *
     * @param  object  $item  Fila del ticket (se modifica in situ).
     */
    public static function aplicar_guia_despacho(
        object $item,
        int $idLote,
        ?int $idRecepcionUnidad = null
    ): void {
        $guia = null;

        if ($idRecepcionUnidad !== null) {
            $guia = self::get_guia_por_recepcion($idRecepcionUnidad, 'Salida');
        }
        if ($guia === null) {
            $guia = self::get_guia_salida_por_lote($idLote);
        }
        if ($guia === null) {
            $guia = self::get_guia_por_lote($idLote);
        }

        if ($guia === null) {
            $item->guia_remision = null;
            $item->guia_transporte = null;

            return;
        }

        $item->guia_remision = $guia['guia_remitente'];
        $item->guia_transporte = $guia['sin_guia_transportista']
            ? null
            : $guia['guia_transportista'];
    }

    /**
     * Unidad de recepción donde se pesó el lote o la partición.
     */
    public static function get_id_recepcion_unidad(
        int $idLote,
        ?int $idParticion = null
    ): ?int {
        if ($idParticion !== null) {
            $id = DB::table('particion_lote_mineral')
                ->where('id', $idParticion)
                ->value('id_recepcion_unidad');

            if ($id !== null) {
                return (int) $id;
            }
        }

        $id = DB::table('lote_mineral')
            ->where('id', $idLote)
            ->value('id_recepcion_unidad');

        return $id !== null ? (int) $id : null;
    }

    /**
     * Guía enlazada a una partición (`lote_guia.id_guia`).
     *
     * @return array{id: int, guia_remitente: string|null, guia_transportista: string|null, sin_guia_transportista: bool}|null
     */
    public static function get_guia_por_particion(int $idParticion): ?array
    {
        $row = DB::selectOne(
            'SELECT gui.id AS id,
                    gui.guia_remitente AS guia_remitente,
                    gui.guia_transportista AS guia_transportista,
                    gui.sin_guia_transportista AS sin_guia_transportista
             FROM guia gui
             INNER JOIN lote_guia lg ON lg.id_guia = gui.id
             WHERE (gui.estado IS NULL OR gui.estado <> :estado_eliminado)
               AND lg.id_particion_lote_mineral = :id_particion
             ORDER BY gui.id ASC
             LIMIT 1',
            [
                'estado_eliminado' => EstadoBase::Eliminado->value,
                'id_particion' => $idParticion,
            ]
        );

        return $row ? self::map_guia($row) : null;
    }

    /**
     * Guía enlazada a un lote (`lote_guia.id_guia`).
     *
     * @return array{id: int, guia_remitente: string|null, guia_transportista: string|null, sin_guia_transportista: bool}|null
     */
    public static function get_guia_por_lote(int $idLote): ?array
    {
        $row = DB::selectOne(
            'SELECT gui.id AS id,
                    gui.guia_remitente AS guia_remitente,
                    gui.guia_transportista AS guia_transportista,
                    gui.sin_guia_transportista AS sin_guia_transportista
             FROM guia gui
             INNER JOIN lote_guia lg ON lg.id_guia = gui.id
             WHERE (gui.estado IS NULL OR gui.estado <> :estado_eliminado)
               AND lg.id_lote_mineral = :id_lote
             ORDER BY gui.id ASC
             LIMIT 1',
            [
                'estado_eliminado' => EstadoBase::Eliminado->value,
                'id_lote' => $idLote,
            ]
        );

        return $row ? self::map_guia($row) : null;
    }

    /**
     * Guía registrada para una unidad de recepción, opcionalmente filtrada por momento.
     *
     * @return array{id: int, guia_remitente: string|null, guia_transportista: string|null, sin_guia_transportista: bool}|null
     */
    public static function get_guia_por_recepcion(int $idRecepcionUnidad, ?string $momento = null): ?array
    {
        $sql = 'SELECT gui.id AS id,
                       gui.guia_remitente AS guia_remitente,
                       gui.guia_transportista AS guia_transportista,
                       gui.sin_guia_transportista AS sin_guia_transportista
                FROM guia gui
                WHERE (gui.estado IS NULL OR gui.estado <> :estado_eliminado)
                  AND gui.id_recepcion_unidad = :id_recepcion';

        $params = [
            'estado_eliminado' => EstadoBase::Eliminado->value,
            'id_recepcion' => $idRecepcionUnidad,
        ];

        if ($momento !== null) {
            $sql .= ' AND gui.momento = :momento';
            $params['momento'] = $momento;
        }

        $sql .= ' ORDER BY gui.id ASC LIMIT 1';

        $row = DB::selectOne($sql, $params);

        return $row ? self::map_guia($row) : null;
    }

    /**
     * Última guía de salida del despacho de un lote.
     *
     * @return array{id: int, guia_remitente: string|null, guia_transportista: string|null, sin_guia_transportista: bool}|null
     */
    public static function get_guia_salida_por_lote(int $idLote): ?array
    {
        $row = DB::selectOne(
            'SELECT gui.id AS id,
                    gui.guia_remitente AS guia_remitente,
                    gui.guia_transportista AS guia_transportista,
                    gui.sin_guia_transportista AS sin_guia_transportista
             FROM distribucion_detalle ddt
             INNER JOIN despacho_detalle dd ON dd.id = ddt.id_despacho_detalle
             INNER JOIN guia gui ON gui.id_recepcion_unidad = ddt.id_recepcion_unidad
             WHERE dd.id_lote_mineral = :id_lote
               AND gui.momento = :momento_salida
               AND (gui.estado IS NULL OR gui.estado <> :estado_eliminado)
             ORDER BY gui.created_at DESC, gui.id DESC
             LIMIT 1',
            [
                'id_lote' => $idLote,
                'momento_salida' => 'Salida',
                'estado_eliminado' => EstadoBase::Eliminado->value,
            ]
        );

        return $row ? self::map_guia($row) : null;
    }

    // =========================================================================
    // Aliases de compatibilidad temporal mientras se migran los demás módulos
    // =========================================================================

    /**
     * @return array{id: int, guia_remitente: string|null, guia_transportista: string|null, sin_guia_transportista: bool}|null
     */
    public static function get_guia_primer_tramo_por_particion(int $idParticion): ?array
    {
        return self::get_guia_por_particion($idParticion);
    }

    /**
     * @return array{id: int, guia_remitente: string|null, guia_transportista: string|null, sin_guia_transportista: bool}|null
     */
    public static function get_guia_primer_tramo_por_lote(int $idLote): ?array
    {
        return self::get_guia_por_lote($idLote);
    }

    /**
     * @return array{id: int, guia_remitente: string|null, guia_transportista: string|null, sin_guia_transportista: bool}|null
     */
    public static function get_guia_primer_tramo_por_recepcion(int $idRecepcionUnidad): ?array
    {
        return self::get_guia_por_recepcion($idRecepcionUnidad, 'Entrada')
            ?? self::get_guia_por_recepcion($idRecepcionUnidad);
    }

    /**
     * @return array{id: int, guia_remitente: string|null, guia_transportista: string|null, sin_guia_transportista: bool}|null
     */
    public static function get_guia_de_la_recepcion(int $idRecepcionUnidad): ?array
    {
        return self::get_guia_por_recepcion($idRecepcionUnidad);
    }

    /**
     * @return array{id: int, guia_remitente: string|null, guia_transportista: string|null, sin_guia_transportista: bool}|null
     */
    public static function get_guia_segundo_tramo_por_lote(int $idLote): ?array
    {
        return self::get_guia_salida_por_lote($idLote);
    }

    /**
     * @return array{id: int, guia_remitente: string|null, guia_transportista: string|null, sin_guia_transportista: bool}|null
     */
    public static function get_guia_segundo_tramo_por_distribucion(int $idRecepcionUnidad): ?array
    {
        return self::get_guia_por_recepcion($idRecepcionUnidad, 'Salida');
    }

    /**
     * @return array{id: int, guia_remitente: string|null, guia_transportista: string|null, sin_guia_transportista: bool}
     */
    private static function map_guia(object $row): array
    {
        return [
            'id' => (int) $row->id,
            'guia_remitente' => $row->guia_remitente !== null ? (string) $row->guia_remitente : null,
            'guia_transportista' => $row->guia_transportista !== null ? (string) $row->guia_transportista : null,
            'sin_guia_transportista' => (bool) $row->sin_guia_transportista,
        ];
    }
}
