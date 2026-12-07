<?php

namespace App\Shared\Enums\_Generic;

/**
 * Catálogo de permisos específicos por usuario.
 *
 * Se aplican ENCIMA de los permisos por rol (menu / submenu / modulo de
 * `modulo_rol`). `usuario.permisos` guarda SOLO la lista de códigos
 * concedidos: `["ver_dashboard"]`.
 *
 * La regla es de lista blanca: si el código está en la lista del usuario,
 * tiene el acceso; si no está, NO lo tiene. Un permiso nuevo que se añada
 * al catálogo no se concede a nadie hasta que se asigne explícitamente, así
 * no hay que reescribir las filas de todos los usuarios.
 */
enum CodigoPermiso: string
{
    case VerDashboard = 'ver_dashboard';

    /**
     * Etiqueta visible del permiso.
     */
    public function nombre(): string
    {
        return match ($this) {
            self::VerDashboard => 'Ver Dashboard',
        };
    }

    /**
     * Agrupación para presentar el catálogo en la UI.
     */
    public function grupo(): string
    {
        return match ($this) {
            self::VerDashboard => 'Indicadores',
        };
    }

    /**
     * Catálogo completo para la UI: [{codigo, nombre, grupo}, ...]
     *
     * @return array<int, array{codigo: string, nombre: string, grupo: string}>
     */
    public static function catalogo(): array
    {
        return array_map(
            fn (self $caso) => [
                'codigo' => $caso->value,
                'nombre' => $caso->nombre(),
                'grupo' => $caso->grupo(),
            ],
            self::cases()
        );
    }

    /**
     * Normaliza la lista recibida a los códigos válidos del catálogo,
     * sin duplicados y en el orden del catálogo.
     *
     * @param  array<int, mixed>  $permisos
     * @return array<int, string>
     */
    public static function normalizar(array $permisos): array
    {
        $normalizado = [];
        foreach (self::cases() as $caso) {
            if (in_array($caso->value, $permisos, true)) {
                $normalizado[] = $caso->value;
            }
        }

        return $normalizado;
    }

    /**
     * Indica si un permiso está concedido (lista blanca).
     *
     * @param  array<int, string>  $permisos
     */
    public static function permitido(array $permisos, self $codigo): bool
    {
        return in_array($codigo->value, $permisos, true);
    }

    /**
     * Decodifica el JSON crudo de `usuario.permisos` a la lista de códigos.
     *
     * @return array<int, string>
     */
    public static function decodificar(mixed $json): array
    {
        if (is_string($json)) {
            $json = json_decode($json, true);
        }

        if (! is_array($json)) {
            return [];
        }

        return self::normalizar($json);
    }
}
