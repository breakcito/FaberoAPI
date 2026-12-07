<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Nivel de acceso de cada usuario por cada vista del sistema
 * (menu, submenu o modulo). Vive en `acceso_usuario`.
 *
 * Cada fila tiene EXACTAMENTE una FK de nodo, igual que `modulo_rol`.
 * `nivel_acceso` es un enum: Visor | Editor.
 */
class AccesoUsuario extends Model
{
    protected $table = 'acceso_usuario';

    public $timestamps = false;

    protected $primaryKey = 'id';

    protected $fillable = [
        'id_usuario', // el usuario con ese acceso
        // vistas del sistema por jerarquia
        'id_menu',
        'id_submodulo',
        'id_modulo',
        //
        'nivel_acceso', // enum: Visor | Editor
    ];

    /**
     * Columna que guarda la FK del nodo segun su tipo.
     */
    public static function columna_nodo(string $tipo_nodo): string
    {
        return match ($tipo_nodo) {
            'menu' => 'id_menu',
            'submenu' => 'id_submodulo',
            'modulo' => 'id_modulo',
            default => throw new \InvalidArgumentException('tipo_nodo debe ser menu|submenu|modulo'),
        };
    }

    /**
     * Nivel de acceso de un usuario sobre un nodo (null si no tiene fila).
     */
    public static function nivel_de(int $id_usuario, string $tipo_nodo, int $id): ?string
    {
        $nivel = self::where('id_usuario', $id_usuario)
            ->where(self::columna_nodo($tipo_nodo), $id)
            ->value('nivel_acceso');

        return $nivel !== null ? (string) $nivel : null;
    }

    /**
     * Limpia los accesos de un nodo del arbol y de sus descendientes.
     * - menu    -> acceso directo + submenus + modulos de esos submenus
     * - submenu -> acceso directo + modulos hijos
     * - modulo  -> acceso directo
     */
    public static function limpiar_de_nodo(string $tipo_nodo, int $id): int
    {
        return match ($tipo_nodo) {
            'menu' => self::limpiar_de_menu($id),
            'submenu' => self::limpiar_de_submenu($id),
            'modulo' => self::where('id_modulo', $id)->delete(),
            default => 0,
        };
    }

    public static function limpiar_de_menu(int $id_menu): int
    {
        $borrados = self::where('id_menu', $id_menu)->delete();

        $borrados += self::whereIn('id_submodulo', function ($q) use ($id_menu) {
            $q->select('id')->from('submenu')->where('id_menu', $id_menu);
        })->delete();

        $borrados += self::whereIn('id_modulo', function ($q) use ($id_menu) {
            $q->select('md.id')
                ->from('modulo as md')
                ->join('submenu as s', 's.id', '=', 'md.id_submenu')
                ->where('s.id_menu', $id_menu);
        })->delete();

        return $borrados;
    }

    public static function limpiar_de_submenu(int $id_submenu): int
    {
        $borrados = self::where('id_submodulo', $id_submenu)->delete();

        $borrados += self::whereIn('id_modulo', function ($q) use ($id_submenu) {
            $q->select('id')->from('modulo')->where('id_submenu', $id_submenu);
        })->delete();

        return $borrados;
    }
}
