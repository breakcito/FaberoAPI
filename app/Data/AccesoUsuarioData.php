<?php

namespace App\Data;

use Illuminate\Support\Facades\DB;

class AccesoUsuarioData
{
    /**
     * Accesos de un usuario, normalizados a [{tipo, id, nivel_acceso}, ...].
     *
     * @return array<int, array{tipo: string, id: int, nivel_acceso: string}>
     */
    public static function get_accesos_usuario(int $id_usuario): array
    {
        $rows = DB::table('acceso_usuario')
            ->where('id_usuario', $id_usuario)
            ->get(['id_menu', 'id_submodulo', 'id_modulo', 'nivel_acceso']);

        $out = [];
        foreach ($rows as $row) {
            if ($row->id_menu) {
                $out[] = ['tipo' => 'menu', 'id' => (int) $row->id_menu, 'nivel_acceso' => $row->nivel_acceso];
            } elseif ($row->id_submodulo) {
                $out[] = ['tipo' => 'submenu', 'id' => (int) $row->id_submodulo, 'nivel_acceso' => $row->nivel_acceso];
            } elseif ($row->id_modulo) {
                $out[] = ['tipo' => 'modulo', 'id' => (int) $row->id_modulo, 'nivel_acceso' => $row->nivel_acceso];
            }
        }

        return $out;
    }

    /**
     * Mapa de accesos de un usuario: 'menu:1' => 'Visor', 'modulo:9' => 'Editor'.
     *
     * @return array<string, string>
     */
    public static function get_mapa_accesos(int $id_usuario): array
    {
        $mapa = [];
        foreach (self::get_accesos_usuario($id_usuario) as $acceso) {
            $mapa[$acceso['tipo'].':'.$acceso['id']] = (string) $acceso['nivel_acceso'];
        }

        return $mapa;
    }

    /**
     * Hojas del árbol de navegación (las "vistas"): menus hoja, submenus hoja
     * y modulos. Es el universo completo sobre el que se resuelve el nivel de
     * acceso de un usuario.
     *
     * @return array<int, array{tipo: string, id: int}>
     */
    public static function get_hojas_del_arbol(): array
    {
        $hojas = [];

        $menus = DB::table('menu')
            ->where('estado', 'Activo')
            ->where('es_desplegable', 0)
            ->get(['id']);
        foreach ($menus as $menu) {
            $hojas[] = ['tipo' => 'menu', 'id' => (int) $menu->id];
        }

        $submenus = DB::table('submenu')
            ->where('estado', 'Activo')
            ->where('es_desplegable', 0)
            ->get(['id']);
        foreach ($submenus as $submenu) {
            $hojas[] = ['tipo' => 'submenu', 'id' => (int) $submenu->id];
        }

        $modulos = DB::table('modulo')
            ->where('estado', 'Activo')
            ->get(['id']);
        foreach ($modulos as $modulo) {
            $hojas[] = ['tipo' => 'modulo', 'id' => (int) $modulo->id];
        }

        return $hojas;
    }

    /**
     * El nodo del árbol existe.
     */
    public static function nodo_existe(string $tipo_nodo, int $id): bool
    {
        $tabla = match ($tipo_nodo) {
            'menu' => 'menu',
            'submenu' => 'submenu',
            'modulo' => 'modulo',
            default => null,
        };

        if ($tabla === null) {
            return false;
        }

        return DB::table($tabla)->where('id', $id)->exists();
    }

    /**
     * Reemplaza por completo los accesos de un usuario.
     *
     * @param  array<int, array{tipo: string, id: int, nivel_acceso: string}>  $accesos
     */
    public static function reemplazar_accesos(int $id_usuario, array $accesos): void
    {
        DB::table('acceso_usuario')->where('id_usuario', $id_usuario)->delete();

        if (empty($accesos)) {
            return;
        }

        $filas = [];
        foreach ($accesos as $acceso) {
            $filas[] = [
                'id_usuario' => $id_usuario,
                'id_menu' => $acceso['tipo'] === 'menu' ? $acceso['id'] : null,
                'id_submodulo' => $acceso['tipo'] === 'submenu' ? $acceso['id'] : null,
                'id_modulo' => $acceso['tipo'] === 'modulo' ? $acceso['id'] : null,
                'nivel_acceso' => $acceso['nivel_acceso'],
            ];
        }

        DB::table('acceso_usuario')->insert($filas);
    }
}
