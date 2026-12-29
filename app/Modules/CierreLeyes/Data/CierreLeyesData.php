<?php

namespace App\Modules\CierreLeyes\Data;

use App\Shared\Enums\_Generic\EstadoPesaje;
use App\Shared\Enums\_Generic\Periodo;
use App\Shared\Helpers\CorrelativoHelper;
use App\Shared\Responses\_Generic\RES_CambiosLog;
use Illuminate\Support\Facades\DB;

class CierreLeyesData
{
    /**
     * Obtener los lotes sugeridos que están pendientes de grupo de análisis.
     */
    public static function get_lotes_sugeridos(): array
    {
        $results = DB::select('
            SELECT
                lm.id,
                lm.correlativo,
                lm.numero_correlativo,
                COALESCE(ru.tipo_ingreso, CASE WHEN lm.correlativo LIKE "%-LT-%" THEN "Otros Servicios" ELSE "Recepción de Mineral" END) AS tipo_ingreso,
                lm.peso_inicial,
                lm.peso_final,
                COALESCE(
                    NULLIF(lm.peso_neto, 0),
                    (SELECT SUM(p.peso_neto) FROM particion_lote_mineral p
                     WHERE p.id_lote_mineral = lm.id AND p.estado = "Activo")
                ) AS peso_neto,
                lm.tipo_mineral,
                lm.fecha_muestreo,
                lm.id_proveedor_minero,
                pr.razon_social AS proveedor_razon_social,
                lm.created_at
            FROM lote_mineral lm
            LEFT JOIN recepcion_unidad ru ON lm.id_recepcion_unidad = ru.id
            INNER JOIN proveedor pr ON pr.id = lm.id_proveedor_minero
            WHERE (lm.estado IS NULL OR lm.estado != "Eliminado")
              AND lm.esta_validado = 1
              AND (
                  (
                      (
                          COALESCE(lm.tiene_particion, 0) = 1
                          OR COALESCE(lm.particionado_desde_balanza, 0) = 1
                          OR EXISTS (
                              SELECT 1
                              FROM particion_lote_mineral p_chk
                              WHERE p_chk.id_lote_mineral = lm.id
                                AND p_chk.estado = "Activo"
                          )
                      )
                      AND lm.particion_finalizada = 1
                  )
                  OR (
                      COALESCE(lm.tiene_particion, 0) = 0
                      AND COALESCE(lm.particionado_desde_balanza, 0) = 0
                      AND NOT EXISTS (
                          SELECT 1
                          FROM particion_lote_mineral p_no
                          WHERE p_no.id_lote_mineral = lm.id
                            AND p_no.estado = "Activo"
                      )
                      AND lm.id_recepcion_unidad IS NOT NULL
                      AND ru.estado_pesaje = "'.EstadoPesaje::Pesado->value.'"
                  )
              )
              AND (
                  (lm.id_recepcion_unidad IS NOT NULL AND ru.tipo_ingreso = "Recepción de Mineral")
                  OR (lm.id_recepcion_unidad IS NULL AND lm.correlativo NOT LIKE "%-LT-%")
              )
              AND NOT EXISTS (
                  SELECT 1
                  FROM grupo_analisis ga
                  WHERE ga.id_lote_mineral = lm.id
              )
            ORDER BY lm.created_at DESC, lm.id DESC
        ');

        foreach ($results as $row) {
            $row->id = (int) $row->id;
            $row->numero_correlativo = (int) $row->numero_correlativo;
            $row->peso_inicial = $row->peso_inicial !== null ? (float) $row->peso_inicial : null;
            $row->peso_final = $row->peso_final !== null ? (float) $row->peso_final : null;
            $row->peso_neto = $row->peso_neto !== null ? (float) $row->peso_neto : null;
            $row->fecha_muestreo = $row->fecha_muestreo !== null && trim((string) $row->fecha_muestreo) !== ''
                ? substr(trim((string) $row->fecha_muestreo), 0, 10)
                : null;
            $row->id_proveedor_minero = $row->id_proveedor_minero !== null ? (int) $row->id_proveedor_minero : null;
        }

        return $results;
    }

    /**
     * Obtener el listado de lotes para el cierre de leyes con sus grupos de análisis y análisis hijos.
     *
     * @param  array{fecha_inicio?: string|null, fecha_fin?: string|null}  $filtros
     */
    public static function get_lotes_cierre(?int $id = null, array $filtros = []): array
    {
        $fechaInicio = $filtros['fecha_inicio'] ?? null;
        $fechaFin = $filtros['fecha_fin'] ?? null;

        $sql = '
            SELECT
                lm.id,
                lm.correlativo,
                lm.numero_correlativo,
                COALESCE(ru.tipo_ingreso, CASE WHEN lm.correlativo LIKE "%-LT-%" THEN "Otros Servicios" ELSE "Recepción de Mineral" END) AS tipo_ingreso,
                lm.peso_neto,
                lm.tipo_mineral,
                lm.fecha_muestreo,
                lm.con_valor_comercial,
                lm.id_proveedor_minero,
                lm.created_at,
                pr.razon_social AS proveedor_razon_social
            FROM lote_mineral lm
            LEFT JOIN recepcion_unidad ru ON lm.id_recepcion_unidad = ru.id
            LEFT JOIN proveedor pr ON pr.id = lm.id_proveedor_minero
            WHERE lm.id IN (
                SELECT DISTINCT ga.id_lote_mineral 
                FROM grupo_analisis ga 
                WHERE ga.id_lote_mineral IS NOT NULL AND ga.id_lote_mineral > 0
            )
              AND (
                  (lm.id_recepcion_unidad IS NOT NULL AND ru.tipo_ingreso = "Recepción de Mineral")
                  OR (lm.id_recepcion_unidad IS NULL AND lm.correlativo NOT LIKE "%-LT-%")
              )
        ';

        $bindings = [];

        if ($id !== null) {
            $sql .= ' AND lm.id = :id';
            $bindings['id'] = $id;
        }

        if ($fechaInicio !== null) {
            $sql .= ' AND DATE(lm.created_at) >= :fecha_inicio';
            $bindings['fecha_inicio'] = $fechaInicio;
        }

        if ($fechaFin !== null) {
            $sql .= ' AND DATE(lm.created_at) <= :fecha_fin';
            $bindings['fecha_fin'] = $fechaFin;
        }

        $sql .= ' ORDER BY lm.id DESC';

        $lotes = DB::select($sql, $bindings);

        foreach ($lotes as $lote) {
            $lote->id = (int) $lote->id;
            $lote->numero_correlativo = (int) $lote->numero_correlativo;
            $lote->peso_neto = $lote->peso_neto !== null ? (float) $lote->peso_neto : null;
            $lote->fecha_muestreo = $lote->fecha_muestreo !== null && trim((string) $lote->fecha_muestreo) !== ''
                ? substr(trim((string) $lote->fecha_muestreo), 0, 10)
                : null;
            $lote->con_valor_comercial = $lote->con_valor_comercial !== null ? (bool) $lote->con_valor_comercial : null;
            $lote->id_proveedor_minero = $lote->id_proveedor_minero !== null ? (int) $lote->id_proveedor_minero : null;

            // Obtener todos los grupos de análisis asociados al lote ordenados por correlativo
            $grupos = DB::select('
                SELECT
                    ga.id,
                    ga.id_empleado_registro,
                    ga.id_lote_mineral,
                    ga.id_muestra_externa,
                    ga.nombre,
                    ga.numero_correlativo,
                    ga.ley_oro_cierre,
                    ga.ley_plata_cierre,
                    ga.ley_humedad_cierre,
                    ga.ley_recuperacion_cierre,
                    ga.log_cambios,
                    ga.tiene_propuesta_oro,
                    ga.tiene_propuesta_plata,
                    ga.created_at,
                    CONCAT(emp.nombre, " ", emp.apellido) AS empleado_registro_nombre,
                    (
                        SELECT COUNT(DISTINCT am_sub.id_muestra_externa)
                        FROM analisis_mineral am_sub
                        WHERE am_sub.id_grupo_analisis = ga.id
                          AND am_sub.id_muestra_externa IS NOT NULL
                          AND am_sub.id_muestra_externa > 0
                    ) AS total_muestras_asociadas,
                    (
                        SELECT vc.estado
                        FROM valorizacion_compramineral_detalle vcd
                        JOIN valorizacion_compra vc ON vc.id = vcd.id_valorizacion_compra
                        WHERE vcd.id_grupo_analisis = ga.id
                          AND vcd.elemento_quimico = "Oro"
                          AND vc.estado IN ("Propuesta", "Aprobado")
                        ORDER BY CASE WHEN vc.estado = "Aprobado" THEN 1 ELSE 2 END ASC, vc.id DESC
                        LIMIT 1
                    ) AS estado_valorizacion_oro,
                    (
                        SELECT vc.estado
                        FROM valorizacion_compramineral_detalle vcd
                        JOIN valorizacion_compra vc ON vc.id = vcd.id_valorizacion_compra
                        WHERE vcd.id_grupo_analisis = ga.id
                          AND vcd.elemento_quimico = "Plata"
                          AND vc.estado IN ("Propuesta", "Aprobado")
                        ORDER BY CASE WHEN vc.estado = "Aprobado" THEN 1 ELSE 2 END ASC, vc.id DESC
                        LIMIT 1
                    ) AS estado_valorizacion_plata
                FROM grupo_analisis ga
                LEFT JOIN empleado emp ON ga.id_empleado_registro = emp.id
                WHERE ga.id_lote_mineral = :id_lote_mineral
                ORDER BY ga.numero_correlativo ASC, ga.id ASC
            ', ['id_lote_mineral' => $lote->id]);

            foreach ($grupos as $grupo) {
                $grupo->id = (int) $grupo->id;
                $grupo->id_empleado_registro = (int) $grupo->id_empleado_registro;
                $grupo->id_lote_mineral = (int) $grupo->id_lote_mineral;
                $grupo->id_muestra_externa = (int) $grupo->id_muestra_externa;
                $grupo->numero_correlativo = (int) $grupo->numero_correlativo;
                $grupo->ley_oro_cierre = $grupo->ley_oro_cierre !== null ? (float) $grupo->ley_oro_cierre : 0.0;
                $grupo->ley_plata_cierre = $grupo->ley_plata_cierre !== null ? (float) $grupo->ley_plata_cierre : 0.0;
                $grupo->ley_humedad_cierre = $grupo->ley_humedad_cierre !== null ? (float) $grupo->ley_humedad_cierre : 0.0;
                $grupo->ley_recuperacion_cierre = $grupo->ley_recuperacion_cierre !== null ? (float) $grupo->ley_recuperacion_cierre : 0.0;
                $grupo->estado_valorizacion_oro = $grupo->estado_valorizacion_oro ?? ($grupo->tiene_propuesta_oro ? 'Propuesta' : null);
                $grupo->estado_valorizacion_plata = $grupo->estado_valorizacion_plata ?? ($grupo->tiene_propuesta_plata ? 'Propuesta' : null);
                $grupo->tiene_propuesta_oro = ! empty($grupo->estado_valorizacion_oro) || (bool) $grupo->tiene_propuesta_oro;
                $grupo->tiene_propuesta_plata = ! empty($grupo->estado_valorizacion_plata) || (bool) $grupo->tiene_propuesta_plata;
                $grupo->total_muestras_asociadas = (int) ($grupo->total_muestras_asociadas ?? 0);
                $grupo->log_cambios = isset($grupo->log_cambios) ? (is_array($grupo->log_cambios) ? $grupo->log_cambios : (json_decode($grupo->log_cambios, true) ?? [])) : [];

                // Obtener análisis del grupo
                $analisis = DB::select('
                    SELECT
                        am.id,
                        am.id_grupo_analisis,
                        am.id_muestra_externa,
                        am.id_laboratorio,
                        lab.nombre AS laboratorio_nombre,
                        lab.ruc AS laboratorio_ruc,
                        am.asumido_por,
                        am.numero_ensayo,
                        am.documentos,
                        am.ley_oro,
                        am.ley_plata,
                        am.ley_humedad,
                        am.ley_recuperacion,
                        am.ley_oro_confirmada,
                        am.ley_plata_confirmada,
                        am.tipo_origen,
                        am.sin_lote,
                        am.log_cambios,
                        am.created_at,
                        CONCAT(emp_am.nombre, " ", emp_am.apellido) AS empleado_registro_nombre,
                        me.correlativo AS muestra_correlativo,
                        me.codigo_cliente AS muestra_codigo_cliente,
                        prov_me.razon_social AS muestra_proveedor_nombre,
                        me.fecha_hora_ingreso AS muestra_fecha_hora_ingreso
                    FROM analisis_mineral am
                    LEFT JOIN laboratorio lab ON am.id_laboratorio = lab.id
                    LEFT JOIN empleado emp_am ON am.id_empleado_registro = emp_am.id
                    LEFT JOIN muestra_externa me ON am.id_muestra_externa = me.id AND am.id_muestra_externa > 0
                    LEFT JOIN proveedor prov_me ON me.id_proveedor_minero = prov_me.id
                    WHERE am.id_grupo_analisis = :id_grupo_analisis
                    ORDER BY am.numero_ensayo ASC, am.id ASC
                ', ['id_grupo_analisis' => $grupo->id]);

                foreach ($analisis as $a) {
                    $a->id = (int) $a->id;
                    $a->id_grupo_analisis = (int) $a->id_grupo_analisis;
                    $a->id_muestra_externa = ! empty($a->id_muestra_externa) ? (int) $a->id_muestra_externa : null;
                    $a->id_laboratorio = $a->id_laboratorio !== null ? (int) $a->id_laboratorio : null;
                    $a->numero_ensayo = $a->numero_ensayo !== null ? (int) $a->numero_ensayo : 1;
                    $a->ley_oro = (float) $a->ley_oro;
                    $a->ley_plata = (float) $a->ley_plata;
                    $a->ley_humedad = (float) $a->ley_humedad;
                    $a->ley_recuperacion = (float) $a->ley_recuperacion;
                    $a->ley_oro_confirmada = (bool) $a->ley_oro_confirmada;
                    $a->ley_plata_confirmada = (bool) $a->ley_plata_confirmada;
                    $a->sin_lote = (bool) $a->sin_lote;
                    $a->documentos = isset($a->documentos) ? (is_array($a->documentos) ? $a->documentos : (json_decode($a->documentos, true) ?? [])) : [];
                    $a->log_cambios = isset($a->log_cambios) ? (is_array($a->log_cambios) ? $a->log_cambios : (json_decode($a->log_cambios, true) ?? [])) : [];
                }

                $grupo->analisis = $analisis;
            }

            $lote->grupos_analisis = $grupos;
            $lote->grupo_analisis = ! empty($grupos) ? $grupos[0] : null;
        }

        return $lotes;
    }

    /**
     * Obtener un lote para el cierre de leyes por su ID.
     */
    public static function get_lote_cierre_by_id(int $idLote): ?object
    {
        return self::get_lotes_cierre($idLote)[0] ?? null;
    }

    /**
     * Crear un nuevo grupo de análisis
     */
    public static function crear_grupo(array $data): int
    {
        $idLote = isset($data['id_lote_mineral']) ? (int) $data['id_lote_mineral'] : null;
        $idMuestra = isset($data['id_muestra_externa']) ? (int) $data['id_muestra_externa'] : 0;
        $idEmpleado = (int) $data['id_empleado_registro'];
        $nombre = trim($data['nombre'] ?? 'Grupo 1');

        // Generar correlativo
        $ultimoCorrelativo = DB::table('grupo_analisis')->max('numero_correlativo') ?? 0;
        $nuevoNumero = $ultimoCorrelativo + 1;

        $idGrupo = (int) DB::table('grupo_analisis')->insertGetId([
            'id_empleado_registro' => $idEmpleado,
            'id_lote_mineral' => $idLote ?? 0,
            'id_muestra_externa' => $idMuestra,
            'nombre' => $nombre,
            'numero_correlativo' => $nuevoNumero,
            'ley_oro_cierre' => 0.000,
            'ley_plata_cierre' => 0.000,
            'ley_humedad_cierre' => 0.000,
            'ley_recuperacion_cierre' => 0.000,
            'log_cambios' => isset($data['log_cambios']) ? (is_string($data['log_cambios']) ? $data['log_cambios'] : json_encode($data['log_cambios'])) : json_encode([]),
            'tiene_propuesta_oro' => 0,
            'tiene_propuesta_plata' => 0,
            'created_at' => ! empty($data['created_at']) ? $data['created_at'] : now(),
        ]);

        return $idGrupo;
    }

    /**
     * Obtener un grupo de análisis por ID
     */
    public static function get_grupo_by_id(int $idGrupo): ?object
    {
        return DB::table('grupo_analisis')->where('id', $idGrupo)->first();
    }

    /**
     * Obtener un análisis mineral por ID
     */
    public static function get_analisis_by_id(int $idAnalisis): ?object
    {
        return DB::table('analisis_mineral')->where('id', $idAnalisis)->first();
    }

    /**
     * Obtener una muestra externa por ID
     */
    public static function get_muestra_externa_by_id(int $idMuestra): ?object
    {
        return DB::table('muestra_externa')->where('id', $idMuestra)->first();
    }

    /**
     * Agregar un análisis a un grupo
     */
    public static function agregar_analisis_a_grupo(int $idGrupo, array $data, int $idEmpleado): int
    {
        $idLaboratorio = ! empty($data['id_laboratorio']) ? (int) $data['id_laboratorio'] : null;
        $asumidoPor = ! empty($data['asumido_por']) ? trim((string) $data['asumido_por']) : 'Proveedor';

        $maxEnsayo = (int) (DB::table('analisis_mineral')
            ->where('id_grupo_analisis', $idGrupo)
            ->max('numero_ensayo') ?? 0);

        $numeroEnsayo = ! empty($data['numero_ensayo']) && (int) $data['numero_ensayo'] > 0
            ? (int) $data['numero_ensayo']
            : ($maxEnsayo + 1);

        $tipoOrigen = ! empty($data['tipo_origen']) ? trim((string) $data['tipo_origen']) : 'Interno';
        $documentos = isset($data['documentos']) && is_array($data['documentos']) ? $data['documentos'] : [];
        $sinLote = ! empty($data['sin_lote']);
        $idMuestra = ! empty($data['id_muestra_externa']) ? (int) $data['id_muestra_externa'] : null;

        $analisisPrevio = DB::table('analisis_mineral')
            ->where('id_grupo_analisis', $idGrupo)
            ->where(function ($q) {
                $q->where('ley_humedad', '>', 0)
                    ->orWhere('ley_recuperacion', '>', 0);
            })
            ->first();

        $grupo = DB::table('grupo_analisis')->where('id', $idGrupo)->first();

        /*
         * Reglas de leyes al registrar un análisis:
         * - Oro y plata: se toman del valor ingresado (opcional). Si no se ingresa,
         *   quedan en 0 y sin confirmar (la confirmación es un acto aparte).
         * - Humedad y recuperación: son propiedades del grupo/muestra, no del ensayo.
         *   Manda el valor de cierre del grupo; si el grupo no tiene cierre, se usa
         *   el valor ingresado; si no se ingresó, se hereda del análisis previo.
         */
        $leyOro = isset($data['ley_oro']) && $data['ley_oro'] !== null
            ? (float) $data['ley_oro']
            : 0.000;
        $leyPlata = isset($data['ley_plata']) && $data['ley_plata'] !== null
            ? (float) $data['ley_plata']
            : 0.000;

        $leyHumedadIngresada = isset($data['ley_humedad']) && $data['ley_humedad'] !== null
            ? (float) $data['ley_humedad']
            : null;
        $leyRecuperacionIngresada = isset($data['ley_recuperacion']) && $data['ley_recuperacion'] !== null
            ? (float) $data['ley_recuperacion']
            : null;

        $leyHumedad = $grupo && (float) $grupo->ley_humedad_cierre > 0
            ? (float) $grupo->ley_humedad_cierre
            : ($leyHumedadIngresada ?? ($analisisPrevio ? (float) $analisisPrevio->ley_humedad : 0.000));

        $leyRecuperacion = $grupo && (float) $grupo->ley_recuperacion_cierre > 0
            ? (float) $grupo->ley_recuperacion_cierre
            : ($leyRecuperacionIngresada ?? ($analisisPrevio ? (float) $analisisPrevio->ley_recuperacion : 0.000));

        $idAnalisis = (int) DB::table('analisis_mineral')->insertGetId([
            'id_grupo_analisis' => $idGrupo,
            'id_laboratorio' => $idLaboratorio,
            'asumido_por' => $asumidoPor,
            'numero_ensayo' => $numeroEnsayo,
            'documentos' => json_encode($documentos),
            'ley_oro' => $leyOro,
            'ley_plata' => $leyPlata,
            'ley_humedad' => $leyHumedad,
            'ley_recuperacion' => $leyRecuperacion,
            'ley_oro_confirmada' => 0,
            'ley_plata_confirmada' => 0,
            'id_muestra_externa' => $idMuestra,
            'id_empleado_registro' => $idEmpleado,
            'tipo_origen' => $tipoOrigen,
            'sin_lote' => $sinLote ? 1 : 0,
            'log_cambios' => json_encode([]),
            'created_at' => now(),
        ]);

        // El grupo se queda con el promedio de sus análisis: es el dato que
        // después se copia al lote al aprobar la valorización.
        self::recalcular_leyes_cierre_grupo($idGrupo);

        return $idAnalisis;
    }

    /**
     * Recalcular las leyes de cierre (humedad y recuperación) de un grupo a
     * partir de sus análisis.
     *
     * Regla de negocio: mandan las leyes YA REGISTRADAS en el grupo. Por eso
     * el promedio se calcula sobre los análisis propios del grupo; los análisis
     * de las muestras asociadas sólo se usan cuando el grupo no tiene leyes
     * propias. Sin este recálculo el grupo se queda con 0 y, al aprobar una
     * valorización, esas leyes nunca llegan al lote mineral.
     */
    public static function recalcular_leyes_cierre_grupo(int $idGrupo): void
    {
        $columnas = [
            'ley_humedad' => 'ley_humedad_cierre',
            'ley_recuperacion' => 'ley_recuperacion_cierre',
        ];

        foreach ($columnas as $columnaAnalisis => $columnaGrupo) {
            $valores = self::obtener_leyes_para_cierre($idGrupo, $columnaAnalisis);

            $promedio = empty($valores)
                ? 0
                : round(array_sum($valores) / count($valores), 3);

            DB::table('grupo_analisis')
                ->where('id', $idGrupo)
                ->update([$columnaGrupo => $promedio]);
        }
    }

    /**
     * Valores válidos (> 0) de una ley para el cierre de un grupo.
     *
     * Se priorizan los análisis propios del grupo: si ya tiene leyes
     * registradas, esas mandan y no se mezclan con las de las muestras
     * asociadas. Sólo si el grupo no tiene leyes propias se toman las de las
     * muestras asociadas.
     *
     * @return float[]
     */
    private static function obtener_leyes_para_cierre(int $idGrupo, string $columna): array
    {
        $valoresPropios = DB::table('analisis_mineral')
            ->where('id_grupo_analisis', $idGrupo)
            ->where(function ($q) {
                $q->whereNull('id_muestra_externa')->orWhere('id_muestra_externa', 0);
            })
            ->where($columna, '>', 0)
            ->pluck($columna)
            ->map(static fn ($v) => (float) $v)
            ->all();

        if (! empty($valoresPropios)) {
            return $valoresPropios;
        }

        return DB::table('analisis_mineral')
            ->where('id_grupo_analisis', $idGrupo)
            ->whereNotNull('id_muestra_externa')
            ->where('id_muestra_externa', '>', 0)
            ->where($columna, '>', 0)
            ->pluck($columna)
            ->map(static fn ($v) => (float) $v)
            ->all();
    }

    /**
     * Guardar valores de leyes en una fila de análisis
     */
    public static function guardar_valores_analisis(
        int $idAnalisis,
        array $valores,
        int $idEmpleado,
        string $motivo = 'Actualización de leyes'
    ): bool {
        $actual = DB::table('analisis_mineral')->where('id', $idAnalisis)->first();
        if (! $actual) {
            return false;
        }

        $cambios = [];
        $updateData = [];

        $campos = [
            'ley_oro' => 'Ley Oro',
            'ley_plata' => 'Ley Plata',
            'ley_humedad' => 'Ley Humedad',
            'ley_recuperacion' => 'Ley Recuperación',
            'ley_oro_confirmada' => 'Confirmación Ley Oro',
            'ley_plata_confirmada' => 'Confirmación Ley Plata',
            'tipo_origen' => 'Tipo Origen',
            'asumido_por' => 'Asumido Por',
            'numero_ensayo' => 'Número Ensayo',
            'id_laboratorio' => 'Laboratorio',
        ];

        foreach ($campos as $campoBd => $nombreCampo) {
            if (array_key_exists($campoBd, $valores)) {
                $valorAnterior = $actual->{$campoBd};
                $valorNuevo = $valores[$campoBd];

                if (in_array($campoBd, ['ley_oro', 'ley_plata', 'ley_humedad', 'ley_recuperacion'])) {
                    $valorNuevo = (float) $valorNuevo;
                    $valorAnterior = (float) $valorAnterior;
                } elseif (in_array($campoBd, ['ley_oro_confirmada', 'ley_plata_confirmada'])) {
                    $valorNuevo = (bool) $valorNuevo ? 1 : 0;
                    $valorAnterior = (bool) $valorAnterior ? 1 : 0;
                }

                if ($valorAnterior != $valorNuevo) {
                    $esConfirmacion = in_array($campoBd, ['ley_oro_confirmada', 'ley_plata_confirmada']);
                    $cambios[] = [
                        'campo_bd' => $campoBd,
                        'campo' => $nombreCampo,
                        'valor_anterior' => $esConfirmacion ? ($valorAnterior ? 'Sí' : 'No') : (string) $valorAnterior,
                        'valor_nuevo' => $esConfirmacion ? ($valorNuevo ? 'Sí' : 'No') : (string) $valorNuevo,
                    ];
                    $updateData[$campoBd] = $valorNuevo;
                }
            }
        }

        if (! empty($cambios)) {
            $logActual = isset($actual->log_cambios) ? (is_array($actual->log_cambios) ? $actual->log_cambios : (json_decode($actual->log_cambios, true) ?? [])) : [];
            $nuevoLog = RES_CambiosLog::crear($idEmpleado, $motivo, $cambios);
            $logActual[] = $nuevoLog;
            $updateData['log_cambios'] = json_encode($logActual);
        }

        if (! empty($updateData)) {
            DB::table('analisis_mineral')->where('id', $idAnalisis)->update($updateData);

            // Si se actualizó humedad o recuperación y pertenece a una muestra externa, mantener sincronizadas todas las filas de esa muestra
            if ($actual->id_muestra_externa && (isset($updateData['ley_humedad']) || isset($updateData['ley_recuperacion']))) {
                $syncMuestra = [];
                if (isset($updateData['ley_humedad'])) {
                    $syncMuestra['ley_humedad'] = $updateData['ley_humedad'];
                }
                if (isset($updateData['ley_recuperacion'])) {
                    $syncMuestra['ley_recuperacion'] = $updateData['ley_recuperacion'];
                }
                DB::table('analisis_mineral')
                    ->where('id_muestra_externa', $actual->id_muestra_externa)
                    ->where('id', '!=', $idAnalisis)
                    ->update($syncMuestra);
            }

            // El grupo debe reflejar el promedio de sus análisis: es el valor
            // que se copia al lote al aprobar la valorización.
            if ($actual->id_grupo_analisis) {
                self::recalcular_leyes_cierre_grupo((int) $actual->id_grupo_analisis);
            }
        }

        return true;
    }

    /**
     * Guardar leyes de cierre en el grupo de análisis
     */
    public static function guardar_leyes_cierre_grupo(
        int $idGrupo,
        array $leyes,
        int $idEmpleado,
        string $motivo = 'Cierre de leyes de grupo'
    ): bool {
        $actual = DB::table('grupo_analisis')->where('id', $idGrupo)->first();
        if (! $actual) {
            return false;
        }

        $cambios = [];
        $updateData = [];

        $campos = [
            'ley_oro_cierre' => 'Ley Oro Cierre',
            'ley_plata_cierre' => 'Ley Plata Cierre',
            'ley_humedad_cierre' => 'Ley Humedad Cierre',
            'ley_recuperacion_cierre' => 'Ley Recuperación Cierre',
        ];

        foreach ($campos as $campoBd => $nombreCampo) {
            if (array_key_exists($campoBd, $leyes)) {
                $valorAnterior = (float) ($actual->{$campoBd} ?? 0);
                $valorNuevo = (float) $leyes[$campoBd];

                if ($valorAnterior !== $valorNuevo) {
                    $cambios[] = [
                        'campo_bd' => $campoBd,
                        'campo' => $nombreCampo,
                        'valor_anterior' => (string) $valorAnterior,
                        'valor_nuevo' => (string) $valorNuevo,
                    ];
                    $updateData[$campoBd] = $valorNuevo;
                }
            }
        }

        if (! empty($cambios)) {
            $logActual = isset($actual->log_cambios) ? (is_array($actual->log_cambios) ? $actual->log_cambios : (json_decode($actual->log_cambios, true) ?? [])) : [];
            $nuevoLog = RES_CambiosLog::crear($idEmpleado, $motivo, $cambios);
            $logActual[] = $nuevoLog;
            $updateData['log_cambios'] = json_encode($logActual);
        }

        if (! empty($updateData)) {
            DB::table('grupo_analisis')->where('id', $idGrupo)->update($updateData);
        }

        return true;
    }

    /**
     * Adjuntar nuevos documentos a un análisis
     */
    public static function adjuntar_documentos_analisis(int $idAnalisis, array $nuevosDocs): array|false
    {
        $actual = DB::table('analisis_mineral')->where('id', $idAnalisis)->first();
        if (! $actual) {
            return false;
        }

        $docsActuales = isset($actual->documentos) ? (is_array($actual->documentos) ? $actual->documentos : (json_decode($actual->documentos, true) ?? [])) : [];
        $docsFinales = array_merge($docsActuales, $nuevosDocs);

        DB::table('analisis_mineral')->where('id', $idAnalisis)->update([
            'documentos' => json_encode($docsFinales),
        ]);

        return $docsFinales;
    }

    /**
     * Eliminar análisis
     */
    public static function eliminar_analisis(int $idAnalisis): bool
    {
        return DB::table('analisis_mineral')->where('id', $idAnalisis)->delete() > 0;
    }

    /**
     * Eliminación FÍSICA de una muestra externa.
     *
     * Borra la fila de `muestra_externa` y TODOS sus análisis (los propios y
     * los que ya estaban asociados a un grupo). Devuelve los ids de grupo
     * afectados para que el service recalcule sus leyes de cierre.
     *
     * @return array{eliminada: bool, grupos_afectados: array<int, int>}
     */
    public static function eliminar_muestra_externa(int $idMuestra): array
    {
        return DB::transaction(function () use ($idMuestra) {
            $gruposAfectados = DB::table('analisis_mineral')
                ->where('id_muestra_externa', $idMuestra)
                ->whereNotNull('id_grupo_analisis')
                ->pluck('id_grupo_analisis')
                ->map(static fn ($id): int => (int) $id)
                ->unique()
                ->values()
                ->all();

            $eliminada = DB::table('muestra_externa')->where('id', $idMuestra)->delete() > 0;

            DB::table('analisis_mineral')->where('id_muestra_externa', $idMuestra)->delete();

            return [
                'eliminada' => $eliminada,
                'grupos_afectados' => $gruposAfectados,
            ];
        });
    }

    /**
     * Confirmar cierre del lote mineral (indicador informativo de valor comercial)
     */
    public static function confirmar_lote(int $idLote, bool $conValorComercial, int $idEmpleado): bool
    {
        return DB::table('lote_mineral')->where('id', $idLote)->update([
            'con_valor_comercial' => $conValorComercial ? 1 : 0,
        ]) >= 0;
    }

    /**
     * Actualizar la fecha de muestreo de un lote mineral y registrar el cambio en log_cambios.
     *
     * @return array{id: int, fecha_muestreo: string|null, actualizado: bool}|null
     */
    public static function actualizar_fecha_muestreo_lote(
        int $idLote,
        ?string $fechaMuestreo,
        int $idEmpleado,
        string $motivo = 'Actualización de fecha de muestreo'
    ): ?array {
        $lote = DB::table('lote_mineral')->where('id', $idLote)->lockForUpdate()->first();
        if (! $lote) {
            return null;
        }

        $fechaAnterior = $lote->fecha_muestreo !== null && trim((string) $lote->fecha_muestreo) !== ''
            ? substr(trim((string) $lote->fecha_muestreo), 0, 10)
            : null;

        $fechaNueva = $fechaMuestreo !== null && trim($fechaMuestreo) !== ''
            ? substr(trim($fechaMuestreo), 0, 10)
            : null;

        if ($fechaAnterior === $fechaNueva) {
            return [
                'id' => $idLote,
                'fecha_muestreo' => $fechaNueva,
                'actualizado' => false,
            ];
        }

        $logActual = isset($lote->log_cambios)
            ? (is_array($lote->log_cambios) ? $lote->log_cambios : (json_decode((string) $lote->log_cambios, true) ?? []))
            : [];

        $logActual[] = RES_CambiosLog::crear($idEmpleado, $motivo, [
            [
                'campo_bd' => 'fecha_muestreo',
                'campo' => 'Fecha de muestreo',
                'valor_anterior' => $fechaAnterior ?? '— (vacío)',
                'valor_nuevo' => $fechaNueva ?? '— (vacío)',
            ],
        ]);

        DB::table('lote_mineral')
            ->where('id', $idLote)
            ->update([
                'fecha_muestreo' => $fechaNueva,
                'log_cambios' => json_encode($logActual),
            ]);

        return [
            'id' => $idLote,
            'fecha_muestreo' => $fechaNueva,
            'actualizado' => true,
        ];
    }

    /**
     * Muestras externas pendientes
     */
    public static function get_muestras_externas(?int $id = null): array
    {
        $sql = '
            SELECT
                me.id,
                me.id AS id_muestra_externa,
                me.id_empleado_registro,
                me.id_proveedor_minero AS id_proveedor,
                p.razon_social AS proveedor_nombre,
                me.correlativo,
                me.numero_correlativo,
                me.codigo_cliente,
                COALESCE(me.correlativo, me.codigo_cliente) AS nombre,
                me.fecha_hora_ingreso,
                me.created_at,
                CONCAT(emp.nombre, " ", emp.apellido) AS empleado_registro_nombre
            FROM muestra_externa me
            LEFT JOIN proveedor p ON me.id_proveedor_minero = p.id
            LEFT JOIN empleado emp ON me.id_empleado_registro = emp.id
            WHERE NOT EXISTS (
                SELECT 1 FROM analisis_mineral am
                WHERE am.id_muestra_externa = me.id
                  AND am.id_grupo_analisis IS NOT NULL
                  AND am.id_grupo_analisis > 0
            )
        ';

        $bindings = [];
        if ($id !== null) {
            $sql .= ' AND me.id = :id';
            $bindings['id'] = $id;
        }

        $sql .= ' ORDER BY me.id DESC';

        $muestras = DB::select($sql, $bindings);

        foreach ($muestras as $m) {
            $m->id = (int) $m->id;
            $m->id_muestra_externa = (int) $m->id_muestra_externa;
            $m->id_empleado_registro = (int) $m->id_empleado_registro;
            $m->numero_correlativo = (int) ($m->numero_correlativo ?? $m->id);
            $m->id_proveedor = ! empty($m->id_proveedor) ? (int) $m->id_proveedor : null;

            $analisis = DB::select('
                SELECT
                    am.id,
                    am.id_grupo_analisis,
                    am.id_muestra_externa,
                    am.id_laboratorio,
                    lab.nombre AS laboratorio_nombre,
                    lab.ruc AS laboratorio_ruc,
                    am.asumido_por,
                    am.numero_ensayo,
                    am.documentos,
                    am.ley_oro,
                    am.ley_plata,
                    am.ley_humedad,
                    am.ley_recuperacion,
                    am.ley_oro_confirmada,
                    am.ley_plata_confirmada,
                    am.tipo_origen,
                    am.sin_lote,
                    am.log_cambios,
                    am.created_at,
                    CONCAT(emp_am.nombre, " ", emp_am.apellido) AS empleado_registro_nombre
                FROM analisis_mineral am
                LEFT JOIN laboratorio lab ON am.id_laboratorio = lab.id
                LEFT JOIN empleado emp_am ON am.id_empleado_registro = emp_am.id
                WHERE am.id_muestra_externa = :id_muestra
                  AND (am.id_grupo_analisis IS NULL OR am.id_grupo_analisis = 0)
                ORDER BY am.numero_ensayo ASC, am.id ASC
            ', ['id_muestra' => $m->id]);

            foreach ($analisis as $a) {
                $a->id = (int) $a->id;
                $a->id_grupo_analisis = $a->id_grupo_analisis ? (int) $a->id_grupo_analisis : null;
                $a->id_muestra_externa = $a->id_muestra_externa ? (int) $a->id_muestra_externa : null;
                $a->id_laboratorio = $a->id_laboratorio !== null ? (int) $a->id_laboratorio : null;
                $a->numero_ensayo = $a->numero_ensayo !== null ? (int) $a->numero_ensayo : 1;
                $a->ley_oro = (float) $a->ley_oro;
                $a->ley_plata = (float) $a->ley_plata;
                $a->ley_humedad = (float) $a->ley_humedad;
                $a->ley_recuperacion = (float) $a->ley_recuperacion;
                $a->ley_oro_confirmada = (bool) $a->ley_oro_confirmada;
                $a->ley_plata_confirmada = (bool) $a->ley_plata_confirmada;
                $a->sin_lote = (bool) $a->sin_lote;
                $a->documentos = isset($a->documentos) ? (is_array($a->documentos) ? $a->documentos : (json_decode($a->documentos, true) ?? [])) : [];
                $a->log_cambios = isset($a->log_cambios) ? (is_array($a->log_cambios) ? $a->log_cambios : (json_decode($a->log_cambios, true) ?? [])) : [];
                $a->muestra_correlativo = $m->correlativo;
                $a->muestra_codigo_cliente = $m->codigo_cliente;
                $a->muestra_proveedor_nombre = $m->proveedor_nombre;
                $a->muestra_fecha_hora_ingreso = $m->fecha_hora_ingreso;
            }

            $m->analisis = $analisis;
        }

        return $muestras;
    }

    /**
     * Obtener una muestra externa pendiente hidratada por su ID.
     */
    public static function get_muestra_externa_hidratada_by_id(int $idMuestra): ?object
    {
        return self::get_muestras_externas($idMuestra)[0] ?? null;
    }

    /**
     * Crear un nuevo registro en muestra_externa
     *
     * @param  array{id_empleado_registro: int, id_proveedor_minero?: int|null, codigo_cliente?: string|null, fecha_hora_ingreso?: mixed}  $data
     */
    public static function crear_muestra_externa(array $data): int
    {
        $correlativoData = CorrelativoHelper::generar(
            tabla: 'muestra_externa',
            prefijo: 'RC',
            filtros: [],
            longitudCeros: 3,
            reseteo: Periodo::Ninguno,
        );

        return (int) DB::table('muestra_externa')->insertGetId([
            'id_empleado_registro' => (int) $data['id_empleado_registro'],
            'id_proveedor_minero' => ! empty($data['id_proveedor_minero']) ? (int) $data['id_proveedor_minero'] : null,
            'codigo_cliente' => ! empty($data['codigo_cliente']) ? trim((string) $data['codigo_cliente']) : null,
            'correlativo' => $correlativoData['correlativo'],
            'numero_correlativo' => $correlativoData['numero_correlativo'],
            'fecha_hora_ingreso' => ! empty($data['fecha_hora_ingreso']) ? $data['fecha_hora_ingreso'] : now(),
            'created_at' => now(),
        ]);
    }

    /**
     * Agregar un análisis mineral directamente a una muestra externa (sin lote)
     */
    public static function agregar_analisis_a_muestra_externa(int $idMuestraExterna, array $data, int $idEmpleado): int
    {
        $maxEnsayo = (int) (DB::table('analisis_mineral')
            ->where('id_muestra_externa', $idMuestraExterna)
            ->max('numero_ensayo') ?? 0);

        $numeroEnsayo = ! empty($data['numero_ensayo']) && (int) $data['numero_ensayo'] > 0
            ? (int) $data['numero_ensayo']
            : ($maxEnsayo + 1);

        $tipoOrigen = ! empty($data['tipo_origen']) ? trim((string) $data['tipo_origen']) : 'Externo';
        $documentos = isset($data['documentos']) && is_array($data['documentos']) ? $data['documentos'] : [];

        $analisisPrevio = DB::table('analisis_mineral')
            ->where('id_muestra_externa', $idMuestraExterna)
            ->where(function ($q) {
                $q->where('ley_humedad', '>', 0)
                    ->orWhere('ley_recuperacion', '>', 0);
            })
            ->first();

        /*
         * Reglas de leyes al registrar un análisis en una muestra externa:
         * - Oro y plata: valor ingresado (opcional), sin confirmar.
         * - Humedad y recuperación: si no se ingresan, se heredan del análisis
         *   previo de la misma muestra (son propiedades de la muestra).
         */
        $leyOro = isset($data['ley_oro']) && $data['ley_oro'] !== null
            ? (float) $data['ley_oro']
            : 0.000;
        $leyPlata = isset($data['ley_plata']) && $data['ley_plata'] !== null
            ? (float) $data['ley_plata']
            : 0.000;

        $leyHumedad = isset($data['ley_humedad']) && $data['ley_humedad'] !== null
            ? (float) $data['ley_humedad']
            : ($analisisPrevio ? (float) $analisisPrevio->ley_humedad : 0.000);

        $leyRecuperacion = isset($data['ley_recuperacion']) && $data['ley_recuperacion'] !== null
            ? (float) $data['ley_recuperacion']
            : ($analisisPrevio ? (float) $analisisPrevio->ley_recuperacion : 0.000);

        return (int) DB::table('analisis_mineral')->insertGetId([
            'id_grupo_analisis' => null,
            'id_muestra_externa' => $idMuestraExterna,
            'id_laboratorio' => ! empty($data['id_laboratorio']) ? (int) $data['id_laboratorio'] : null,
            'asumido_por' => ! empty($data['asumido_por']) ? trim((string) $data['asumido_por']) : 'Proveedor',
            'numero_ensayo' => $numeroEnsayo,
            'tipo_origen' => $tipoOrigen,
            'sin_lote' => 1,
            'documentos' => json_encode($documentos),
            'ley_oro' => $leyOro,
            'ley_plata' => $leyPlata,
            'ley_humedad' => $leyHumedad,
            'ley_recuperacion' => $leyRecuperacion,
            'ley_oro_confirmada' => 0,
            'ley_plata_confirmada' => 0,
            'id_empleado_registro' => $idEmpleado,
            'log_cambios' => json_encode([]),
            'created_at' => now(),
        ]);
    }

    /**
     * Verifica que TODAS las muestras externas pertenezcan al mismo proveedor
     * que el grupo de análisis destino.
     *
     * Regla de negocio: una muestra externa sólo puede asociarse a un grupo de
     * un lote del MISMO proveedor. Si no, la muestra contaminaría las leyes de
     * cierre de otro proveedor.
     *
     * @param  int[]  $idsMuestraExterna
     * @return string|null Mensaje de error, o null si la asociación es válida.
     */
    public static function validar_proveedor_muestras_grupo(array $idsMuestraExterna, int $idGrupoDestino): ?string
    {
        $grupo = DB::table('grupo_analisis as ga')
            ->leftJoin('lote_mineral as lm', 'lm.id', '=', 'ga.id_lote_mineral')
            ->leftJoin('proveedor as pg', 'pg.id', '=', 'lm.id_proveedor_minero')
            ->where('ga.id', $idGrupoDestino)
            ->first([
                'ga.id',
                'ga.nombre',
                'lm.id_proveedor_minero',
                'pg.razon_social AS proveedor_grupo_nombre',
            ]);

        if (! $grupo) {
            return 'No se encontró el grupo de análisis destino.';
        }

        // El grupo no tiene proveedor definido: no hay contra qué comparar.
        if ($grupo->id_proveedor_minero === null) {
            return null;
        }

        $muestras = DB::table('muestra_externa as me')
            ->leftJoin('proveedor as pm', 'pm.id', '=', 'me.id_proveedor_minero')
            ->whereIn('me.id', $idsMuestraExterna)
            ->get([
                'me.id',
                'me.correlativo',
                'me.codigo_cliente',
                'me.id_proveedor_minero',
                'pm.razon_social AS proveedor_muestra_nombre',
            ]);

        $nombreGrupo = (string) ($grupo->nombre ?: "Grupo #{$grupo->id}");
        $nombreProveedorGrupo = (string) ($grupo->proveedor_grupo_nombre ?: "proveedor #{$grupo->id_proveedor_minero}");

        foreach ($muestras as $m) {
            // El RC (correlativo) tiene prioridad sobre el código cliente.
            $codigo = (string) ($m->correlativo ?: ($m->codigo_cliente ?: "Muestra #{$m->id}"));

            // Muestra sin proveedor: no se puede verificar la regla, y asociarla
            // a un grupo con proveedor contaminaría el cierre de ese proveedor.
            if ($m->id_proveedor_minero === null) {
                return "La muestra \"{$codigo}\" no tiene proveedor asignado y no puede asociarse al grupo \"{$nombreGrupo}\", que es del proveedor \"{$nombreProveedorGrupo}\".";
            }

            if ((int) $m->id_proveedor_minero !== (int) $grupo->id_proveedor_minero) {
                $nombreProveedorMuestra = (string) ($m->proveedor_muestra_nombre ?: "proveedor #{$m->id_proveedor_minero}");

                return "La muestra \"{$codigo}\" pertenece al proveedor \"{$nombreProveedorMuestra}\" y no puede asociarse al grupo \"{$nombreGrupo}\", que es del proveedor \"{$nombreProveedorGrupo}\". Una muestra externa solo puede asociarse a un grupo del mismo proveedor.";
            }
        }

        return null;
    }

    /**
     * Asociar múltiples muestras externas a un grupo de análisis de un lote.
     *
     * Regla de negocio de humedad y recuperación: si el grupo ya tiene leyes
     * registradas mandan las del grupo (las de la muestra no se mezclan con
     * ellas); si el grupo no tiene leyes, se toman las de la muestra.
     *
     * @param  int[]  $idsMuestraExterna
     */
    public static function asociar_muestras_multiples_a_grupo(array $idsMuestraExterna, int $idGrupoDestino): bool
    {
        $grupoDestino = DB::table('grupo_analisis')->where('id', $idGrupoDestino)->first();
        if (! $grupoDestino) {
            return false;
        }

        // 1. Leyes ya registradas en el grupo (propias del grupo, no de muestras).
        //    Si el grupo tiene cierre vigente se usa ese; si no, se busca en los
        //    análisis propios del grupo.
        $humedadGrupo = (float) ($grupoDestino->ley_humedad_cierre ?? 0);
        $recupGrupo = (float) ($grupoDestino->ley_recuperacion_cierre ?? 0);

        $analisisPropios = DB::table('analisis_mineral')
            ->where('id_grupo_analisis', $idGrupoDestino)
            ->where(function ($q) {
                $q->whereNull('id_muestra_externa')->orWhere('id_muestra_externa', 0);
            })
            ->get();

        if ($humedadGrupo <= 0) {
            foreach ($analisisPropios as $ap) {
                if ((float) $ap->ley_humedad > 0) {
                    $humedadGrupo = (float) $ap->ley_humedad;
                    break;
                }
            }
        }

        if ($recupGrupo <= 0) {
            foreach ($analisisPropios as $ap) {
                if ((float) $ap->ley_recuperacion > 0) {
                    $recupGrupo = (float) $ap->ley_recuperacion;
                    break;
                }
            }
        }

        // 2. Valores válidos (> 0) de humedad y recuperación de las muestras a asociar
        $valoresHumedadMuestra = [];
        $valoresRecuperacionMuestra = [];

        $analisisMuestras = DB::table('analisis_mineral')
            ->whereIn('id_muestra_externa', $idsMuestraExterna)
            ->get();

        foreach ($analisisMuestras as $am) {
            $h = (float) $am->ley_humedad;
            if ($h > 0) {
                $valoresHumedadMuestra[] = $h;
            }
            $r = (float) $am->ley_recuperacion;
            if ($r > 0) {
                $valoresRecuperacionMuestra[] = $r;
            }
        }

        /*
         * 3. Regla de negocio:
         * - Si el grupo YA tiene leyes de humedad/recuperación registradas, mandan
         *   las del grupo: las de la muestra no se mezclan con ellas.
         * - Si el grupo no tiene leyes, se toman las de la muestra.
         */
        $promedioHumedad = $humedadGrupo > 0
            ? $humedadGrupo
            : (count($valoresHumedadMuestra) > 0
                ? (array_sum($valoresHumedadMuestra) / count($valoresHumedadMuestra))
                : null);

        $promedioRecuperacion = $recupGrupo > 0
            ? $recupGrupo
            : (count($valoresRecuperacionMuestra) > 0
                ? (array_sum($valoresRecuperacionMuestra) / count($valoresRecuperacionMuestra))
                : null);

        // 4. Asociar análisis de cada muestra al grupo destino
        $maxEnsayo = (int) (DB::table('analisis_mineral')
            ->where('id_grupo_analisis', $idGrupoDestino)
            ->max('numero_ensayo') ?? 0);

        foreach ($idsMuestraExterna as $idMuestra) {
            $idMuestra = (int) $idMuestra;
            $analisisMuestra = DB::table('analisis_mineral')
                ->where('id_muestra_externa', $idMuestra)
                ->orderBy('id', 'asc')
                ->get();

            if ($analisisMuestra->count() > 0) {
                foreach ($analisisMuestra as $am) {
                    $maxEnsayo++;
                    DB::table('analisis_mineral')
                        ->where('id', $am->id)
                        ->update([
                            'id_grupo_analisis' => $idGrupoDestino,
                            'numero_ensayo' => $maxEnsayo,
                            'sin_lote' => 0,
                        ]);
                }
            } else {
                $yaAsociado = DB::table('analisis_mineral')
                    ->where('id_muestra_externa', $idMuestra)
                    ->where('id_grupo_analisis', $idGrupoDestino)
                    ->exists();

                if (! $yaAsociado) {
                    $maxEnsayo++;
                    DB::table('analisis_mineral')->insert([
                        'id_grupo_analisis' => $idGrupoDestino,
                        'id_muestra_externa' => $idMuestra,
                        'id_laboratorio' => null,
                        'asumido_por' => 'Proveedor',
                        'numero_ensayo' => $maxEnsayo,
                        'tipo_origen' => 'Externo',
                        'sin_lote' => 0,
                        'documentos' => json_encode([]),
                        'ley_oro' => 0.000,
                        'ley_plata' => 0.000,
                        'ley_humedad' => 0.000,
                        'ley_recuperacion' => 0.000,
                        'ley_oro_confirmada' => 0,
                        'ley_plata_confirmada' => 0,
                        'id_empleado_registro' => (int) (auth()->id() ?? 1),
                        'log_cambios' => json_encode([]),
                        'created_at' => now(),
                    ]);
                }
            }
        }

        // 5. Aplicar los promedios al grupo de análisis y a todos los análisis del grupo
        $updateGrupo = [];
        if ($promedioHumedad !== null) {
            $promHumedad = round($promedioHumedad, 3);
            $updateGrupo['ley_humedad_cierre'] = $promHumedad;
            DB::table('analisis_mineral')
                ->where('id_grupo_analisis', $idGrupoDestino)
                ->update(['ley_humedad' => $promHumedad]);
        }

        if ($promedioRecuperacion !== null) {
            $promRecup = round($promedioRecuperacion, 3);
            $updateGrupo['ley_recuperacion_cierre'] = $promRecup;
            DB::table('analisis_mineral')
                ->where('id_grupo_analisis', $idGrupoDestino)
                ->update(['ley_recuperacion' => $promRecup]);
        }

        if (! empty($updateGrupo)) {
            DB::table('grupo_analisis')
                ->where('id', $idGrupoDestino)
                ->update($updateGrupo);
        }

        return true;
    }

    /**
     * Asociar muestra externa a un grupo de análisis de un lote
     */
    public static function asociar_muestra_a_grupo(int $idMuestraExterna, int $idGrupoDestino): bool
    {
        return self::asociar_muestras_multiples_a_grupo([$idMuestraExterna], $idGrupoDestino);
    }

    /**
     * Obtener muestras asociadas por grupo de análisis agrupadas por muestra
     */
    public static function get_muestras_asociadas_por_grupo(int $idGrupo): array
    {
        return DB::select('
            SELECT
                me.id AS id_muestra_externa,
                me.correlativo,
                me.codigo_cliente,
                me.fecha_hora_ingreso,
                p.razon_social AS proveedor_nombre,
                GROUP_CONCAT(DISTINCT COALESCE(lab.nombre, "Sin Laboratorio") ORDER BY lab.nombre SEPARATOR ", ") AS laboratorio_nombre,
                COUNT(am.id) AS total_ensayos,
                MIN(am.created_at) AS created_at
            FROM analisis_mineral am
            INNER JOIN muestra_externa me ON am.id_muestra_externa = me.id
            LEFT JOIN proveedor p ON me.id_proveedor_minero = p.id
            LEFT JOIN laboratorio lab ON am.id_laboratorio = lab.id
            WHERE am.id_grupo_analisis = :id_grupo
              AND am.id_muestra_externa IS NOT NULL
              AND am.id_muestra_externa > 0
            GROUP BY me.id, me.codigo_cliente, me.correlativo, me.fecha_hora_ingreso, p.razon_social
            ORDER BY me.id ASC
        ', ['id_grupo' => $idGrupo]);
    }
}
