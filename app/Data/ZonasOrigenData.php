<?php

namespace App\Data;

/**
 * La tabla `zona_origen` fue eliminada en `bdFaberoDev` y reemplazada por
 * `punto_guia` (puntos de origen/destino por proveedor o cliente).
 */
class ZonasOrigenData
{
    /**
     * Obtener listado vacío por compatibilidad con rutas legacy.
     *
     * @return array<int, object>
     */
    public static function get_zonas_origen(): array
    {
        return [];
    }
}
