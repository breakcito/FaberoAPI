<?php

namespace App\Modules\InterfacesPesosBalanzas\Data;

use Illuminate\Support\Facades\DB;

/**
 * Interfaz con las balanzas físicas.
 *
 * La computadora de la balanza escribe el peso pesado en la columna `peso` de
 * `interfaces_pesosbalanzas`. El valor centinela `-1` significa "no hay peso
 * disponible" (la balanza ya entregó su lectura o nunca ha pesado).
 *
 * El módulo que registra el peso libera la balanza volviendo a dejar `-1`,
 * de modo que la balanza pueda publicar la siguiente lectura.
 */
class InterfacesPesosBalanzasData
{
    /**
     * Lee el peso y la descripción de una balanza en una sola consulta.
     *
     * La columna `peso` es varchar: si es null, vacía, no numérica o negativa
     * (centinela `-1`), se devuelve `null` ("sin lectura pendiente").
     *
     * @return array{peso: float|null, descripcion: string|null}
     */
    public static function get_lectura(int $codBalanza): array
    {
        $row = DB::table('interfaces_pesosbalanzas')
            ->where('cod_balanza', $codBalanza)
            ->first(['peso', 'descripcion']);

        if (! $row) {
            return ['peso' => null, 'descripcion' => null];
        }

        $peso = null;
        if ($row->peso !== null) {
            $texto = trim((string) $row->peso);
            if ($texto !== '' && is_numeric($texto)) {
                $numero = (float) $texto;
                if ($numero >= 0) {
                    $peso = $numero;
                }
            }
        }

        return [
            'peso' => $peso,
            'descripcion' => $row->descripcion !== null ? (string) $row->descripcion : null,
        ];
    }

    /**
     * Peso publicado por una balanza (`null` si no hay lectura pendiente).
     */
    public static function get_peso(int $codBalanza): ?float
    {
        return self::get_lectura($codBalanza)['peso'];
    }

    /**
     * Descripción de la balanza (para mostrar en la interfaz).
     */
    public static function get_descripcion(int $codBalanza): ?string
    {
        return self::get_lectura($codBalanza)['descripcion'];
    }

    /**
     * Devuelve la balanza a su estado de espera: `peso = '-1'`.
     *
     * Se llama después de registrar el peso, para que la balanza sepa que
     * su lectura ya fue consumida y pueda publicar la siguiente.
     *
     * @return bool Si había una fila que actualizar.
     */
    public static function liberar(int $codBalanza): bool
    {
        return DB::table('interfaces_pesosbalanzas')
            ->where('cod_balanza', $codBalanza)
            ->update(['peso' => '-1']) > 0;
    }
}
