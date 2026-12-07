<?php

namespace App\Shared\Enums\_Generic;

/**
 * Nivel de acceso de un usuario sobre una vista del sistema
 * (menu / submenu / modulo). Se guarda en `acceso_usuario.nivel_acceso`.
 *
 * - Visor: puede consultar la vista, no escribir en ella.
 * - Editor: puede consultar y registrar/editar/eliminar en ella.
 */
enum NivelAcceso: string
{
    case Visor = 'Visor';
    case Editor = 'Editor';

    /**
     * Nivel con el que se resuelve una vista sin fila en `acceso_usuario`.
     *
     * Por defecto es `Visor`: una vista sin asignar se consulta pero no se
     * escribe. Hay que conceder `Editor` explícitamente para poder registrar,
     * editar o eliminar en ella.
     */
    public static function porDefecto(): self
    {
        return self::Visor;
    }
}
