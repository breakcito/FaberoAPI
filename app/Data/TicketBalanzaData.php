<?php

namespace App\Data;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Helper centralizado para consultar y vincular tickets de balanza desde
 * `ticket_balanza` (`id_lote_mineral`, `id_particion_lote_mineral`,
 * `id_distribucion_detalle`, `esta_anulado`).
 *
 * Las columnas `id_ticket_balanza` fueron eliminadas de `lote_mineral`,
 * `particion_lote_mineral` y `distribucion_detalle`.
 */
class TicketBalanzaData
{
    public static function has_esta_anulado(): bool
    {
        return Schema::hasColumn('ticket_balanza', 'esta_anulado');
    }

    /**
     * Condición SQL adicional para excluir tickets anulados si la columna existe.
     */
    public static function condicion_activo(string $alias = 'tb'): string
    {
        if (! self::has_esta_anulado()) {
            return '';
        }

        return " AND ({$alias}.esta_anulado = 0 OR {$alias}.esta_anulado IS NULL)";
    }

    /**
     * LEFT JOIN 1:1 al ticket de balanza activo más reciente de un lote.
     */
    public static function join_activo_lote(string $loteIdExpr, string $alias = 'tb'): string
    {
        $subAlias = $alias.'_sub';
        $condActivo = self::condicion_activo($subAlias);

        return "LEFT JOIN ticket_balanza {$alias} ON {$alias}.id = (
            SELECT {$subAlias}.id
            FROM ticket_balanza {$subAlias}
            WHERE {$subAlias}.id_lote_mineral = {$loteIdExpr}{$condActivo}
            ORDER BY {$subAlias}.id DESC
            LIMIT 1
        )";
    }

    /**
     * LEFT JOIN 1:1 al ticket de balanza activo más reciente de una partición.
     */
    public static function join_activo_particion(string $particionIdExpr, string $alias = 'tb'): string
    {
        $subAlias = $alias.'_sub';
        $condActivo = self::condicion_activo($subAlias);

        return "LEFT JOIN ticket_balanza {$alias} ON {$alias}.id = (
            SELECT {$subAlias}.id
            FROM ticket_balanza {$subAlias}
            WHERE {$subAlias}.id_particion_lote_mineral = {$particionIdExpr}{$condActivo}
            ORDER BY {$subAlias}.id DESC
            LIMIT 1
        )";
    }

    /**
     * LEFT JOIN 1:1 al ticket de balanza activo más reciente de un detalle de distribución.
     */
    public static function join_activo_distribucion_detalle(string $detalleIdExpr, string $alias = 'tb'): string
    {
        $subAlias = $alias.'_sub';
        $condActivo = self::condicion_activo($subAlias);

        return "LEFT JOIN ticket_balanza {$alias} ON {$alias}.id = (
            SELECT {$subAlias}.id
            FROM ticket_balanza {$subAlias}
            WHERE {$subAlias}.id_distribucion_detalle = {$detalleIdExpr}{$condActivo}
            ORDER BY {$subAlias}.id DESC
            LIMIT 1
        )";
    }

    public static function get_activo_lote(int $idLote, bool $forUpdate = false): ?object
    {
        $query = DB::table('ticket_balanza')
            ->where('id_lote_mineral', $idLote);

        if (self::has_esta_anulado()) {
            $query->where(static function ($q): void {
                $q->where('esta_anulado', 0)->orWhereNull('esta_anulado');
            });
        }

        $query->orderByDesc('id');

        if ($forUpdate) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    public static function get_activo_particion(int $idParticion, bool $forUpdate = false): ?object
    {
        $query = DB::table('ticket_balanza')
            ->where('id_particion_lote_mineral', $idParticion);

        if (self::has_esta_anulado()) {
            $query->where(static function ($q): void {
                $q->where('esta_anulado', 0)->orWhereNull('esta_anulado');
            });
        }

        $query->orderByDesc('id');

        if ($forUpdate) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    public static function get_activo_distribucion_detalle(int $idDetalle, bool $forUpdate = false): ?object
    {
        $query = DB::table('ticket_balanza')
            ->where('id_distribucion_detalle', $idDetalle);

        if (self::has_esta_anulado()) {
            $query->where(static function ($q): void {
                $q->where('esta_anulado', 0)->orWhereNull('esta_anulado');
            });
        }

        $query->orderByDesc('id');

        if ($forUpdate) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    public static function exists_activo_lote(int $idLote): bool
    {
        return self::get_activo_lote($idLote) !== null;
    }

    public static function exists_activo_particion(int $idParticion): bool
    {
        return self::get_activo_particion($idParticion) !== null;
    }

    public static function exists_activo_distribucion_detalle(int $idDetalle): bool
    {
        return self::get_activo_distribucion_detalle($idDetalle) !== null;
    }

    /**
     * Reasigna un ticket existente desde un lote padre hacia una partición (ej. partición A).
     */
    public static function reasignar_ticket_a_particion(int $idTicket, int $idParticion): void
    {
        DB::table('ticket_balanza')
            ->where('id', $idTicket)
            ->update([
                'id_lote_mineral' => null,
                'id_particion_lote_mineral' => $idParticion,
            ]);
    }

    /**
     * Reasigna un ticket existente hacia un nuevo detalle de distribución.
     */
    public static function reasignar_ticket_a_distribucion_detalle(int $idTicket, int $idDetalle): void
    {
        DB::table('ticket_balanza')
            ->where('id', $idTicket)
            ->update([
                'id_distribucion_detalle' => $idDetalle,
            ]);
    }
}
