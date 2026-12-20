<?php

namespace App\Services;

use App\Data\ZonasOrigenData;
use App\Shared\Responses\ApiResponse;

/**
 * Servicio mantenido por compatibilidad de rutas legacy.
 * `zona_origen` fue reemplazado por `punto_guia`.
 */
class ZonasOrigenService
{
    /**
     * Obtener todas las zonas de origen (catálogo deprecado).
     */
    public static function get_zonas_origen(): array
    {
        $data = ZonasOrigenData::get_zonas_origen();

        return ApiResponse::success($data, 'Zonas de origen reemplazadas por puntos de guía');
    }

    /**
     * Creación deshabilitada: usar puntos de guía del proveedor o cliente.
     */
    public static function crear_zona_origen(string $nombre): array
    {
        return ApiResponse::error(
            'El catálogo de zonas de origen fue reemplazado por puntos de guía.'
        );
    }
}
