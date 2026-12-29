<?php

namespace App\Modules\RecepcionUnidades\Data;

use App\Data\LotesMineralDisponiblesData;
use App\Models\Empresa;
use App\Models\Guia;
use App\Models\LoteMineral;
use App\Models\RecepcionUnidad;
use App\Models\RecepcionVisita;
use App\Models\RecepcionVisitaDetalle;
use App\Shared\Enums\_Generic\EstadoBase;
use App\Shared\Enums\_Generic\EstadoPesaje;
use App\Shared\Enums\_Generic\EstadoUnidad;
use App\Shared\Enums\_Generic\EstadoVisita;
use App\Shared\Enums\_Generic\MotivoTraslado;
use App\Shared\Enums\_Generic\Periodo;
use App\Shared\Helpers\CamposBloqueadosHelper;
use App\Shared\Helpers\CorrelativoHelper;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class RecepcionUnidadesData
{
    /**
     * Momentos válidos de la tabla unificada `guia`.
     *
     * @var array<int, string>
     */
    public const MOMENTOS_VALIDOS = ['Entrada', 'Salida'];

    /**
     * Emisores válidos de la tabla unificada `guia`.
     *
     * @var array<int, string>
     */
    public const EMISORES_VALIDOS = ['Empresa', 'Proveedor', 'Cliente'];

    /**
     * Obtener lista de recepciones/programaciones de unidades con filtros dinámicos,
     * o un registro único por ID usando la misma consulta SQL y normalización.
     *
     * @param  array<string, mixed>  $filters
     * @return array<int, object>
     */
    public static function get_recepciones(array $filters = [], ?int $id = null): array
    {
        $sql = '
        SELECT
            ru.id,
            ru.id_empleado_recepcion AS id_empleado_registro,
            CONCAT(emp_reg.nombre, " ", emp_reg.apellido) AS empleado_registro_nombre,
            ru.id_vehiculo,
            v.placa AS vehiculo_placa,
            ru.id_vehiculo_carreta,
            vc.placa AS vehiculo_carreta_placa,
            ru.id_empresa_transporte,
            et.razon_social AS empresa_transporte_razon_social,
            ru.id_tipo_vehiculo,
            tv.nombre AS tipo_vehiculo_nombre,
            ru.id_conductor,
            CONCAT(c.nombre, " ", c.apellido) AS conductor_nombre_completo,
            c.dni AS conductor_dni,
            c.numero_licencia AS conductor_numero_licencia,
            ru.tipo_ingreso,
            ru.id_despacho,
            d.correlativo AS despacho_correlativo,
            d.id_cliente AS despacho_cliente_id,
            dc.razon_social AS despacho_cliente_razon_social,
            d.id_empresa AS despacho_empresa_id,
            d.id_punto_destino AS despacho_punto_destino_id,
            ru.estado_despacho,
            ru.fecha_llegada_cliente,
            ru.fecha_hora_ingreso,
            ru.evidencias,
            ru.observacion,
            ru.log_cambios,
            ru.estado,
            ru.estado_salida,
            ru.fecha_hora_salida,
            ru.observacion_salida,
            ru.id_sucursal,
            ru.fecha_hora_inicio_pesaje,
            ru.fecha_hora_final_pesaje,
            ru.estado_pesaje,
            ru.id_empleado_autoriza,
            CONCAT(emp_aut.nombre, " ", emp_aut.apellido) AS empleado_autoriza_nombre,
            ru.id_empleado_recepcion,
            CONCAT(emp_rec.nombre, " ", emp_rec.apellido) AS empleado_recepcion_nombre,
            ru.es_programacion,
            ru.fecha_estimada_llegada,
            ru.estado_ingreso,
            ru.es_recepcion_ficticia,
            ru.id_ticket_recepcion_unidades,
            ru.campos_bloqueados,
            tru.correlativo AS ticket_correlativo,
            tru.numero_correlativo AS ticket_numero_correlativo,
            ru.created_at
        FROM
            recepcion_unidad ru
        LEFT JOIN ticket_recepcion_unidades tru ON tru.id = ru.id_ticket_recepcion_unidades
        LEFT JOIN empleado emp_reg ON emp_reg.id = ru.id_empleado_recepcion
        LEFT JOIN vehiculo v ON v.id = ru.id_vehiculo
        LEFT JOIN vehiculo vc ON vc.id = ru.id_vehiculo_carreta
        INNER JOIN empresa_transporte et ON et.id = ru.id_empresa_transporte
        LEFT JOIN tipo_vehiculo tv ON tv.id = ru.id_tipo_vehiculo
        LEFT JOIN conductor c ON c.id = ru.id_conductor
        LEFT JOIN despacho d ON d.id = ru.id_despacho
        LEFT JOIN cliente dc ON dc.id = d.id_cliente
        LEFT JOIN empleado emp_aut ON emp_aut.id = ru.id_empleado_autoriza
        LEFT JOIN empleado emp_rec ON emp_rec.id = ru.id_empleado_recepcion
        WHERE 1 = 1
            AND ru.es_recepcion_ficticia = 0
        ';

        $params = [];

        if ($id !== null) {
            $sql .= ' AND ru.id = :id LIMIT 1';
            $params['id'] = $id;
        } else {
            if (! empty($filters['solo_programaciones'])) {
                $sql .= ' AND ru.es_programacion = 1';
            }

            $estadoConfirmacion = $filters['estado_confirmacion'] ?? null;
            if ($estadoConfirmacion === 'pendientes' || ($estadoConfirmacion === null && ($filters['solo_pendientes'] ?? false) === true)) {
                $sql .= ' AND ru.fecha_hora_ingreso IS NULL';
            } elseif ($estadoConfirmacion === 'confirmadas') {
                $sql .= ' AND ru.fecha_hora_ingreso IS NOT NULL';
            }

            $esOrdenProgramacion = ! empty($filters['orden_programacion']);

            if (! empty($filters['fecha_inicio'])) {
                if ($esOrdenProgramacion) {
                    $sql .= ' AND ((ru.es_programacion = 1 AND ru.fecha_hora_ingreso IS NULL) OR DATE(COALESCE(ru.fecha_hora_ingreso, ru.fecha_estimada_llegada, ru.created_at)) >= :fecha_inicio)';
                    $params['fecha_inicio'] = $filters['fecha_inicio'];
                } else {
                    $sql .= ' AND ((ru.es_programacion = 1 AND ru.fecha_hora_ingreso IS NULL) OR COALESCE(ru.fecha_hora_ingreso, ru.created_at) >= :fecha_inicio)';
                    $params['fecha_inicio'] = $filters['fecha_inicio'].' 00:00:00';
                }
            }

            if (! empty($filters['fecha_fin'])) {
                if ($esOrdenProgramacion) {
                    $sql .= ' AND ((ru.es_programacion = 1 AND ru.fecha_hora_ingreso IS NULL) OR DATE(COALESCE(ru.fecha_hora_ingreso, ru.fecha_estimada_llegada, ru.created_at)) <= :fecha_fin)';
                    $params['fecha_fin'] = $filters['fecha_fin'];
                } else {
                    $sql .= ' AND ((ru.es_programacion = 1 AND ru.fecha_hora_ingreso IS NULL) OR COALESCE(ru.fecha_hora_ingreso, ru.created_at) <= :fecha_fin)';
                    $params['fecha_fin'] = $filters['fecha_fin'].' 23:59:59';
                }
            }

            if (! empty($filters['placa'])) {
                $sql .= ' AND v.placa LIKE :placa';
                $params['placa'] = '%'.$filters['placa'].'%';
            }

            if (! empty($filters['id_empresa_transporte'])) {
                $sql .= ' AND ru.id_empresa_transporte = :id_empresa_transporte';
                $params['id_empresa_transporte'] = (int) $filters['id_empresa_transporte'];
            }

            if (! empty($filters['tipo_ingreso'])) {
                $sql .= ' AND ru.tipo_ingreso = :tipo_ingreso';
                $params['tipo_ingreso'] = $filters['tipo_ingreso'];
            }

            if ($esOrdenProgramacion) {
                $sql .= ' ORDER BY
                    CASE
                        WHEN ru.es_programacion = 1 AND ru.fecha_hora_ingreso IS NULL THEN 0
                        ELSE 1
                    END ASC,
                    COALESCE(ru.fecha_hora_ingreso, ru.fecha_estimada_llegada, ru.created_at) DESC;';
            } else {
                $sql .= ' ORDER BY
                    CASE
                        WHEN ru.es_programacion = 1 AND ru.fecha_hora_ingreso IS NULL THEN 0
                        WHEN ru.estado = \'En Planta\' THEN 1
                        WHEN ru.estado = \'Fuera de Planta\' THEN 3
                        ELSE 2
                    END ASC,
                    COALESCE(ru.fecha_hora_ingreso, ru.fecha_estimada_llegada, ru.created_at) DESC;';
            }
        }

        $results = DB::select($sql, $params);

        $ids = array_map(static fn ($item) => (int) $item->id, $results);
        $proveedoresPorRecepcion = self::get_proveedores_por_recepcion($ids);
        $clientesPorRecepcion = self::get_clientes_por_recepcion($ids);
        $guiasPorRecepcion = self::get_guias_por_recepcion($ids);

        foreach ($results as $item) {
            $idRecep = (int) $item->id;
            $item->es_programacion = (int) ($item->es_programacion ?? 0) === 1;
            $item->es_recepcion_ficticia = (int) ($item->es_recepcion_ficticia ?? 0) === 1;
            $item->evidencias = self::normalizar_evidencias($item->evidencias ?? null);
            $item->log_cambios = self::normalizar_log_cambios($item->log_cambios ?? null);

            $guiasUnidad = $guiasPorRecepcion[$idRecep] ?? [];
            $guiasEntrada = array_values(array_filter(
                $guiasUnidad,
                static fn (array $g): bool => ($g['momento'] ?? 'Entrada') === 'Entrada'
            ));
            $guiasSalida = array_values(array_filter(
                $guiasUnidad,
                static fn (array $g): bool => ($g['momento'] ?? '') === 'Salida'
            ));

            self::hidratar_contrato_guias(
                $item,
                $proveedoresPorRecepcion[$idRecep] ?? [],
                $clientesPorRecepcion[$idRecep] ?? [],
                $guiasEntrada,
                $guiasSalida
            );
            $item->campos_bloqueados = CamposBloqueadosHelper::normalizar($item->campos_bloqueados ?? null);
        }

        return $results;
    }

    /**
     * Obtener recepción específica por su ID (reutiliza la consulta unificada de `get_recepciones`).
     */
    public static function get_recepcion_by_id(int $id): ?array
    {
        $rows = self::get_recepciones([], $id);

        return isset($rows[0]) ? (array) $rows[0] : null;
    }

    /**
     * Normalizar log_cambios JSON.
     */
    private static function normalizar_log_cambios(mixed $log): array
    {
        if (empty($log)) {
            return [];
        }
        if (is_array($log)) {
            return $log;
        }
        $decoded = json_decode((string) $log, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Normalizar evidencias a la estructura IArchivo[] esperada por el frontend.
     */
    private static function normalizar_evidencias(mixed $evidencias): array
    {
        if (empty($evidencias)) {
            return [];
        }
        $arr = is_string($evidencias) ? (json_decode($evidencias, true) ?? []) : (array) $evidencias;
        if (! is_array($arr)) {
            return [];
        }

        return array_values(array_map(function ($item) {
            if (is_string($item)) {
                $nombre = pathinfo(parse_url($item, PHP_URL_PATH) ?? '', PATHINFO_FILENAME);
                $ext = pathinfo(parse_url($item, PHP_URL_PATH) ?? '', PATHINFO_EXTENSION);

                return [
                    'url' => $item,
                    'path_relativo' => str_replace(asset('storage/').'/', '', $item),
                    'nombre_original' => $nombre ?: 'archivo',
                    'extension' => $ext ?: 'bin',
                ];
            }

            return $item;
        }, $arr));
    }

    /**
     * Obtener los datos de guías (documentos y textos) de una recepción
     * desde la tabla unificada `guia` (`momento = 'Entrada'`).
     */
    public static function get_archivos_guias_recepcion(int $idRecepcion): ?object
    {
        $row = DB::table('recepcion_unidad')
            ->where('id', $idRecepcion)
            ->first([
                'id',
                'id_vehiculo',
                'id_vehiculo_carreta',
                'id_conductor',
                'id_empresa_transporte',
            ]);

        if (! $row) {
            return null;
        }

        $guias = self::get_guias($idRecepcion, 'Entrada');
        $proveedores = self::get_proveedores_recepcion((int) $row->id);
        $guiaPrincipal = self::guia_principal($guias, $proveedores[0]['id_proveedor'] ?? null);

        $row->guias = $guias;
        $row->proveedores = $proveedores;
        $row->guia_remitente = $guiaPrincipal['guia_remitente'] ?? null;
        $row->guia_transportista = $guiaPrincipal['guia_transportista'] ?? null;
        $row->documentos = [
            'guia_remitente' => $guiaPrincipal['guia_remitente_archivo'] ?? null,
            'guia_transportista' => $guiaPrincipal['guia_transportista_archivo'] ?? null,
        ];

        return $row;
    }

    /**
     * Normalizar un array de guías al contrato compartido del sistema.
     * Mantiene compatibilidad con módulos externos que lo invocan directamente.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function normalizar_guias(mixed $valor): array
    {
        if (empty($valor)) {
            return [];
        }

        $arr = is_string($valor) ? (json_decode($valor, true) ?? []) : (array) $valor;
        if (! is_array($arr)) {
            return [];
        }

        $guias = [];
        foreach ($arr as $entrada) {
            if (! is_array($entrada)) {
                continue;
            }

            $esInterno = (bool) ($entrada['es_interno'] ?? (($entrada['emisor'] ?? '') === 'Empresa'));
            $idProveedor = isset($entrada['id_proveedor_emisor']) && $entrada['id_proveedor_emisor'] !== null
                ? (int) $entrada['id_proveedor_emisor']
                : (isset($entrada['id_proveedor']) ? (int) $entrada['id_proveedor'] : 0);
            $idCliente = isset($entrada['id_cliente_emisor']) && $entrada['id_cliente_emisor'] !== null
                ? (int) $entrada['id_cliente_emisor']
                : null;
            $emisor = self::resolver_emisor($entrada['emisor'] ?? null, $esInterno, $idProveedor, $idCliente);

            if ($idProveedor < 0) {
                $idProveedor = 0;
            }

            $guias[] = [
                'id' => isset($entrada['id']) && $entrada['id'] !== null ? (int) $entrada['id'] : null,
                'momento' => isset($entrada['momento']) && in_array($entrada['momento'], self::MOMENTOS_VALIDOS, true)
                    ? (string) $entrada['momento']
                    : 'Entrada',
                'emisor' => $emisor,
                'id_empresa_emisora' => isset($entrada['id_empresa_emisora']) && $entrada['id_empresa_emisora'] !== null
                    ? (int) $entrada['id_empresa_emisora']
                    : null,
                'id_cliente_emisor' => $idCliente !== null && $idCliente > 0 ? $idCliente : null,
                'id_proveedor_emisor' => $idProveedor > 0 ? $idProveedor : null,
                'id_proveedor' => $idProveedor,
                'guia_remitente' => isset($entrada['guia_remitente']) && $entrada['guia_remitente'] !== null
                    ? (string) $entrada['guia_remitente']
                    : '',
                'guia_transportista' => isset($entrada['guia_transportista']) && $entrada['guia_transportista'] !== null
                    ? (string) $entrada['guia_transportista']
                    : '',
                'guia_remitente_archivo' => self::normalizar_archivo_guia($entrada['guia_remitente_archivo'] ?? null),
                'guia_transportista_archivo' => self::normalizar_archivo_guia($entrada['guia_transportista_archivo'] ?? null),
                'es_interno' => $emisor === 'Empresa',
            ];
        }

        return $guias;
    }

    /**
     * Normalizar un archivo de guía a la forma `IArchivo`.
     *
     * @return array{url: string, path_relativo: string, nombre_original: ?string, extension: ?string}|null
     */
    private static function normalizar_archivo_guia(mixed $archivo): ?array
    {
        if (empty($archivo)) {
            return null;
        }

        if (is_string($archivo)) {
            $ruta = trim($archivo);
            if ($ruta === '') {
                return null;
            }

            $esUrlAbsoluta = str_starts_with($ruta, 'http://') || str_starts_with($ruta, 'https://');

            return [
                'url' => $esUrlAbsoluta ? $ruta : asset('storage/'.$ruta),
                'path_relativo' => $ruta,
                'nombre_original' => null,
                'extension' => null,
            ];
        }

        if (! is_array($archivo)) {
            return null;
        }

        $url = isset($archivo['url']) ? (string) $archivo['url'] : '';
        if ($url === '') {
            return null;
        }

        return [
            'url' => $url,
            'path_relativo' => isset($archivo['path_relativo']) ? (string) $archivo['path_relativo'] : '',
            'nombre_original' => isset($archivo['nombre_original']) ? (string) $archivo['nombre_original'] : null,
            'extension' => isset($archivo['extension']) ? (string) $archivo['extension'] : null,
        ];
    }

    /**
     * @deprecated Compatibilidad para módulos que todavía la referencian.
     */
    public static function normalizar_documentos_programacion(mixed $val): array
    {
        if (empty($val)) {
            return ['guia_remitente' => null, 'guia_transportista' => null];
        }
        $arr = is_string($val) ? (json_decode($val, true) ?? []) : (array) $val;
        if (! is_array($arr)) {
            return ['guia_remitente' => null, 'guia_transportista' => null];
        }

        $result = ['guia_remitente' => null, 'guia_transportista' => null];
        foreach (['guia_remitente', 'guia_transportista'] as $key) {
            if (isset($arr[$key]) && is_array($arr[$key]) && ! empty($arr[$key]['url'])) {
                $result[$key] = [
                    'url' => $arr[$key]['url'] ?? '',
                    'path_relativo' => $arr[$key]['path_relativo'] ?? '',
                    'nombre_original' => $arr[$key]['nombre_original'] ?? null,
                    'extension' => $arr[$key]['extension'] ?? null,
                ];
            }
        }

        return $result;
    }

    /**
     * Proveedores de varias recepciones en una sola consulta.
     *
     * @param  array<int, int>  $idsRecepcion
     * @return array<int, array<int, array{id_proveedor: int, razon_social: string, ruc: ?string}>>
     */
    public static function get_proveedores_por_recepcion(array $idsRecepcion): array
    {
        $ids = self::limpiar_ids($idsRecepcion);
        if (empty($ids)) {
            return [];
        }

        $rows = DB::table('proveedor_recepcion as pr')
            ->leftJoin('proveedor as p', 'p.id', '=', 'pr.id_proveedor_minero')
            ->whereIn('pr.id_recepcion_unidad', $ids)
            ->orderBy('pr.id_recepcion_unidad')
            ->orderBy('pr.id')
            ->get([
                'pr.id_recepcion_unidad',
                'pr.id_proveedor_minero',
                'p.razon_social',
                'p.ruc',
            ]);

        $porRecepcion = [];
        foreach ($rows as $row) {
            $porRecepcion[(int) $row->id_recepcion_unidad][] = [
                'id_proveedor' => (int) $row->id_proveedor_minero,
                'razon_social' => $row->razon_social !== null ? (string) $row->razon_social : '',
                'ruc' => $row->ruc !== null ? (string) $row->ruc : null,
            ];
        }

        return $porRecepcion;
    }

    /**
     * Proveedores de una recepción.
     *
     * @return array<int, array{id_proveedor: int, razon_social: string, ruc: ?string}>
     */
    public static function get_proveedores_recepcion(int $idRecepcion): array
    {
        return self::get_proveedores_por_recepcion([$idRecepcion])[$idRecepcion] ?? [];
    }

    /**
     * Sincronizar la lista de proveedores de una recepción.
     *
     * @param  array<int, int>  $idsProveedor
     * @return array<int, array{id_proveedor: int, razon_social: string, ruc: ?string}>
     */
    public static function sync_proveedores_recepcion(int $idRecepcion, array $idsProveedor): array
    {
        $ids = [];
        foreach ($idsProveedor as $id) {
            $id = (int) $id;
            if ($id <= 0) {
                continue;
            }
            if (in_array($id, $ids, true)) {
                throw new \InvalidArgumentException('La lista de proveedores contiene el proveedor '.$id.' más de una vez.');
            }
            $ids[] = $id;
        }

        if (! empty($ids)) {
            $existentes = DB::table('proveedor')
                ->whereIn('id', $ids)
                ->pluck('id')
                ->map(static fn ($id) => (int) $id)
                ->all();

            $faltantes = array_values(array_diff($ids, $existentes));
            if (! empty($faltantes)) {
                throw new \InvalidArgumentException('Los siguientes proveedores no existen: '.implode(', ', $faltantes).'.');
            }
        }

        DB::transaction(function () use ($idRecepcion, $ids) {
            DB::table('proveedor_recepcion')
                ->where('id_recepcion_unidad', $idRecepcion)
                ->delete();

            if (empty($ids)) {
                return;
            }

            $filas = [];
            foreach ($ids as $id) {
                $filas[] = [
                    'id_recepcion_unidad' => $idRecepcion,
                    'id_proveedor_minero' => $id,
                ];
            }

            DB::table('proveedor_recepcion')->insert($filas);
        });

        return self::get_proveedores_recepcion($idRecepcion);
    }

    /**
     * Clientes de varias recepciones en una sola consulta.
     * Protegido con Schema::hasTable('cliente_recepcion') mientras no se ejecute ejecuta-tu.sql.
     *
     * @param  array<int, int>  $idsRecepcion
     * @return array<int, array<int, array{id_cliente: int, razon_social: string, ruc: ?string}>>
     */
    public static function get_clientes_por_recepcion(array $idsRecepcion): array
    {
        if (! Schema::hasTable('cliente_recepcion')) {
            return [];
        }

        $ids = self::limpiar_ids($idsRecepcion);
        if (empty($ids)) {
            return [];
        }

        $rows = DB::table('cliente_recepcion as cr')
            ->leftJoin('cliente as cl', 'cl.id', '=', 'cr.id_cliente')
            ->whereIn('cr.id_recepcion_unidad', $ids)
            ->orderBy('cr.id_recepcion_unidad')
            ->orderBy('cr.id')
            ->get([
                'cr.id_recepcion_unidad',
                'cr.id_cliente',
                'cl.razon_social',
                'cl.ruc',
            ]);

        $porRecepcion = [];
        foreach ($rows as $row) {
            $porRecepcion[(int) $row->id_recepcion_unidad][] = [
                'id_cliente' => (int) $row->id_cliente,
                'razon_social' => $row->razon_social !== null ? (string) $row->razon_social : '',
                'ruc' => $row->ruc !== null ? (string) $row->ruc : null,
            ];
        }

        return $porRecepcion;
    }

    /**
     * Clientes de una recepción.
     *
     * @return array<int, array{id_cliente: int, razon_social: string, ruc: ?string}>
     */
    public static function get_clientes_recepcion(int $idRecepcion): array
    {
        return self::get_clientes_por_recepcion([$idRecepcion])[$idRecepcion] ?? [];
    }

    /**
     * Sincronizar la lista de clientes de una recepción.
     *
     * @param  array<int, int>  $idsCliente
     * @return array<int, array{id_cliente: int, razon_social: string, ruc: ?string}>
     */
    public static function sync_clientes_recepcion(int $idRecepcion, array $idsCliente): array
    {
        if (! Schema::hasTable('cliente_recepcion')) {
            throw new \InvalidArgumentException('La tabla cliente_recepcion aún no existe en la base de datos.');
        }

        $ids = [];
        foreach ($idsCliente as $id) {
            $id = (int) $id;
            if ($id <= 0) {
                continue;
            }
            if (in_array($id, $ids, true)) {
                throw new \InvalidArgumentException('La lista de clientes contiene el cliente '.$id.' más de una vez.');
            }
            $ids[] = $id;
        }

        if (! empty($ids)) {
            $existentes = DB::table('cliente')
                ->whereIn('id', $ids)
                ->pluck('id')
                ->map(static fn ($id) => (int) $id)
                ->all();

            $faltantes = array_values(array_diff($ids, $existentes));
            if (! empty($faltantes)) {
                throw new \InvalidArgumentException('Los siguientes clientes no existen: '.implode(', ', $faltantes).'.');
            }
        }

        DB::transaction(function () use ($idRecepcion, $ids) {
            DB::table('cliente_recepcion')
                ->where('id_recepcion_unidad', $idRecepcion)
                ->delete();

            if (empty($ids)) {
                return;
            }

            $filas = [];
            foreach ($ids as $id) {
                $filas[] = [
                    'id_recepcion_unidad' => $idRecepcion,
                    'id_cliente' => $id,
                ];
            }

            DB::table('cliente_recepcion')->insert($filas);
        });

        return self::get_clientes_recepcion($idRecepcion);
    }

    /**
     * Leer guías unificadas de múltiples recepciones desde la tabla `guia`.
     *
     * @param  array<int, int>  $idsRecepcion
     * @return array<int, array<int, array<string, mixed>>>
     */
    public static function get_guias_por_recepcion(array $idsRecepcion, ?string $momento = null): array
    {
        $ids = self::limpiar_ids($idsRecepcion);
        if (empty($ids)) {
            return [];
        }

        $query = DB::table('guia as g')
            ->leftJoin('punto_guia as po', 'po.id', '=', 'g.id_punto_origen')
            ->leftJoin('punto_guia as pd', 'pd.id', '=', 'g.id_punto_destino')
            ->leftJoin('empresa as e', 'e.id', '=', 'g.id_empresa_emisora')
            ->leftJoin('cliente as cl', 'cl.id', '=', 'g.id_cliente_emisor')
            ->leftJoin('proveedor as p', 'p.id', '=', 'g.id_proveedor_emisor')
            ->leftJoin('concesion as con', 'con.id', '=', 'g.id_concesion')
            ->whereIn('g.id_recepcion_unidad', $ids)
            ->where('g.estado', EstadoBase::Activo->value)
            ->orderBy('g.id_recepcion_unidad')
            ->orderBy('g.id');

        if ($momento !== null && in_array($momento, self::MOMENTOS_VALIDOS, true)) {
            $query->where('g.momento', $momento);
        }

        $rows = $query->get([
            'g.id',
            'g.id_recepcion_unidad',
            'g.id_empleado_registro',
            'g.id_punto_origen',
            'po.direccion as punto_origen_direccion',
            'g.id_punto_destino',
            'pd.direccion as punto_destino_direccion',
            'g.momento',
            'g.emisor',
            'g.id_empresa_emisora',
            'e.razon_social as empresa_emisora_razon_social',
            'g.id_cliente_emisor',
            'cl.razon_social as cliente_emisor_razon_social',
            'g.id_proveedor_emisor',
            'p.razon_social as proveedor_emisor_razon_social',
            'g.id_concesion',
            'con.nombre as concesion_nombre',
            'con.codigo_reinfo as concesion_codigo_reinfo',
            'g.guia_remitente',
            'g.guia_transportista',
            'g.sin_guia_transportista',
            'g.con_no_conformidad',
            'g.peso_guia_remision',
            'g.peso_vehicular_total',
            'g.motivo_traslado',
            'g.numero_contacto',
            'g.fecha_inicio_traslado',
            'g.fecha_emision',
            'g.fecha_en_planta',
            'g.documentos',
            'g.campos_bloqueados',
            'g.created_at',
            'g.estado',
        ]);

        $porRecepcion = [];
        foreach ($rows as $row) {
            $docs = self::decodificar_documentos_guia($row->documentos ?? null);
            $idProveedor = $row->id_proveedor_emisor !== null ? (int) $row->id_proveedor_emisor : 0;
            $idCliente = $row->id_cliente_emisor !== null ? (int) $row->id_cliente_emisor : null;
            $emisor = (string) ($row->emisor ?? 'Proveedor');

            $porRecepcion[(int) $row->id_recepcion_unidad][] = [
                'id' => (int) $row->id,
                'id_empleado_registro' => $row->id_empleado_registro !== null ? (int) $row->id_empleado_registro : null,
                'id_recepcion_unidad' => (int) $row->id_recepcion_unidad,
                'id_punto_origen' => $row->id_punto_origen !== null ? (int) $row->id_punto_origen : null,
                'punto_origen_direccion' => $row->punto_origen_direccion !== null ? (string) $row->punto_origen_direccion : null,
                'id_punto_destino' => $row->id_punto_destino !== null ? (int) $row->id_punto_destino : null,
                'punto_destino_direccion' => $row->punto_destino_direccion !== null ? (string) $row->punto_destino_direccion : null,
                'momento' => (string) ($row->momento ?? 'Entrada'),
                'emisor' => $emisor,
                'id_empresa_emisora' => $row->id_empresa_emisora !== null ? (int) $row->id_empresa_emisora : null,
                'empresa_emisora_razon_social' => $row->empresa_emisora_razon_social !== null ? (string) $row->empresa_emisora_razon_social : null,
                'id_cliente_emisor' => $idCliente,
                'cliente_emisor_razon_social' => $row->cliente_emisor_razon_social !== null ? (string) $row->cliente_emisor_razon_social : null,
                'id_proveedor_emisor' => $idProveedor > 0 ? $idProveedor : null,
                'proveedor_emisor_razon_social' => $row->proveedor_emisor_razon_social !== null ? (string) $row->proveedor_emisor_razon_social : null,
                'id_proveedor' => $idProveedor,
                'id_concesion' => $row->id_concesion !== null ? (int) $row->id_concesion : null,
                'concesion_nombre' => $row->concesion_nombre !== null ? (string) $row->concesion_nombre : null,
                'concesion_codigo_reinfo' => $row->concesion_codigo_reinfo !== null ? (string) $row->concesion_codigo_reinfo : null,
                'guia_remitente' => $row->guia_remitente !== null ? (string) $row->guia_remitente : '',
                'guia_transportista' => $row->guia_transportista !== null ? (string) $row->guia_transportista : '',
                'guia_remitente_archivo' => self::normalizar_archivo_guia($docs['guia_remitente'] ?? null),
                'guia_transportista_archivo' => self::normalizar_archivo_guia($docs['guia_transportista'] ?? null),
                'documentos' => $docs,
                'sin_guia_transportista' => (bool) ($row->sin_guia_transportista ?? false),
                'con_no_conformidad' => (bool) ($row->con_no_conformidad ?? false),
                'peso_guia_remision' => $row->peso_guia_remision !== null ? (float) $row->peso_guia_remision : 0.0,
                'peso_vehicular_total' => $row->peso_vehicular_total !== null ? (float) $row->peso_vehicular_total : 0.0,
                'motivo_traslado' => $row->motivo_traslado !== null ? (string) $row->motivo_traslado : null,
                'numero_contacto' => $row->numero_contacto !== null ? (string) $row->numero_contacto : null,
                'fecha_inicio_traslado' => $row->fecha_inicio_traslado,
                'fecha_emision' => $row->fecha_emision,
                'fecha_en_planta' => $row->fecha_en_planta,
                'created_at' => $row->created_at,
                'es_interno' => $emisor === 'Empresa',
                'campos_bloqueados' => CamposBloqueadosHelper::normalizar($row->campos_bloqueados ?? null),
                'estado' => (string) ($row->estado ?? EstadoBase::Activo->value),
            ];
        }

        return $porRecepcion;
    }

    /**
     * Decodificar la columna JSON `documentos` de la tabla `guia`.
     *
     * @return array<string, mixed>
     */
    private static function decodificar_documentos_guia(mixed $raw): array
    {
        if (empty($raw)) {
            return [];
        }
        if (is_array($raw)) {
            return $raw;
        }
        $decoded = json_decode((string) $raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Guías normalizadas de una recepción desde la tabla unificada `guia`.
     *
     * @param  string|null  $momento  'Entrada', 'Salida' o null para ambos.
     * @return array<int, array<string, mixed>>
     */
    public static function get_guias(int $idRecepcion, ?string $momento = 'Entrada'): array
    {
        return self::get_guias_por_recepcion([$idRecepcion], $momento)[$idRecepcion] ?? [];
    }

    /**
     * Guías de SALIDA normalizadas de una recepción desde la tabla unificada `guia`.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function get_guias_salida(int $idRecepcion): array
    {
        return self::get_guias($idRecepcion, 'Salida');
    }

    /**
     * Validar y normalizar un array de guías para la tabla unificada `guia`.
     *
     * Reglas:
     *  - `emisor` debe ser 'Empresa', 'Proveedor' o 'Cliente'.
     *  - Máximo 1 guía por proveedor o cliente dentro del mismo momento.
     *  - Los proveedores/clientes indicados deben existir.
     *
     * @param  array<int, mixed>  $guias
     * @return array<int, array<string, mixed>>
     */
    public static function preparar_guias(array $guias, string $momento = 'Entrada'): array
    {
        if (! in_array($momento, self::MOMENTOS_VALIDOS, true)) {
            throw new \InvalidArgumentException('Momento de guía inválido: '.$momento.'.');
        }

        $normalizadas = [];
        $vistosProveedor = [];
        $vistosCliente = [];
        $idEmpresaFabero = null;

        foreach ($guias as $entrada) {
            if (! is_array($entrada)) {
                throw new \InvalidArgumentException('Cada guía debe ser un objeto válido.');
            }

            $esInterno = (bool) ($entrada['es_interno'] ?? (($entrada['emisor'] ?? '') === 'Empresa'));
            $idProveedor = isset($entrada['id_proveedor_emisor']) && $entrada['id_proveedor_emisor'] !== null && (int) $entrada['id_proveedor_emisor'] > 0
                ? (int) $entrada['id_proveedor_emisor']
                : (isset($entrada['id_proveedor']) ? (int) $entrada['id_proveedor'] : 0);
            $idCliente = isset($entrada['id_cliente_emisor']) && $entrada['id_cliente_emisor'] !== null
                ? (int) $entrada['id_cliente_emisor']
                : 0;

            if ($idProveedor < 0 || $idCliente < 0) {
                throw new \InvalidArgumentException('Los identificadores de proveedor/cliente en la guía no son válidos.');
            }

            $emisor = self::resolver_emisor($entrada['emisor'] ?? null, $esInterno, $idProveedor, $idCliente);

            if ($emisor === 'Proveedor' && $idProveedor > 0) {
                if (isset($vistosProveedor[$idProveedor])) {
                    throw new \InvalidArgumentException(
                        "Solo se permite 1 guía de {$momento} por proveedor en la misma recepción (máximo 2 en total: 1 Entrada y 1 Salida)."
                    );
                }
                $vistosProveedor[$idProveedor] = true;
            }

            if ($emisor === 'Cliente' && $idCliente > 0) {
                if (isset($vistosCliente[$idCliente])) {
                    throw new \InvalidArgumentException(
                        "Solo se permite 1 guía de {$momento} por cliente en la misma recepción (máximo 2 en total: 1 Entrada y 1 Salida)."
                    );
                }
                $vistosCliente[$idCliente] = true;
            }

            $idEmpresaEmisora = null;
            if ($emisor === 'Empresa') {
                if (! empty($entrada['id_empresa_emisora'])) {
                    $idEmpresaEmisora = (int) $entrada['id_empresa_emisora'];
                } else {
                    if ($idEmpresaFabero === null) {
                        $idEmpresaFabero = self::get_id_empresa_fabero();
                    }
                    $idEmpresaEmisora = $idEmpresaFabero;
                }
            }

            $archivoRemitente = self::normalizar_archivo_guia($entrada['guia_remitente_archivo'] ?? null);
            $archivoTransportista = self::normalizar_archivo_guia($entrada['guia_transportista_archivo'] ?? null);
            $docsPrevios = self::decodificar_documentos_guia($entrada['documentos'] ?? null);

            $documentos = array_merge($docsPrevios, [
                'guia_remitente' => $archivoRemitente,
                'guia_transportista' => $archivoTransportista,
            ]);

            $guiaRemitente = isset($entrada['guia_remitente']) && $entrada['guia_remitente'] !== null
                ? trim((string) $entrada['guia_remitente'])
                : '';
            $guiaTransportista = isset($entrada['guia_transportista']) && $entrada['guia_transportista'] !== null
                ? trim((string) $entrada['guia_transportista'])
                : '';

            $normalizadas[] = [
                'id' => ! empty($entrada['id']) ? (int) $entrada['id'] : null,
                'momento' => $momento,
                'emisor' => $emisor,
                'id_empresa_emisora' => $idEmpresaEmisora,
                'id_cliente_emisor' => ($emisor === 'Cliente' && $idCliente > 0) ? $idCliente : null,
                'id_proveedor_emisor' => ($emisor === 'Proveedor' && $idProveedor > 0) ? $idProveedor : null,
                'id_proveedor' => ($emisor === 'Proveedor' && $idProveedor > 0) ? $idProveedor : 0,
                'guia_remitente' => $guiaRemitente,
                'guia_transportista' => $guiaTransportista,
                'sin_guia_transportista' => ! empty($entrada['sin_guia_transportista']) && $guiaTransportista === '',
                'guia_remitente_archivo' => $archivoRemitente,
                'guia_transportista_archivo' => $archivoTransportista,
                'documentos' => $documentos,
                'es_interno' => $emisor === 'Empresa',
            ];
        }

        $idsProveedor = array_values(array_unique(array_filter(
            array_map(static fn (array $g): int => (int) ($g['id_proveedor_emisor'] ?? 0), $normalizadas),
            static fn (int $id): bool => $id > 0
        )));

        if (! empty($idsProveedor)) {
            $existentes = DB::table('proveedor')
                ->whereIn('id', $idsProveedor)
                ->pluck('id')
                ->map(static fn ($id) => (int) $id)
                ->all();

            $faltantes = array_values(array_diff($idsProveedor, $existentes));
            if (! empty($faltantes)) {
                throw new \InvalidArgumentException('Los siguientes proveedores no existen: '.implode(', ', $faltantes).'.');
            }
        }

        $idsCliente = array_values(array_unique(array_filter(
            array_map(static fn (array $g): int => (int) ($g['id_cliente_emisor'] ?? 0), $normalizadas),
            static fn (int $id): bool => $id > 0
        )));

        if (! empty($idsCliente)) {
            $existentes = DB::table('cliente')
                ->whereIn('id', $idsCliente)
                ->pluck('id')
                ->map(static fn ($id) => (int) $id)
                ->all();

            $faltantes = array_values(array_diff($idsCliente, $existentes));
            if (! empty($faltantes)) {
                throw new \InvalidArgumentException('Los siguientes clientes no existen: '.implode(', ', $faltantes).'.');
            }
        }

        return $normalizadas;
    }

    /**
     * Validar regla de negocio: máximo 2 guías por proveedor/cliente en una
     * misma recepción (1 de Entrada y 1 de Salida).
     *
     * @param  array<int, array<string, mixed>>  $normalizadas
     */
    public static function validar_limite_guias_entidad(
        int $idRecepcion,
        array $normalizadas,
        string $momento
    ): ?string {
        $otroMomento = $momento === 'Entrada' ? 'Salida' : 'Entrada';

        foreach ($normalizadas as $g) {
            if (($g['emisor'] ?? '') === 'Proveedor' && ! empty($g['id_proveedor_emisor'])) {
                $idProveedor = (int) $g['id_proveedor_emisor'];
                $countOtro = DB::table('guia')
                    ->where('id_recepcion_unidad', $idRecepcion)
                    ->where('estado', EstadoBase::Activo->value)
                    ->where('momento', $otroMomento)
                    ->where('id_proveedor_emisor', $idProveedor)
                    ->count();

                if ($countOtro > 1) {
                    return 'El proveedor ya supera el límite máximo de 2 guías (1 de Entrada y 1 de Salida) en esta recepción.';
                }
            }

            if (($g['emisor'] ?? '') === 'Cliente' && ! empty($g['id_cliente_emisor'])) {
                $idCliente = (int) $g['id_cliente_emisor'];
                $countOtro = DB::table('guia')
                    ->where('id_recepcion_unidad', $idRecepcion)
                    ->where('estado', EstadoBase::Activo->value)
                    ->where('momento', $otroMomento)
                    ->where('id_cliente_emisor', $idCliente)
                    ->count();

                if ($countOtro > 1) {
                    return 'El cliente ya supera el límite máximo de 2 guías (1 de Entrada y 1 de Salida) en esta recepción.';
                }
            }
        }

        return null;
    }

    /**
     * Resolver el valor de `emisor` garantizando uno de los 3 permitidos.
     */
    private static function resolver_emisor(mixed $emisorRaw, bool $esInterno, int $idProveedor, ?int $idCliente): string
    {
        if (is_string($emisorRaw) && in_array($emisorRaw, self::EMISORES_VALIDOS, true)) {
            return $emisorRaw;
        }
        if ($esInterno) {
            return 'Empresa';
        }
        if ($idCliente !== null && $idCliente > 0 && $idProveedor <= 0) {
            return 'Cliente';
        }

        return 'Proveedor';
    }

    /**
     * Reemplazar (insert/update/soft-delete) las guías de un momento ('Entrada' o 'Salida')
     * dentro de la tabla unificada `guia`.
     *
     * @param  array<int, mixed>  $guias
     * @return array<int, array<string, mixed>>
     */
    public static function reemplazar_guias(
        int $idRecepcion,
        array $guias,
        int $idEmpleadoRegistro = 0,
        string $momento = 'Entrada'
    ): array {
        $normalizadas = self::preparar_guias($guias, $momento);

        $errorLimite = self::validar_limite_guias_entidad($idRecepcion, $normalizadas, $momento);
        if ($errorLimite !== null) {
            throw new \InvalidArgumentException($errorLimite);
        }

        DB::transaction(function () use ($idRecepcion, $normalizadas, $idEmpleadoRegistro, $momento): void {
            $existentes = Guia::where('id_recepcion_unidad', $idRecepcion)
                ->where('momento', $momento)
                ->where('estado', EstadoBase::Activo->value)
                ->orderBy('id')
                ->get();

            $usados = [];

            foreach ($normalizadas as $g) {
                $match = null;

                if (! empty($g['id'])) {
                    $match = $existentes->first(
                        static fn (Guia $e): bool => (int) $e->id === (int) $g['id'] && ! in_array((int) $e->id, $usados, true)
                    );
                }

                if ($match === null && $g['emisor'] === 'Proveedor') {
                    $match = $existentes->first(
                        static fn (Guia $e): bool => $e->emisor === 'Proveedor'
                            && (int) ($e->id_proveedor_emisor ?? 0) === (int) ($g['id_proveedor_emisor'] ?? 0)
                            && ! in_array((int) $e->id, $usados, true)
                    );
                }

                if ($match === null && $g['emisor'] === 'Cliente') {
                    $match = $existentes->first(
                        static fn (Guia $e): bool => $e->emisor === 'Cliente'
                            && (int) ($e->id_cliente_emisor ?? 0) === (int) ($g['id_cliente_emisor'] ?? 0)
                            && ! in_array((int) $e->id, $usados, true)
                    );
                }

                if ($match === null && $g['emisor'] === 'Empresa') {
                    $match = $existentes->first(
                        static fn (Guia $e): bool => $e->emisor === 'Empresa'
                            && ! in_array((int) $e->id, $usados, true)
                    );
                }

                $idEmpresaEmisora = $g['emisor'] === 'Empresa'
                    ? (! empty($g['id_empresa_emisora']) ? (int) $g['id_empresa_emisora'] : 1)
                    : $g['id_empresa_emisora'];

                $payload = [
                    'momento' => $momento,
                    'emisor' => $g['emisor'],
                    'id_empresa_emisora' => $idEmpresaEmisora,
                    'id_cliente_emisor' => $g['id_cliente_emisor'],
                    'id_proveedor_emisor' => $g['id_proveedor_emisor'],
                    'guia_remitente' => $g['guia_remitente'] !== '' ? $g['guia_remitente'] : null,
                    'guia_transportista' => $g['guia_transportista'] !== '' ? $g['guia_transportista'] : null,
                    'sin_guia_transportista' => ! empty($g['sin_guia_transportista']) && $g['guia_transportista'] === '' ? 1 : 0,
                    'documentos' => json_encode($g['documentos']),
                    'estado' => EstadoBase::Activo->value,
                ];

                if ($match !== null) {
                    $usados[] = (int) $match->id;
                    $match->fill($payload);
                    $match->save();
                } else {
                    $nueva = Guia::create(array_merge($payload, [
                        'id_recepcion_unidad' => $idRecepcion,
                        'id_empleado_registro' => $idEmpleadoRegistro > 0 ? $idEmpleadoRegistro : null,
                        'peso_guia_remision' => 0,
                        'peso_vehicular_total' => 0,
                        'con_no_conformidad' => false,
                        'created_at' => now()->toDateTimeString(),
                    ]));
                    $usados[] = (int) $nueva->id;
                }
            }

            foreach ($existentes as $existente) {
                if (! in_array((int) $existente->id, $usados, true)) {
                    $tieneLotes = DB::table('lote_guia')
                        ->where('id_guia', $existente->id)
                        ->exists();

                    if ($tieneLotes) {
                        throw new \InvalidArgumentException(
                            'No se puede eliminar una guía que ya tiene lotes asociados.'
                        );
                    }

                    $existente->estado = EstadoBase::Eliminado->value;
                    $existente->save();
                }
            }
        });

        return self::get_guias($idRecepcion, $momento);
    }

    /**
     * Reemplazar las guías de SALIDA en la tabla unificada `guia`.
     *
     * @param  array<int, mixed>  $guias
     * @return array<int, array<string, mixed>>
     */
    public static function reemplazar_guias_salida(int $idRecepcion, array $guias, int $idEmpleadoRegistro = 0): array
    {
        return self::reemplazar_guias($idRecepcion, $guias, $idEmpleadoRegistro, 'Salida');
    }

    /**
     * Hidratar el contrato de guías, proveedores y clientes de una recepción.
     *
     * @param  array<int, array{id_proveedor: int, razon_social: string, ruc: ?string}>  $proveedores
     * @param  array<int, array{id_cliente: int, razon_social: string, ruc: ?string}>  $clientes
     * @param  array<int, array<string, mixed>>  $guiasEntrada
     * @param  array<int, array<string, mixed>>  $guiasSalida
     */
    private static function hidratar_contrato_guias(
        object $item,
        array $proveedores,
        array $clientes,
        array $guiasEntrada,
        array $guiasSalida
    ): void {
        $item->guias = array_values($guiasEntrada);
        $item->guias_salida = array_values($guiasSalida);
        $item->proveedores = array_values($proveedores);
        $item->clientes = array_values($clientes);

        $principal = $item->proveedores[0] ?? null;
        $item->id_proveedor_minero = $principal !== null ? $principal['id_proveedor'] : null;
        $item->proveedor_razon_social = $principal !== null ? $principal['razon_social'] : null;
        $item->proveedor_ruc = $principal !== null ? $principal['ruc'] : null;

        $guia = self::guia_principal($item->guias, $item->id_proveedor_minero);
        $item->guia_remitente = ($guia['guia_remitente'] ?? '') !== '' ? $guia['guia_remitente'] : null;
        $item->guia_transportista = ($guia['guia_transportista'] ?? '') !== '' ? $guia['guia_transportista'] : null;
        $item->documentos_programacion = [
            'guia_remitente' => $guia['guia_remitente_archivo'] ?? null,
            'guia_transportista' => $guia['guia_transportista_archivo'] ?? null,
        ];
    }

    /**
     * Guía principal de una recepción: la del proveedor principal si existe,
     * o la primera entrada del array.
     *
     * @param  array<int, array<string, mixed>>  $guias
     * @return array<string, mixed>|null
     */
    public static function guia_principal(array $guias, ?int $idProveedor): ?array
    {
        if (empty($guias)) {
            return null;
        }

        if ($idProveedor !== null) {
            foreach ($guias as $guia) {
                $idProvGuia = (int) ($guia['id_proveedor_emisor'] ?? $guia['id_proveedor'] ?? 0);
                if ($idProvGuia === $idProveedor) {
                    return $guia;
                }
            }
        }

        return $guias[0];
    }

    /**
     * Guía principal a partir de un valor JSON o array.
     *
     * @return array<string, mixed>|null
     */
    public static function guia_principal_de_json(mixed $valorGuias, ?int $idProveedor = null): ?array
    {
        return self::guia_principal(self::normalizar_guias($valorGuias), $idProveedor);
    }

    /**
     * Validar que el número de guía (remitente o transportista) no esté repetido
     * para el mismo proveedor en la tabla unificada `guia`.
     *
     * @return string|null Mensaje de error si hay duplicado, null si OK.
     */
    public static function validar_unicidad_guia_proveedor(
        ?int $idProveedor,
        ?string $guiaRemitente,
        ?string $guiaTransportista,
        ?int $excluirId = null,
    ): ?string {
        if (! $idProveedor || $idProveedor <= 0) {
            return null;
        }

        $campos = [
            'guia_remitente' => $guiaRemitente,
            'guia_transportista' => $guiaTransportista,
        ];

        foreach ($campos as $column => $valor) {
            if (! $valor || trim($valor) === '') {
                continue;
            }
            $valor = trim($valor);

            if (self::existe_guia_registrada_proveedor($idProveedor, $column, $valor, $excluirId)) {
                $etiqueta = $column === 'guia_remitente' ? 'remitente' : 'transportista';

                return "Ya existe una recepción del mismo proveedor con la misma guía {$etiqueta}.";
            }
        }

        return null;
    }

    /**
     * ¿Existe la guía activa en la tabla unificada `guia` para ese proveedor?
     */
    private static function existe_guia_registrada_proveedor(
        int $idProveedor,
        string $column,
        string $valor,
        ?int $excluirId,
    ): bool {
        $query = DB::table('guia')
            ->where('estado', EstadoBase::Activo->value)
            ->where('id_proveedor_emisor', $idProveedor)
            ->where($column, $valor);

        if ($excluirId !== null) {
            $query->where(function ($q) use ($excluirId) {
                $q->whereNull('id_recepcion_unidad')
                    ->orWhere('id_recepcion_unidad', '<>', $excluirId);
            });
        }

        return $query->exists();
    }

    /**
     * Generar ticket en ticket_recepcion_unidades con reinicio anual.
     */
    public static function generar_ticket_recepcion_unidad(): array
    {
        $now = now();
        $siguienteNumero = (DB::table('ticket_recepcion_unidades')
            ->whereYear('created_at', $now->year)
            ->max('numero_correlativo') ?? 0) + 1;

        $correlativo = 'FAB-'.$now->year.$siguienteNumero;

        $ticketId = DB::table('ticket_recepcion_unidades')->insertGetId([
            'correlativo' => $correlativo,
            'numero_correlativo' => $siguienteNumero,
            'created_at' => $now,
        ]);

        return [
            'id' => (int) $ticketId,
            'correlativo' => $correlativo,
            'numero_correlativo' => $siguienteNumero,
        ];
    }

    /**
     * Asegura que una recepción de unidad tenga su ticket asignado.
     */
    public static function asegurar_ticket_recepcion_unidad(int $idRecepcionUnidad): ?array
    {
        $recepcion = DB::table('recepcion_unidad')->where('id', $idRecepcionUnidad)->first();
        if (! $recepcion) {
            return null;
        }

        if (! empty($recepcion->id_ticket_recepcion_unidades)) {
            $ticket = DB::table('ticket_recepcion_unidades')->where('id', $recepcion->id_ticket_recepcion_unidades)->first();
            if ($ticket) {
                return [
                    'id' => (int) $ticket->id,
                    'correlativo' => (string) $ticket->correlativo,
                    'numero_correlativo' => (int) $ticket->numero_correlativo,
                ];
            }
        }

        $nuevoTicket = self::generar_ticket_recepcion_unidad();
        DB::table('recepcion_unidad')
            ->where('id', $idRecepcionUnidad)
            ->update(['id_ticket_recepcion_unidades' => $nuevoTicket['id']]);

        return $nuevoTicket;
    }

    /**
     * Crear un registro de recepción directa desde vigilancia.
     *
     * Reglas:
     *  - `tipo_ingreso` queda SIEMPRE en `null` (lo precisa balanza u otro módulo).
     *  - Soporta `fecha_hora_ingreso`, `estado_ingreso`, `ya_salio`,
     *    `fecha_hora_salida`, `estado_salida`, `observacion_salida`.
     *  - Proveedores en `proveedor_recepcion`, clientes en `cliente_recepcion`
     *    (si la tabla existe) y guías en la tabla unificada `guia`.
     */
    public static function crear_recepcion(array $data): int
    {
        $ticket = self::generar_ticket_recepcion_unidad();
        $yaSalio = ! empty($data['ya_salio']);

        $fechaHoraIngreso = ! empty($data['fecha_hora_ingreso'])
            ? Carbon::parse((string) $data['fecha_hora_ingreso'])->toDateTimeString()
            : now()->toDateTimeString();

        $fechaHoraSalida = null;
        $estadoSalida = null;
        $observacionSalida = null;
        $estadoUnidad = EstadoUnidad::EnPlanta->value;

        if ($yaSalio) {
            $estadoUnidad = EstadoUnidad::FueraDePlanta->value;
            $fechaHoraSalida = ! empty($data['fecha_hora_salida'])
                ? Carbon::parse((string) $data['fecha_hora_salida'])->toDateTimeString()
                : now()->toDateTimeString();
            $estadoSalida = $data['estado_salida'] ?? null;
            $observacionSalida = $data['observacion_salida'] ?? null;
        }

        $recepcion = RecepcionUnidad::create([
            'id_empleado_recepcion' => $data['id_empleado_registro'],
            'id_vehiculo' => $data['id_vehiculo'] ?? null,
            'id_vehiculo_carreta' => $data['id_vehiculo_carreta'] ?? null,
            'id_empresa_transporte' => $data['id_empresa_transporte'],
            'id_tipo_vehiculo' => $data['id_tipo_vehiculo'],
            'id_conductor' => $data['id_conductor'],
            'tipo_ingreso' => $data['tipo_ingreso'] ?? null,
            'fecha_hora_ingreso' => $fechaHoraIngreso,
            'evidencias' => json_encode($data['evidencias'] ?? []),
            'observacion' => $data['observacion'] ?? null,
            'estado' => $estadoUnidad,
            'estado_salida' => $estadoSalida,
            'fecha_hora_salida' => $fechaHoraSalida,
            'observacion_salida' => $observacionSalida,
            'id_sucursal' => $data['id_sucursal'],
            'estado_pesaje' => EstadoPesaje::SinPesar->value,
            'estado_ingreso' => $data['estado_ingreso'] ?? null,
            'id_ticket_recepcion_unidades' => $ticket['id'],
            'created_at' => now()->toDateTimeString(),
        ]);

        $idRecepcion = (int) $recepcion->id;

        $proveedores = self::limpiar_ids($data['proveedores'] ?? []);
        if (! empty($proveedores)) {
            self::sync_proveedores_recepcion($idRecepcion, $proveedores);
        }

        $clientes = self::limpiar_ids($data['clientes'] ?? []);
        if (! empty($clientes) && Schema::hasTable('cliente_recepcion')) {
            self::sync_clientes_recepcion($idRecepcion, $clientes);
        }

        $guias = [];
        foreach (($data['guias'] ?? []) as $guia) {
            if (! is_array($guia)) {
                continue;
            }
            $tieneDatos = trim((string) ($guia['guia_remitente'] ?? '')) !== ''
                || trim((string) ($guia['guia_transportista'] ?? '')) !== ''
                || ! empty($guia['guia_remitente_archivo'])
                || ! empty($guia['guia_transportista_archivo']);
            if ($tieneDatos) {
                $guias[] = $guia;
            }
        }

        if (! empty($guias)) {
            self::reemplazar_guias(
                $idRecepcion,
                $guias,
                (int) $data['id_empleado_registro'],
                'Entrada'
            );
        }

        // Garantizar una guía base en `guia` por cada proveedor/cliente asociado.
        self::asegurar_guias_entidades(
            $idRecepcion,
            $proveedores,
            $clientes,
            (int) $data['id_empleado_registro']
        );

        return $idRecepcion;
    }

    /**
     * Asegura que exista al menos una guía de Entrada activa en `guia` por cada
     * proveedor y/o cliente asociado a una recepción de unidad, de modo que se
     * puedan completar sus datos desde el módulo de Guías aunque no se hayan
     * llenado al programar o recibir el vehículo.
     *
     * @param  array<int, int>  $proveedoresIds
     * @param  array<int, int>  $clientesIds
     */
    public static function asegurar_guias_entidades(
        int $idRecepcionUnidad,
        array $proveedoresIds,
        array $clientesIds = [],
        ?int $idEmpleado = null
    ): void {
        $now = now()->toDateTimeString();

        foreach (self::limpiar_ids($proveedoresIds) as $idProveedor) {
            $existe = DB::table('guia')
                ->where('id_recepcion_unidad', $idRecepcionUnidad)
                ->where('momento', 'Entrada')
                ->where('emisor', 'Proveedor')
                ->where('id_proveedor_emisor', $idProveedor)
                ->where(function ($q) {
                    $q->whereNull('estado')
                        ->orWhere('estado', '<>', EstadoBase::Eliminado->value);
                })
                ->exists();

            if (! $existe) {
                Guia::create([
                    'id_empleado_registro' => $idEmpleado,
                    'id_recepcion_unidad' => $idRecepcionUnidad,
                    'momento' => 'Entrada',
                    'emisor' => 'Proveedor',
                    'id_empresa_emisora' => null,
                    'id_cliente_emisor' => null,
                    'id_proveedor_emisor' => $idProveedor,
                    'con_no_conformidad' => 0,
                    'peso_guia_remision' => 0,
                    'peso_vehicular_total' => 0,
                    'motivo_traslado' => MotivoTraslado::VentaSujetaConfirmacion->value,
                    'sin_guia_transportista' => 0,
                    'documentos' => json_encode([
                        'guia_remitente' => null,
                        'guia_transportista' => null,
                        'nota_no_conformidad' => null,
                    ]),
                    'created_at' => $now,
                    'estado' => EstadoBase::Activo->value,
                ]);
            }
        }

        foreach (self::limpiar_ids($clientesIds) as $idCliente) {
            $existe = DB::table('guia')
                ->where('id_recepcion_unidad', $idRecepcionUnidad)
                ->where('momento', 'Entrada')
                ->where('emisor', 'Cliente')
                ->where('id_cliente_emisor', $idCliente)
                ->where(function ($q) {
                    $q->whereNull('estado')
                        ->orWhere('estado', '<>', EstadoBase::Eliminado->value);
                })
                ->exists();

            if (! $existe) {
                Guia::create([
                    'id_empleado_registro' => $idEmpleado,
                    'id_recepcion_unidad' => $idRecepcionUnidad,
                    'momento' => 'Entrada',
                    'emisor' => 'Cliente',
                    'id_empresa_emisora' => null,
                    'id_cliente_emisor' => $idCliente,
                    'id_proveedor_emisor' => null,
                    'con_no_conformidad' => 0,
                    'peso_guia_remision' => 0,
                    'peso_vehicular_total' => 0,
                    'motivo_traslado' => MotivoTraslado::VentaSujetaConfirmacion->value,
                    'sin_guia_transportista' => 0,
                    'documentos' => json_encode([
                        'guia_remitente' => null,
                        'guia_transportista' => null,
                        'nota_no_conformidad' => null,
                    ]),
                    'created_at' => $now,
                    'estado' => EstadoBase::Activo->value,
                ]);
            }
        }
    }

    /**
     * Verificar si la recepción ya fue pesada en balanza o tiene lotes /
     * distribuciones con peso registrado.
     *
     * @return array{bloqueada: bool, motivo: ?string}
     */
    public static function esta_pesada_en_balanza(int $idRecepcion): array
    {
        $estadoPesaje = DB::table('recepcion_unidad')
            ->where('id', $idRecepcion)
            ->value('estado_pesaje');

        if ($estadoPesaje !== null && $estadoPesaje !== '' && $estadoPesaje !== EstadoPesaje::SinPesar->value) {
            return [
                'bloqueada' => true,
                'motivo' => 'No se puede editar porque la unidad ya inició o completó el pesaje en balanza ('.$estadoPesaje.').',
            ];
        }

        $tieneLotesPesados = DB::table('lote_mineral')
            ->where('id_recepcion_unidad', $idRecepcion)
            ->where(function ($q) {
                $q->whereNull('estado')
                    ->orWhere('estado', '<>', EstadoBase::Eliminado->value);
            })
            ->where(function ($q) {
                $q->where('peso_inicial', '>', 0)
                    ->orWhere('peso_final', '>', 0)
                    ->orWhere('peso_neto', '>', 0)
                    ->orWhereNotNull('fecha_hora_peso_inicial')
                    ->orWhereNotNull('fecha_hora_peso_final');
            })
            ->exists();

        if ($tieneLotesPesados) {
            return [
                'bloqueada' => true,
                'motivo' => 'No se puede editar porque la unidad ya tiene lotes pesados en balanza.',
            ];
        }

        if (Schema::hasTable('distribucion_detalle')) {
            $tieneDistribucionPesada = DB::table('distribucion_detalle')
                ->where('id_recepcion_unidad', $idRecepcion)
                ->where(function ($q) {
                    $q->where('peso_tara', '>', 0)
                        ->orWhere('peso_bruto', '>', 0)
                        ->orWhere('peso_neto', '>', 0)
                        ->orWhere('peso_tara_confirmado', 1)
                        ->orWhere('peso_bruto_confirmado', 1)
                        ->orWhereNotNull('fecha_hora_peso_tara')
                        ->orWhereNotNull('fecha_hora_peso_bruto');
                })
                ->exists();

            if ($tieneDistribucionPesada) {
                return [
                    'bloqueada' => true,
                    'motivo' => 'No se puede editar porque la unidad ya tiene despachos pesados en balanza.',
                ];
            }
        }

        return ['bloqueada' => false, 'motivo' => null];
    }

    /**
     * Cargas ya registradas en la unidad para un proveedor.
     *
     * @return array<int, string>
     */
    public static function cargas_de_proveedor(int $idRecepcion, int $idProveedor): array
    {
        $lotes = DB::table('lote_mineral')
            ->where('id_recepcion_unidad', $idRecepcion)
            ->where('id_proveedor_minero', $idProveedor)
            ->count();

        $particiones = DB::table('particion_lote_mineral as plm')
            ->join('lote_mineral as lm', 'lm.id', '=', 'plm.id_lote_mineral')
            ->where('plm.id_recepcion_unidad', $idRecepcion)
            ->where('lm.id_proveedor_minero', $idProveedor)
            ->count();

        $descripciones = [];
        if ($lotes > 0) {
            $descripciones[] = $lotes.($lotes === 1 ? ' lote' : ' lotes');
        }
        if ($particiones > 0) {
            $descripciones[] = $particiones.($particiones === 1 ? ' partición' : ' particiones');
        }

        return $descripciones;
    }

    /**
     * Verificar existencia de un ID en una tabla de catálogo.
     */
    public static function existe_en_tabla(string $tabla, int $id): bool
    {
        return DB::table($tabla)->where('id', $id)->exists();
    }

    /**
     * Verificar si un cliente existe en la tabla `cliente`.
     */
    public static function cliente_existe(int $idCliente): bool
    {
        return DB::table('cliente')->where('id', $idCliente)->exists();
    }

    /**
     * Verificar si un proveedor existe en la tabla `proveedor`.
     */
    public static function proveedor_existe(int $idProveedor): bool
    {
        return DB::table('proveedor')->where('id', $idProveedor)->exists();
    }

    /**
     * Actualizar la columna JSON `log_cambios` de una recepción.
     */
    public static function actualizar_log_cambios(int $idRecepcion, array $log): void
    {
        DB::table('recepcion_unidad')
            ->where('id', $idRecepcion)
            ->update(['log_cambios' => json_encode($log)]);
    }

    /**
     * Actualizar `estado_despacho` cuando la unidad pertenece a un despacho.
     */
    public static function marcar_estado_despacho(int $idRecepcion, string $estadoDespacho): void
    {
        DB::table('recepcion_unidad')
            ->where('id', $idRecepcion)
            ->whereNotNull('id_despacho')
            ->update(['estado_despacho' => $estadoDespacho]);
    }

    /**
     * Actualizar las visitas y sus detalles vinculados al registrar salida.
     *
     * @param  array<int, string>  $uploadedUrls
     */
    public static function actualizar_visitas_salida(
        int $idRecepcion,
        string $nowStr,
        ?string $observacionSalida,
        array $uploadedUrls
    ): void {
        $visitas = RecepcionVisita::where('id_recepcion_unidad', $idRecepcion)->get();
        foreach ($visitas as $visita) {
            $visita->fecha_hora_salida = $nowStr;
            $visita->observacion_salida = $observacionSalida;
            if (! empty($uploadedUrls)) {
                $rawVisitaEv = $visita->evidencias_salida;
                $existingVisitaEv = is_array($rawVisitaEv)
                    ? $rawVisitaEv
                    : (is_string($rawVisitaEv) ? (json_decode($rawVisitaEv, true) ?? []) : []);
                $mergedVisitaEv = array_values(array_unique(array_merge($existingVisitaEv, $uploadedUrls)));
                $visita->evidencias_salida = json_encode($mergedVisitaEv);
            }
            $visita->estado = EstadoVisita::FueraDePlanta->value;
            $visita->save();

            RecepcionVisitaDetalle::where('id_recepcion_visita', $visita->id)->update([
                'fecha_hora_salida' => $nowStr,
                'observacion_salida' => $observacionSalida,
                'estado' => EstadoVisita::FueraDePlanta->value,
            ]);
        }
    }

    /**
     * Obtener nombre legible para el log de cambios.
     */
    public static function nombre_legible_campo(string $campo, mixed $valor): string
    {
        if ($valor === null || $valor === '') {
            return '— (vacío)';
        }

        $id = (int) $valor;
        $nombre = null;

        if ($campo === 'id_vehiculo' || $campo === 'id_vehiculo_carreta') {
            $nombre = DB::table('vehiculo')->where('id', $id)->value('placa');
        } elseif ($campo === 'id_tipo_vehiculo') {
            $nombre = DB::table('tipo_vehiculo')->where('id', $id)->value('nombre');
        } elseif ($campo === 'id_empresa_transporte') {
            $nombre = DB::table('empresa_transporte')->where('id', $id)->value('razon_social');
        } elseif ($campo === 'id_conductor') {
            $conductor = DB::table('conductor')
                ->where('id', $id)
                ->first(['nombre', 'apellido', 'dni']);

            if ($conductor) {
                $nombre = trim($conductor->nombre.' '.$conductor->apellido);
                if ($conductor->dni) {
                    $nombre .= ' ('.$conductor->dni.')';
                }
            }
        } elseif ($campo === 'id_proveedor_minero') {
            $nombre = DB::table('proveedor')->where('id', $id)->value('razon_social');
        }

        return ($nombre !== null && $nombre !== '') ? (string) $nombre : '#'.$id;
    }

    /**
     * Listar lotes de una recepción de unidad.
     */
    public static function get_lotes(int $idRecepcionUnidad): array
    {
        $sql = '
        SELECT
            lm.id,
            lm.id_recepcion_unidad,
            lm.correlativo,
            lm.numero_correlativo,
            lm.created_at AS fecha_hora_registro,
            lm.peso_inicial,
            lm.fecha_hora_peso_inicial,
            lm.peso_final,
            lm.fecha_hora_peso_final,
            lm.peso_neto,
            lm.peso_actual,
            lm.tiene_particion,
            lm.estado
        FROM lote_mineral lm
        WHERE lm.id_recepcion_unidad = :id_recepcion_unidad
          AND (lm.estado IS NULL OR lm.estado <> :estado_lote_no_eliminado)
        ORDER BY lm.numero_correlativo ASC
        ';

        $results = DB::select($sql, [
            'id_recepcion_unidad' => $idRecepcionUnidad,
            'estado_lote_no_eliminado' => EstadoBase::Eliminado->value,
        ]);

        foreach ($results as $item) {
            $item->id = (int) $item->id;
            $item->id_recepcion_unidad = (int) $item->id_recepcion_unidad;
            $item->numero_correlativo = (int) $item->numero_correlativo;
            $item->peso_inicial = $item->peso_inicial !== null ? (float) $item->peso_inicial : null;
            $item->peso_final = $item->peso_final !== null ? (float) $item->peso_final : null;
        }

        return $results;
    }

    /**
     * Generar un nuevo lote (vacío) para la recepción indicada.
     */
    public static function crear_lote(int $idRecepcionUnidad, int $idEmpleadoRegistro): ?LoteMineral
    {
        $recepcion = RecepcionUnidad::find($idRecepcionUnidad);
        if (! $recepcion) {
            return null;
        }

        $correlativoData = CorrelativoHelper::generar(
            tabla: 'lote_mineral',
            prefijo: 'LT',
            filtros: [],
            longitudCeros: 3,
            reseteo: Periodo::Anual,
            estado: EstadoBase::Activo->value,
        );

        $lote = LoteMineral::create([
            'id_recepcion_unidad' => $idRecepcionUnidad,
            'id_empleado_registro' => $idEmpleadoRegistro,
            'correlativo' => $correlativoData['correlativo'],
            'numero_correlativo' => $correlativoData['numero_correlativo'],
            'con_codigo_temporal' => true,
            'created_at' => now()->toDateTimeString(),
        ]);

        $ticketValues = [
            'id_lote_mineral' => (int) $lote->id,
            'created_at' => now(),
        ];
        if (Schema::hasColumn('ticket_balanza', 'esta_anulado')) {
            $ticketValues['esta_anulado'] = 0;
        }
        DB::table('ticket_balanza')->insertGetId($ticketValues);

        return $lote;
    }

    /**
     * Eliminar un lote por su ID.
     */
    public static function eliminar_lote(int $loteId): bool
    {
        $lote = LoteMineral::find($loteId);
        if (! $lote) {
            return false;
        }

        DB::table('ticket_balanza')->where('id_lote_mineral', $loteId)->delete();

        $lote->delete();

        return true;
    }

    /**
     * Formatear un punto de guía (`punto_guia`) con su ubigeo si existe.
     */
    private static function formatear_punto_guia(?int $idPuntoGuia): ?string
    {
        if ($idPuntoGuia === null || $idPuntoGuia <= 0) {
            return null;
        }

        $pt = DB::table('punto_guia AS pg')
            ->leftJoin('departamento AS dep', 'dep.id', '=', 'pg.id_departamento')
            ->leftJoin('provincia AS prv', 'prv.id', '=', 'pg.id_provincia')
            ->leftJoin('distrito AS dis', 'dis.id', '=', 'pg.id_distrito')
            ->where('pg.id', $idPuntoGuia)
            ->select([
                'pg.direccion',
                'dep.nombre AS departamento',
                'prv.nombre AS provincia',
                'dis.nombre AS distrito',
            ])
            ->first();

        if (! $pt) {
            return null;
        }

        $partes = array_values(array_filter([
            trim((string) ($pt->direccion ?? '')),
            trim((string) ($pt->distrito ?? '')),
            trim((string) ($pt->provincia ?? '')),
            trim((string) ($pt->departamento ?? '')),
        ], static fn (string $v): bool => $v !== ''));

        return ! empty($partes) ? implode(' - ', $partes) : null;
    }

    /**
     * Obtener toda la información estructurada para el Ticket de Ingreso de Vehículos con Carga.
     * Soporta Recepción de Mineral (proveedores), Otros Servicios (clientes) y Despacho de Mineral.
     */
    public static function get_ticket_ingreso_info(
        int $idRecepcionUnidad,
        ?int $idGuia = null,
        ?int $idProveedor = null,
        ?int $idCliente = null,
    ): ?array {
        $ticket = self::asegurar_ticket_recepcion_unidad($idRecepcionUnidad);
        if (! $ticket) {
            return null;
        }

        $recepcionMeta = DB::table('recepcion_unidad')
            ->select(['id', 'tipo_ingreso', 'id_despacho'])
            ->where('id', $idRecepcionUnidad)
            ->first();
        if (! $recepcionMeta) {
            return null;
        }

        $tipoIngreso = (string) ($recepcionMeta->tipo_ingreso ?? '');
        $esDespacho = $tipoIngreso === 'Despacho de Mineral';
        $esOtrosServicios = $tipoIngreso === 'Otros Servicios';

        $guia = null;
        if ($idGuia !== null && $idGuia > 0) {
            $guia = DB::table('guia')
                ->where('id', $idGuia)
                ->where('estado', EstadoBase::Activo->value)
                ->first();
        }

        $idProveedorTicket = null;
        $idClienteTicket = null;

        if ($esDespacho) {
            if ($idCliente !== null && $idCliente > 0) {
                $idClienteTicket = $idCliente;
            } elseif ($guia !== null && ! empty($guia->id_cliente_emisor)) {
                $idClienteTicket = (int) $guia->id_cliente_emisor;
            }
        } elseif ($esOtrosServicios || ($guia !== null && ($guia->emisor ?? '') === 'Cliente')) {
            if ($idCliente !== null && $idCliente > 0) {
                $idClienteTicket = $idCliente;
            } elseif ($guia !== null && ! empty($guia->id_cliente_emisor)) {
                $idClienteTicket = (int) $guia->id_cliente_emisor;
            } else {
                $clientesPuente = self::get_clientes_recepcion($idRecepcionUnidad);
                $idClienteTicket = isset($clientesPuente[0]['id_cliente'])
                    ? (int) $clientesPuente[0]['id_cliente']
                    : null;
            }
        } else {
            if ($idProveedor !== null && $idProveedor > 0) {
                $idProveedorTicket = $idProveedor;
            }
            if ($guia !== null && ! empty($guia->id_proveedor_emisor)) {
                $idProveedorTicket = (int) $guia->id_proveedor_emisor;
            }

            if ($idProveedorTicket === null) {
                $proveedoresCarga = LotesMineralDisponiblesData::get_proveedores_carga_unidad($idRecepcionUnidad);
                $proveedoresPuente = self::get_proveedores_recepcion($idRecepcionUnidad);
                $primero = $proveedoresPuente[0] ?? ($proveedoresCarga[0] ?? null);
                $idProveedorTicket = $primero !== null ? (int) $primero['id_proveedor'] : null;
            }
        }

        $idEmpresaFabero = self::get_id_empresa_fabero() ?? 0;

        $params = [
            'id' => $idRecepcionUnidad,
            'id_proveedor_ps' => $idProveedorTicket,
            'id_cliente_tk' => $idClienteTicket,
            'id_empresa_fabero' => $idEmpresaFabero,
        ];

        $idConcesionGuia = ($guia !== null && ! empty($guia->id_concesion)) ? (int) $guia->id_concesion : null;
        $params['id_concesion_guia'] = $idConcesionGuia;

        if ($idProveedorTicket !== null) {
            $params['id_proveedor_lm'] = $idProveedorTicket;

            $sqlLote = <<<'SQL'
                SELECT id_recepcion_unidad, MIN(id) AS id_primer_lote
                FROM lote_mineral
                WHERE id_proveedor_minero = :id_proveedor_lm
                GROUP BY id_recepcion_unidad
            SQL;
        } else {
            $sqlLote = <<<'SQL'
                SELECT id_recepcion_unidad, MIN(id) AS id_primer_lote
                FROM lote_mineral
                GROUP BY id_recepcion_unidad
            SQL;
        }

        $sql = <<<SQL
            SELECT
                ru.id                                AS recepcion_id,
                ru.tipo_ingreso                      AS tipo_ingreso,
                ru.id_despacho                       AS id_despacho,
                desp.id_punto_destino                AS despacho_id_punto_destino,
                ru.id_ticket_recepcion_unidades      AS id_ticket_recepcion_unidades,
                tru.correlativo                      AS ticket_correlativo,
                tru.numero_correlativo               AS ticket_numero_correlativo,

                emp_fabero.razon_social              AS fabero_razon_social,
                emp_fabero.ruc                       AS fabero_ruc,
                emp_fabero.domicilio_fiscal          AS fabero_domicilio_fiscal,
                s_dir.direccion                      AS fabero_sede_productiva,

                pr.id                                AS id_proveedor,
                pr.razon_social                      AS proveedor_razon_social,
                COALESCE(NULLIF(pr.ruc, ''), NULLIF(pr.dni, '')) AS proveedor_ruc,
                pr.direccion                         AS proveedor_direccion,

                cns_origen.nombre                    AS concesion_nombre,
                dep_cori.nombre                      AS concesion_departamento,
                prv_cori.nombre                      AS concesion_provincia,
                dis_cori.nombre                      AS concesion_distrito,

                cl.razon_social                      AS cliente_razon_social,
                cl.ruc                               AS cliente_ruc,
                cl.direccion                         AS cliente_direccion,

                v.placa                              AS vehiculo_placa,
                mv.nombre                            AS vehiculo_marca,
                vc.placa                             AS carreta_placa,
                mc.nombre                            AS carreta_marca,

                et.razon_social                      AS transportista_razon_social,
                et.ruc                               AS transportista_ruc,
                CONCAT(COALESCE(c.nombre, ''), ' ', COALESCE(c.apellido, '')) AS conductor_nombre,
                c.numero_licencia                    AS conductor_licencia,

                ru.fecha_hora_ingreso                AS fecha_hora_ingreso,
                ru.fecha_hora_salida                 AS fecha_hora_salida,
                ru.observacion                       AS observacion,

                lm.tipo_producto                     AS lote_tipo_producto,
                lm.correlativo                       AS lote_correlativo
            FROM recepcion_unidad ru
            LEFT JOIN ticket_recepcion_unidades tru ON tru.id = ru.id_ticket_recepcion_unidades
            LEFT JOIN vehiculo v ON v.id = ru.id_vehiculo
            LEFT JOIN marca mv ON mv.id = v.id_marca
            LEFT JOIN vehiculo vc ON vc.id = ru.id_vehiculo_carreta
            LEFT JOIN marca mc ON mc.id = vc.id_marca
            LEFT JOIN empresa_transporte et ON et.id = ru.id_empresa_transporte
            LEFT JOIN conductor c ON c.id = ru.id_conductor
            LEFT JOIN proveedor pr ON pr.id = :id_proveedor_ps
            LEFT JOIN despacho desp ON desp.id = ru.id_despacho
            LEFT JOIN cliente cl ON cl.id = COALESCE(:id_cliente_tk, desp.id_cliente)
            LEFT JOIN empresa emp_fabero ON emp_fabero.id = :id_empresa_fabero
            LEFT JOIN (
                SELECT
                    s.id AS id_sucursal,
                    CONCAT_WS(' - ', s.direccion, d2.nombre, p2.nombre, di.nombre) AS direccion
                FROM sucursal s
                LEFT JOIN departamento d2 ON d2.id = s.id_departamento
                LEFT JOIN provincia p2 ON p2.id = s.id_provincia
                LEFT JOIN distrito di ON di.id = s.id_distrito
            ) s_dir ON s_dir.id_sucursal = ru.id_sucursal
            LEFT JOIN (
                SELECT id_proveedor, MIN(id_concesion) AS min_concesion_id
                FROM concesion_proveedor
                GROUP BY id_proveedor
            ) cp_min ON cp_min.id_proveedor = pr.id
            LEFT JOIN concesion cns_origen ON cns_origen.id = COALESCE(:id_concesion_guia, cp_min.min_concesion_id)
            LEFT JOIN departamento dep_cori ON dep_cori.id = cns_origen.id_departamento
            LEFT JOIN provincia prv_cori ON prv_cori.id = cns_origen.id_provincia
            LEFT JOIN distrito dis_cori ON dis_cori.id = cns_origen.id_distrito
            LEFT JOIN (
                {$sqlLote}
            ) lm_first ON lm_first.id_recepcion_unidad = ru.id
            LEFT JOIN lote_mineral lm ON lm.id = lm_first.id_primer_lote
            WHERE ru.id = :id
            LIMIT 1
        SQL;

        $row = DB::selectOne($sql, $params);
        if (! $row) {
            return null;
        }

        if ($guia === null) {
            if ($esDespacho) {
                $guiasSalida = self::get_guias_recepcion($idRecepcionUnidad, 'Salida');
                $guiasEntrada = self::get_guias_recepcion($idRecepcionUnidad, 'Entrada');
                $guia = $guiasSalida[0] ?? ($guiasEntrada[0] ?? null);
            } elseif ($esOtrosServicios && $idClienteTicket !== null) {
                foreach (self::get_guias_recepcion($idRecepcionUnidad, 'Entrada') as $gItem) {
                    if ((int) ($gItem->id_cliente_emisor ?? 0) === $idClienteTicket) {
                        $guia = $gItem;
                        break;
                    }
                }
            } elseif ($idProveedorTicket !== null) {
                $guia = self::primera_guia_de_proveedor($idRecepcionUnidad, $idProveedorTicket);
            } else {
                $guiasUnidad = self::get_guias_recepcion($idRecepcionUnidad, 'Entrada');
                $guia = $guiasUnidad[0] ?? null;
            }
        }

        $row->guia_remitente = $guia !== null ? ($guia->guia_remitente ?? null) : null;
        $row->guia_transportista = $guia !== null ? ($guia->guia_transportista ?? null) : null;

        $idPuntoOrigen = ($guia !== null && ! empty($guia->id_punto_origen))
            ? (int) $guia->id_punto_origen
            : null;
        $idPuntoDestino = ($guia !== null && ! empty($guia->id_punto_destino))
            ? (int) $guia->id_punto_destino
            : (! empty($row->despacho_id_punto_destino) ? (int) $row->despacho_id_punto_destino : null);

        $puntoOrigenTexto = self::formatear_punto_guia($idPuntoOrigen);
        $puntoDestinoTexto = self::formatear_punto_guia($idPuntoDestino);

        // Peso vehicular total en Kg con fallback desde lotes/particiones/distribuciones reales.
        $pesoVehicularFallbackKg = 0.0;
        if ($guia !== null && ! empty($guia->id)) {
            $sumGuia = DB::selectOne('
                SELECT COALESCE(SUM(COALESCE(plm.peso_neto, lm.peso_neto, 0)), 0) AS total_kg
                FROM lote_guia lg
                LEFT JOIN lote_mineral lm ON lm.id = lg.id_lote_mineral
                LEFT JOIN particion_lote_mineral plm ON plm.id = lg.id_particion_lote_mineral
                WHERE lg.id_guia = :id_guia
            ', ['id_guia' => (int) $guia->id]);
            $pesoVehicularFallbackKg = (float) ($sumGuia->total_kg ?? 0);
        }

        if ($pesoVehicularFallbackKg <= 0) {
            if ($esDespacho) {
                $sumDesp = DB::table('distribucion_detalle')
                    ->where('id_recepcion_unidad', $idRecepcionUnidad)
                    ->sum('peso_neto');
                $pesoVehicularFallbackKg = (float) $sumDesp;
            } else {
                $qLotes = DB::table('lote_mineral')
                    ->where('id_recepcion_unidad', $idRecepcionUnidad)
                    ->where(static function ($q) {
                        $q->whereNull('estado')
                            ->orWhere('estado', '!=', EstadoBase::Eliminado->value);
                    });
                if ($idProveedorTicket !== null) {
                    $qLotes->where('id_proveedor_minero', $idProveedorTicket);
                } elseif ($idClienteTicket !== null && Schema::hasColumn('lote_mineral', 'id_cliente')) {
                    $qLotes->where('id_cliente', $idClienteTicket);
                }

                $qParts = DB::table('particion_lote_mineral AS plm')
                    ->join('lote_mineral AS lm', 'lm.id', '=', 'plm.id_lote_mineral')
                    ->where('plm.id_recepcion_unidad', $idRecepcionUnidad)
                    ->where('plm.estado', EstadoBase::Activo->value);
                if ($idProveedorTicket !== null) {
                    $qParts->where('lm.id_proveedor_minero', $idProveedorTicket);
                } elseif ($idClienteTicket !== null && Schema::hasColumn('lote_mineral', 'id_cliente')) {
                    $qParts->where('lm.id_cliente', $idClienteTicket);
                }

                $pesoVehicularFallbackKg = (float) $qLotes->sum('peso_neto') + (float) $qParts->sum('plm.peso_neto');
            }
        }

        return self::hydrate_ticket_ingreso(
            $row,
            $guia,
            $puntoOrigenTexto,
            $puntoDestinoTexto,
            $pesoVehicularFallbackKg,
        );
    }

    /**
     * Tickets de ingreso disponibles de una recepción de unidad.
     * Soporta Recepción de Mineral (proveedores), Otros Servicios (clientes) y Despacho de Mineral.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function get_tickets_ingreso(int $idRecepcionUnidad): array
    {
        $recepcionMeta = DB::table('recepcion_unidad')
            ->select(['id', 'tipo_ingreso', 'id_despacho'])
            ->where('id', $idRecepcionUnidad)
            ->first();

        $tipoIngreso = (string) ($recepcionMeta->tipo_ingreso ?? '');

        if ($tipoIngreso === 'Otros Servicios') {
            $clientes = self::get_clientes_recepcion($idRecepcionUnidad);
            $guiasEntrada = self::get_guias_recepcion($idRecepcionUnidad, 'Entrada');
            $tickets = [];
            $clientesIncluidos = [];

            foreach ($clientes as $cli) {
                $idCli = (int) $cli['id_cliente'];
                $clientesIncluidos[$idCli] = true;
                $guiasCli = array_values(array_filter(
                    $guiasEntrada,
                    static fn ($g): bool => (int) ($g->id_cliente_emisor ?? 0) === $idCli,
                ));

                if (! empty($guiasCli)) {
                    foreach ($guiasCli as $g) {
                        $tickets[] = [
                            'id_proveedor' => 0,
                            'id_cliente' => $idCli,
                            'emisor' => 'Cliente',
                            'razon_social' => (string) $cli['razon_social'],
                            'ruc' => $cli['ruc'] !== null ? (string) $cli['ruc'] : null,
                            'id_guia' => (int) $g->id,
                            'id_guia_primer_tramo' => (int) $g->id,
                            'guia_remitente' => self::guia_texto($g->guia_remitente ?? null),
                            'guia_transportista' => self::guia_texto($g->guia_transportista ?? null),
                            'peso_guia_remision' => (float) ($g->peso_guia_remision ?? 0),
                            'peso_vehicular_total' => (float) ($g->peso_vehicular_total ?? 0),
                            'con_no_conformidad' => (bool) ($g->con_no_conformidad ?? false),
                        ];
                    }
                } else {
                    $tickets[] = [
                        'id_proveedor' => 0,
                        'id_cliente' => $idCli,
                        'emisor' => 'Cliente',
                        'razon_social' => (string) $cli['razon_social'],
                        'ruc' => $cli['ruc'] !== null ? (string) $cli['ruc'] : null,
                        'id_guia' => null,
                        'id_guia_primer_tramo' => null,
                        'guia_remitente' => null,
                        'guia_transportista' => null,
                        'peso_guia_remision' => 0.0,
                        'peso_vehicular_total' => 0.0,
                        'con_no_conformidad' => false,
                    ];
                }
            }

            foreach ($guiasEntrada as $g) {
                $idCli = (int) ($g->id_cliente_emisor ?? 0);
                if ($idCli > 0 && isset($clientesIncluidos[$idCli])) {
                    continue;
                }
                $cliRow = $idCli > 0 ? DB::table('cliente')->where('id', $idCli)->first() : null;
                $tickets[] = [
                    'id_proveedor' => 0,
                    'id_cliente' => $idCli > 0 ? $idCli : null,
                    'emisor' => 'Cliente',
                    'razon_social' => (string) ($cliRow->razon_social ?? 'Cliente'),
                    'ruc' => $cliRow !== null && ! empty($cliRow->ruc) ? (string) $cliRow->ruc : null,
                    'id_guia' => (int) $g->id,
                    'id_guia_primer_tramo' => (int) $g->id,
                    'guia_remitente' => self::guia_texto($g->guia_remitente ?? null),
                    'guia_transportista' => self::guia_texto($g->guia_transportista ?? null),
                    'peso_guia_remision' => (float) ($g->peso_guia_remision ?? 0),
                    'peso_vehicular_total' => (float) ($g->peso_vehicular_total ?? 0),
                    'con_no_conformidad' => (bool) ($g->con_no_conformidad ?? false),
                ];
            }

            return $tickets;
        }

        if ($tipoIngreso === 'Despacho de Mineral') {
            $despCliente = null;
            if (! empty($recepcionMeta->id_despacho)) {
                $despCliente = DB::table('despacho AS d')
                    ->leftJoin('cliente AS c', 'c.id', '=', 'd.id_cliente')
                    ->where('d.id', (int) $recepcionMeta->id_despacho)
                    ->select(['d.id_cliente', 'c.razon_social', 'c.ruc'])
                    ->first();
            }

            $guias = self::get_guias_recepcion($idRecepcionUnidad, 'Salida');
            if (empty($guias)) {
                $guias = self::get_guias_recepcion($idRecepcionUnidad, 'Entrada');
            }

            if (! empty($guias)) {
                $tickets = [];
                foreach ($guias as $g) {
                    $tickets[] = [
                        'id_proveedor' => 0,
                        'id_cliente' => $despCliente !== null && $despCliente->id_cliente !== null ? (int) $despCliente->id_cliente : null,
                        'emisor' => 'Empresa',
                        'razon_social' => (string) ($despCliente->razon_social ?? 'Despacho de Mineral'),
                        'ruc' => $despCliente !== null && ! empty($despCliente->ruc) ? (string) $despCliente->ruc : null,
                        'id_guia' => (int) $g->id,
                        'id_guia_primer_tramo' => (int) $g->id,
                        'guia_remitente' => self::guia_texto($g->guia_remitente ?? null),
                        'guia_transportista' => self::guia_texto($g->guia_transportista ?? null),
                        'peso_guia_remision' => (float) ($g->peso_guia_remision ?? 0),
                        'peso_vehicular_total' => (float) ($g->peso_vehicular_total ?? 0),
                        'con_no_conformidad' => (bool) ($g->con_no_conformidad ?? false),
                    ];
                }

                return $tickets;
            }

            if ($despCliente !== null) {
                return [[
                    'id_proveedor' => 0,
                    'id_cliente' => $despCliente->id_cliente !== null ? (int) $despCliente->id_cliente : null,
                    'emisor' => 'Empresa',
                    'razon_social' => (string) ($despCliente->razon_social ?? 'Despacho de Mineral'),
                    'ruc' => ! empty($despCliente->ruc) ? (string) $despCliente->ruc : null,
                    'id_guia' => null,
                    'id_guia_primer_tramo' => null,
                    'guia_remitente' => null,
                    'guia_transportista' => null,
                    'peso_guia_remision' => 0.0,
                    'peso_vehicular_total' => 0.0,
                    'con_no_conformidad' => false,
                ]];
            }

            return [];
        }

        $proveedores = LotesMineralDisponiblesData::get_proveedores_carga_unidad($idRecepcionUnidad);
        if (empty($proveedores)) {
            return [];
        }

        $idsProv = array_values(array_unique(array_map(static fn ($p): int => (int) $p['id_proveedor'], $proveedores)));
        $docsPorProv = DB::table('proveedor')
            ->whereIn('id', $idsProv)
            ->select(['id', DB::raw("COALESCE(NULLIF(ruc, ''), NULLIF(dni, '')) AS doc")])
            ->pluck('doc', 'id')
            ->all();

        $guiasUnidad = self::get_guias_recepcion($idRecepcionUnidad, 'Entrada');
        $guiasEntrada = self::get_guias($idRecepcionUnidad, 'Entrada');

        $tickets = [];

        foreach ($proveedores as $proveedor) {
            $idProveedor = (int) $proveedor['id_proveedor'];
            $docProv = ! empty($docsPorProv[$idProveedor])
                ? (string) $docsPorProv[$idProveedor]
                : ($proveedor['ruc'] !== null ? (string) $proveedor['ruc'] : null);

            $guiasProveedor = [];
            foreach ($guiasUnidad as $guiaUnidad) {
                if ((int) ($guiaUnidad->id_proveedor ?? 0) === $idProveedor) {
                    $guiasProveedor[] = $guiaUnidad;
                }
            }

            if (! empty($guiasProveedor)) {
                foreach ($guiasProveedor as $guia) {
                    $tickets[] = [
                        'id_proveedor' => $idProveedor,
                        'id_cliente' => null,
                        'emisor' => 'Proveedor',
                        'razon_social' => (string) $proveedor['razon_social'],
                        'ruc' => $docProv,
                        'id_guia' => (int) $guia->id,
                        'id_guia_primer_tramo' => (int) $guia->id,
                        'guia_remitente' => self::guia_texto($guia->guia_remitente ?? null),
                        'guia_transportista' => self::guia_texto($guia->guia_transportista ?? null),
                        'peso_guia_remision' => (float) ($guia->peso_guia_remision ?? 0),
                        'peso_vehicular_total' => (float) ($guia->peso_vehicular_total ?? 0),
                        'con_no_conformidad' => (bool) ($guia->con_no_conformidad ?? false),
                    ];
                }

                continue;
            }

            $guiaLocal = self::guia_de_proveedor($guiasEntrada, $idProveedor);

            $tickets[] = [
                'id_proveedor' => $idProveedor,
                'id_cliente' => null,
                'emisor' => 'Proveedor',
                'razon_social' => (string) $proveedor['razon_social'],
                'ruc' => $docProv,
                'id_guia' => $guiaLocal['id'] ?? null,
                'id_guia_primer_tramo' => $guiaLocal['id'] ?? null,
                'guia_remitente' => self::guia_texto($guiaLocal['guia_remitente'] ?? null),
                'guia_transportista' => self::guia_texto($guiaLocal['guia_transportista'] ?? null),
                'peso_guia_remision' => 0.0,
                'peso_vehicular_total' => 0.0,
                'con_no_conformidad' => false,
            ];
        }

        return $tickets;
    }

    /**
     * Primera guía de un proveedor dentro de la unidad.
     */
    private static function primera_guia_de_proveedor(int $idRecepcionUnidad, int $idProveedor): ?object
    {
        foreach (self::get_guias_recepcion($idRecepcionUnidad, 'Entrada') as $guia) {
            if ((int) ($guia->id_proveedor ?? 0) === $idProveedor) {
                return $guia;
            }
        }

        return null;
    }

    /**
     * Buscar la guía que pertenece a un proveedor concreto.
     *
     * @param  array<int, array<string, mixed>>  $guias
     * @return array<string, mixed>|null
     */
    private static function guia_de_proveedor(array $guias, int $idProveedor): ?array
    {
        foreach ($guias as $guia) {
            $idProvGuia = (int) ($guia['id_proveedor_emisor'] ?? $guia['id_proveedor'] ?? 0);
            if ($idProvGuia === $idProveedor) {
                return $guia;
            }
        }

        return null;
    }

    private static function guia_texto(mixed $valor): ?string
    {
        if ($valor === null) {
            return null;
        }

        $texto = trim((string) $valor);

        return $texto === '' ? null : $texto;
    }

    /**
     * Obtener listado de guías unificadas asociadas a la recepción.
     * Consulta la tabla `guia` y `lote_guia.id_guia`.
     */
    public static function get_guias_recepcion(int $idRecepcionUnidad, ?string $momento = null): array
    {
        $joinUnidadParticion = LotesMineralDisponiblesData::join_unidad_particion_resuelta('plm', 'unp', true);

        $filtroMomento = '';
        $params = [
            'id_rec1' => $idRecepcionUnidad,
            'id_rec2' => $idRecepcionUnidad,
            'id_rec3' => $idRecepcionUnidad,
            'estado_activo' => EstadoBase::Activo->value,
        ];

        if ($momento !== null && in_array($momento, self::MOMENTOS_VALIDOS, true)) {
            $filtroMomento = ' AND g.momento = :momento ';
            $params['momento'] = $momento;
        }

        $sql = '
            SELECT DISTINCT
                g.id,
                g.id_recepcion_unidad,
                g.momento,
                g.emisor,
                g.id_empresa_emisora,
                g.id_cliente_emisor,
                g.id_proveedor_emisor,
                COALESCE(g.id_proveedor_emisor, 0) AS id_proveedor,
                g.guia_remitente,
                g.guia_transportista,
                g.sin_guia_transportista,
                g.con_no_conformidad,
                g.peso_guia_remision,
                g.peso_vehicular_total,
                g.fecha_emision,
                g.documentos,
                g.created_at
            FROM guia g
            LEFT JOIN lote_guia lg ON lg.id_guia = g.id
            LEFT JOIN lote_mineral lm ON lm.id = lg.id_lote_mineral
            LEFT JOIN particion_lote_mineral plm ON plm.id = lg.id_particion_lote_mineral
            '.$joinUnidadParticion.'
            WHERE (g.id_recepcion_unidad = :id_rec1 OR lm.id_recepcion_unidad = :id_rec2 OR unp.id_unidad_resuelta = :id_rec3)
              AND g.estado = :estado_activo
              '.$filtroMomento.'
            ORDER BY g.id ASC
        ';

        $rows = DB::select($sql, $params);

        foreach ($rows as $r) {
            $docs = self::decodificar_documentos_guia($r->documentos ?? null);
            $r->id = (int) $r->id;
            $r->id_proveedor = (int) $r->id_proveedor;
            $r->id_proveedor_emisor = $r->id_proveedor_emisor !== null ? (int) $r->id_proveedor_emisor : null;
            $r->id_cliente_emisor = $r->id_cliente_emisor !== null ? (int) $r->id_cliente_emisor : null;
            $r->id_empresa_emisora = $r->id_empresa_emisora !== null ? (int) $r->id_empresa_emisora : null;
            $r->guia_remitente_archivo = self::normalizar_archivo_guia($docs['guia_remitente'] ?? null);
            $r->guia_transportista_archivo = self::normalizar_archivo_guia($docs['guia_transportista'] ?? null);
            $r->documentos = $docs;
            $r->es_interno = ($r->emisor ?? '') === 'Empresa';
            $r->sin_guia_transportista = (bool) $r->sin_guia_transportista;
            $r->con_no_conformidad = (bool) $r->con_no_conformidad;
            $r->peso_guia_remision = $r->peso_guia_remision !== null ? (float) $r->peso_guia_remision : 0.0;
            $r->peso_vehicular_total = $r->peso_vehicular_total !== null ? (float) $r->peso_vehicular_total : 0.0;
        }

        return $rows;
    }

    /**
     * Convierte el row crudo al shape que requiere el PDF Ticket de Ingreso.
     */
    private static function hydrate_ticket_ingreso(
        object $row,
        mixed $guia = null,
        ?string $puntoOrigenTexto = null,
        ?string $puntoDestinoTexto = null,
        float $pesoVehicularFallbackKg = 0.0,
    ): array {
        $esDespacho = ($row->tipo_ingreso === 'Despacho de Mineral');
        $esOtrosServicios = ($row->tipo_ingreso === 'Otros Servicios')
            || ($guia !== null && ($guia->emisor ?? '') === 'Cliente');

        $faberoSedeProductiva = self::strOrDash($row->fabero_sede_productiva ?? null);
        $faberoDomicilioFiscal = self::strOrDash($row->fabero_domicilio_fiscal ?? null);
        $faberoRazonSocial = self::strOrDash($row->fabero_razon_social ?? null);
        $faberoRuc = self::strOrDash($row->fabero_ruc ?? null);

        $fechaHoraIngreso = ! empty($row->fecha_hora_ingreso) ? Carbon::parse($row->fecha_hora_ingreso) : null;
        $fechaHoraSalida = ! empty($row->fecha_hora_salida) ? Carbon::parse($row->fecha_hora_salida) : null;

        $formatHora = function (?Carbon $c): string {
            if (! $c) {
                return '—';
            }
            $time = $c->format('h:i:s');
            $meridiem = strtolower($c->format('a')) === 'pm' ? 'p.m.' : 'a.m.';

            return "{$time} {$meridiem}";
        };

        $fechaIngreso = $fechaHoraIngreso ? $fechaHoraIngreso->format('d/m/Y') : '—';
        $horaIngreso = $formatHora($fechaHoraIngreso);
        $fechaSalida = $fechaHoraSalida ? $fechaHoraSalida->format('d/m/Y') : '—';
        $horaSalida = $formatHora($fechaHoraSalida);

        if ($esDespacho) {
            $remitenteRazonSocial = $faberoRazonSocial;
            $remitenteRuc = $faberoRuc;
            $procedencia = $faberoSedeProductiva;
            $destino = self::strOrDash($puntoDestinoTexto ?? ($row->cliente_direccion ?? ($row->cliente_razon_social ?? null)));
            $producto = 'MINERAL AURIFERO EN BRUTO SIN PROCESAR';
        } elseif ($esOtrosServicios) {
            $remitenteRazonSocial = self::strOrDash($row->cliente_razon_social ?? null);
            $remitenteRuc = self::strOrDash($row->cliente_ruc ?? null);
            $procedencia = self::strOrDash($puntoOrigenTexto ?? ($row->cliente_direccion ?? null));
            $destino = $faberoSedeProductiva;
            $producto = 'MINERAL AURIFERO EN BRUTO SIN PROCESAR';
        } else {
            $remitenteRazonSocial = self::strOrDash($row->proveedor_razon_social ?? null);
            $remitenteRuc = self::strOrDash($row->proveedor_ruc ?? null);

            $ubicacionConcesion = implode('-', array_filter([
                $row->concesion_distrito ?? null,
                $row->concesion_provincia ?? null,
                $row->concesion_departamento ?? null,
            ], fn ($p) => ! empty($p)));

            if ($puntoOrigenTexto !== null && $puntoOrigenTexto !== '') {
                $procedencia = $puntoOrigenTexto;
            } elseif (! empty($row->concesion_nombre)) {
                $procedencia = 'CONCESION MINERA: '.$row->concesion_nombre;
                if ($ubicacionConcesion !== '') {
                    $procedencia .= ' UBICADA EN '.$ubicacionConcesion;
                }
            } else {
                $procedencia = self::strOrDash($row->proveedor_direccion ?? null);
            }

            $destino = $faberoSedeProductiva;
            $producto = 'MINERAL AURIFERO EN BRUTO SIN PROCESAR';
        }

        $pesoGuiaTm = null;
        $pesoVehicularTotalTm = null;
        $pVehKg = 0.0;

        if ($guia) {
            $pGuia = isset($guia->peso_guia_remision) ? (float) $guia->peso_guia_remision : 0.0;
            $pVehKg = isset($guia->peso_vehicular_total) ? (float) $guia->peso_vehicular_total : 0.0;

            if ($pGuia > 0) {
                $pesoGuiaTm = $pGuia > 200 ? round($pGuia / 1000, 3) : round($pGuia, 3);
            }

            if (! empty($guia->guia_remitente)) {
                $row->guia_remitente = $guia->guia_remitente;
            }
            if (! empty($guia->guia_transportista)) {
                $row->guia_transportista = $guia->guia_transportista;
            }
        }

        if ($pVehKg <= 0 && $pesoVehicularFallbackKg > 0) {
            $pVehKg = $pesoVehicularFallbackKg;
        }
        if ($pVehKg > 0) {
            $pesoVehicularTotalTm = $pVehKg > 200 ? round($pVehKg / 1000, 3) : round($pVehKg, 3);
        }

        return [
            'id' => (int) $row->recepcion_id,
            'correlativo' => self::strOrDash($row->ticket_correlativo ?? null),
            'tiv' => self::strOrDash($row->ticket_correlativo ?? null),
            'numero_correlativo' => $row->ticket_numero_correlativo !== null ? (int) $row->ticket_numero_correlativo : null,
            'tipo_ingreso' => $row->tipo_ingreso,

            'empresa_fabero' => [
                'razon_social' => $faberoRazonSocial,
                'ruc' => $faberoRuc,
                'domicilio_fiscal' => $faberoDomicilioFiscal,
                'sede_productiva' => $faberoSedeProductiva,
            ],

            'remitente' => [
                'razon_social' => $remitenteRazonSocial,
                'ruc' => $remitenteRuc,
                'procedencia' => $procedencia,
                'destino' => $destino,
                'guia_remitente' => self::strOrDash($row->guia_remitente ?? null),
                'producto' => $producto,
            ],

            'vehiculo' => [
                'placa' => self::strOrDash($row->vehiculo_placa ?? null),
                'marca_tracto' => self::strOrDash($row->vehiculo_marca ?? null),
                'placa_carreta' => self::strOrDash($row->carreta_placa ?? null),
                'marca_carreta' => self::strOrDash($row->carreta_marca ?? null),
                'subcontratista' => '—',
            ],

            'transportista' => [
                'razon_social' => self::strOrDash($row->transportista_razon_social ?? null),
                'ruc' => self::strOrDash($row->transportista_ruc ?? null),
                'guia_transportista' => self::strOrDash($row->guia_transportista ?? null),
                'conductor_nombre' => self::strOrDash($row->conductor_nombre ?? null),
                'licencia' => self::strOrDash($row->conductor_licencia ?? null),
            ],

            'generales' => [
                'fecha_ingreso' => $fechaIngreso,
                'hora_ingreso' => $horaIngreso,
                'fecha_salida' => $fechaSalida,
                'hora_salida' => $horaSalida,
                'peso_guia_tm' => $pesoGuiaTm,
                'peso_vehicular_total_tm' => $pesoVehicularTotalTm,
            ],

            'observaciones' => self::strOrDash($row->observacion ?? null),
        ];
    }

    /**
     * Obtener el ID de la empresa principal (Fabero) sin hardcodear RUC ni ID.
     */
    private static function get_id_empresa_fabero(): ?int
    {
        $empresa = Empresa::where('razon_social', 'like', '%Fabero%')->first() ?? Empresa::first();

        return $empresa ? (int) $empresa->id : null;
    }

    /**
     * Normalizar un array de IDs enteros positivos únicos.
     *
     * @param  array<int, mixed>  $ids
     * @return array<int, int>
     */
    private static function limpiar_ids(array $ids): array
    {
        $limpios = [];
        foreach ($ids as $id) {
            $n = (int) $id;
            if ($n > 0 && ! in_array($n, $limpios, true)) {
                $limpios[] = $n;
            }
        }

        return $limpios;
    }

    private static function strOrDash(?string $v): string
    {
        if ($v === null) {
            return '—';
        }
        $trimmed = trim($v);

        return $trimmed === '' ? '—' : $trimmed;
    }
}
