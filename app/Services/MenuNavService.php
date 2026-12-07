<?php

namespace App\Services;

use App\Data\AccesoUsuarioData;
use App\Data\MenuNavData;
use App\Shared\Enums\_Generic\NivelAcceso;
use App\Shared\Responses\ApiResponse;

class MenuNavService
{
    /**
     * Construye el árbol de navegación. Cada nivel expone su `path` y
     * `es_desplegable` para que el frontend decida si es hoja (Link directo)
     * o contenedor (expandible). No se concatenan paths: la URL es
     * `/${path}` siempre al nivel del nodo hoja.
     *
     * Cada nodo además trae su `nivel_acceso` (Visor | Editor) según lo
     * registrado en `acceso_usuario` para ese usuario. Si el usuario no tiene
     * fila para el nodo, manda el nivel por defecto: `Visor`.
     */
    public static function get_menu_navegacion(int $idRol, int $idUsuario = 0): array
    {
        $arbol = self::construir_arbol($idRol);

        if (empty($arbol)) {
            return ApiResponse::success([]);
        }

        $accesos = AccesoUsuarioData::get_mapa_accesos($idUsuario);
        $porDefecto = NivelAcceso::porDefecto()->value;

        $nivelDe = function (string $tipo, int $id) use ($accesos, $porDefecto): string {
            return $accesos[$tipo.':'.$id] ?? $porDefecto;
        };

        foreach ($arbol as &$menu) {
            $menu['nivel_acceso'] = $nivelDe('menu', (int) $menu['id_menu']);

            foreach ($menu['submenus'] as &$submenu) {
                $submenu['nivel_acceso'] = $nivelDe('submenu', (int) $submenu['id_submenu']);

                foreach ($submenu['modulos'] as &$modulo) {
                    $modulo['nivel_acceso'] = $nivelDe('modulo', (int) $modulo['id_modulo']);
                }
                unset($modulo);
            }
            unset($submenu);
        }
        unset($menu);

        return ApiResponse::success($arbol);
    }

    /**
     * Nivel de acceso del usuario por ruta: {'/cuentas': 'Editor', ...}.
     *
     * Es el mapa que usa el frontend para saber si la vista actual permite
     * escribir. Las rutas sin entrada usan el nivel por defecto.
     *
     * @return array<string, string>
     */
    public static function get_niveles_por_path(int $idRol, int $idUsuario = 0): array
    {
        $arbol = self::construir_arbol($idRol);

        $accesos = AccesoUsuarioData::get_mapa_accesos($idUsuario);
        $porDefecto = NivelAcceso::porDefecto()->value;

        $niveles = [];
        foreach ($arbol as $menu) {
            if ($menu['path']) {
                $niveles['/'.$menu['path']] = $accesos['menu:'.(int) $menu['id_menu']] ?? $porDefecto;
            }

            foreach ($menu['submenus'] as $submenu) {
                if ($submenu['path']) {
                    $niveles['/'.$submenu['path']] = $accesos['submenu:'.(int) $submenu['id_submenu']] ?? $porDefecto;
                }

                foreach ($submenu['modulos'] as $modulo) {
                    $niveles['/'.$modulo['path']] = $accesos['modulo:'.(int) $modulo['id_modulo']] ?? $porDefecto;
                }
            }
        }

        return $niveles;
    }

    /**
     * Árbol menu -> submenu -> modulo de las vistas que el rol puede ver.
     */
    private static function construir_arbol(int $idRol): array
    {
        $menus = MenuNavData::get_menus_by_rol($idRol);
        if (empty($menus)) {
            return [];
        }

        $idsMenus = array_column($menus, 'id_menu');
        $todosLosSubmenus = MenuNavData::get_submenus_by_rol_and_menus($idRol, $idsMenus);
        $idsSubmenus = array_column($todosLosSubmenus, 'id_submenu');
        $todosLosModulos = ! empty($idsSubmenus)
            ? MenuNavData::get_modulos_by_rol_and_submenus($idRol, $idsSubmenus)
            : [];

        $modulosAgrupados = [];
        foreach ($todosLosModulos as $mod) {
            $modulosAgrupados[$mod->id_submenu][] = $mod;
        }

        $submenusAgrupados = [];
        foreach ($todosLosSubmenus as $sub) {
            $submenusAgrupados[$sub->id_menu][] = $sub;
        }

        $estructura = [];
        foreach ($menus as $menu) {
            $submenusData = [];
            $misSubmenus = $submenusAgrupados[$menu->id_menu] ?? [];

            foreach ($misSubmenus as $sub) {
                $misModulos = $modulosAgrupados[$sub->id_submenu] ?? [];
                $submenusData[] = [
                    'id_submenu'     => (int) $sub->id_submenu,
                    'nombre'         => $sub->nombre,
                    // Si es contenedor, path es irrelevante: lo dejamos en null
                    'path'           => $sub->es_desplegable ? null : $sub->path,
                    'es_desplegable' => (bool) $sub->es_desplegable,
                    'modulos'        => array_map(fn($m) => [
                        'id_modulo'       => (int) $m->id_modulo,
                        'nombre'          => $m->nombre,
                        'path'            => $m->path,
                        'es_desplegable'  => (bool) $m->es_desplegable,
                    ], $misModulos),
                ];
            }

            $estructura[] = [
                'id_menu'        => (int) $menu->id_menu,
                'nombre'         => $menu->nombre,
                // Si es contenedor, path es irrelevante: lo dejamos en null
                'path'           => $menu->es_desplegable ? null : $menu->path,
                'es_desplegable' => (bool) $menu->es_desplegable,
                'submenus'       => $submenusData,
            ];
        }

        return $estructura;
    }
}
