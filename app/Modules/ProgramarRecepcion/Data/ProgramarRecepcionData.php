<?php

namespace App\Modules\ProgramarRecepcion\Data;

use App\Modules\RecepcionUnidades\Data\RecepcionUnidadesData;
use App\Shared\Enums\_Generic\EstadoBase;
use App\Shared\Enums\_Generic\EstadoPesaje;
use App\Shared\Enums\_Generic\EstadoVisita;
use App\Shared\Enums\_Generic\MotivoTraslado;
use App\Shared\Helpers\ArchivoHelper;
use App\Shared\Helpers\CamposBloqueadosHelper;
use App\Shared\Responses\_Generic\RES_CambiosLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ProgramarRecepcionData
{
    public const TIPO_RECEPCION_MINERAL = 'Recepción de Mineral';

    public const TIPO_DESPACHO_MINERAL = 'Despacho de Mineral';

    public const TIPO_OTROS_SERVICIOS = 'Otros Servicios';

    /**
     * Columnas que admiten edición en una programación NO confirmada.
     *
     * @var array<int, string>
     */
    public const COLUMNAS_EDITABLES = [
        'id_empresa_transporte',
        'id_vehiculo',
        'id_tipo_vehiculo',
        'id_conductor',
        'id_sucursal',
        'id_vehiculo_carreta',
        'tipo_ingreso',
        'id_despacho',
        'fecha_estimada_llegada',
        'observacion',
    ];

    /**
     * Etiquetas legibles de las columnas editables (para `log_cambios`).
     *
     * @var array<string, string>
     */
    public const ETIQUETAS_COLUMNAS = [
        'id_empresa_transporte' => 'Empresa de transporte',
        'id_vehiculo' => 'Vehículo',
        'id_tipo_vehiculo' => 'Tipo de vehículo',
        'id_conductor' => 'Conductor',
        'id_sucursal' => 'Sucursal',
        'id_vehiculo_carreta' => 'Vehículo carreta',
        'tipo_ingreso' => 'Tipo de ingreso',
        'id_despacho' => 'Despacho',
        'estado_despacho' => 'Estado de despacho',
        'fecha_estimada_llegada' => 'Fecha estimada de llegada',
        'observacion' => 'Observación',
    ];

    /**
     * Obtener programaciones (recepciones con es_programacion = 1) o una por ID.
     *
     * Usa la misma consulta y normalización para listado y registro único,
     * garantizando idéntica estructura de respuesta (patrón `EmpresasData`).
     *
     * @param  array<string, mixed>  $filtros
     * @return array<int, object>|array<string, mixed>|null
     */
    public static function get_programaciones(array $filtros = [], ?int $id = null): array|null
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
        WHERE ru.es_recepcion_ficticia = 0
        ';

        $params = [];

        if ($id !== null) {
            $sql .= ' AND ru.id = :id LIMIT 1';
            $params['id'] = $id;

            $item = DB::selectOne($sql, $params);
            if (! $item) {
                return null;
            }

            self::normalizar_fila_programacion($item);
            self::hidratar_relaciones([$item]);

            return (array) $item;
        }

        $sql .= ' AND ru.es_programacion = 1';

        $estado = $filtros['estado_confirmacion'] ?? null;
        if ($estado === 'pendientes' || ($estado === null && ($filtros['solo_pendientes'] ?? false) === true)) {
            $sql .= ' AND ru.fecha_hora_ingreso IS NULL';
        } elseif ($estado === 'confirmadas') {
            $sql .= ' AND ru.fecha_hora_ingreso IS NOT NULL';
        }

        $referenciaFecha = 'DATE(COALESCE(ru.fecha_hora_ingreso, ru.fecha_estimada_llegada, ru.created_at))';
        $esPendiente = '(ru.es_programacion = 1 AND ru.fecha_hora_ingreso IS NULL)';

        if (! empty($filtros['fecha_inicio'])) {
            $sql .= ' AND ('.$esPendiente.' OR '.$referenciaFecha.' >= :fecha_inicio)';
            $params['fecha_inicio'] = $filtros['fecha_inicio'];
        }
        if (! empty($filtros['fecha_fin'])) {
            $sql .= ' AND ('.$esPendiente.' OR '.$referenciaFecha.' <= :fecha_fin)';
            $params['fecha_fin'] = $filtros['fecha_fin'];
        }

        $sql .= ' ORDER BY COALESCE(ru.fecha_hora_ingreso, ru.fecha_estimada_llegada, ru.created_at) DESC';

        $results = DB::select($sql, $params);
        foreach ($results as $item) {
            self::normalizar_fila_programacion($item);
        }

        self::hidratar_relaciones($results);

        return $results;
    }

    /**
     * Obtener una recepción/programación por su ID con la misma estructura del listado.
     *
     * @return array<string, mixed>|null
     */
    public static function get_programacion_by_id(int $id): ?array
    {
        $row = self::get_programaciones(id: $id);

        return is_array($row) ? $row : null;
    }

    private static function normalizar_fila_programacion(object $item): void
    {
        $item->es_programacion = (int) ($item->es_programacion ?? 0) === 1;
        $item->es_recepcion_ficticia = (int) ($item->es_recepcion_ficticia ?? 0) === 1;
        $item->evidencias = self::normalizar_evidencias($item->evidencias ?? null);
        $item->log_cambios = self::normalizar_log_cambios($item->log_cambios ?? null);
        $item->campos_bloqueados = CamposBloqueadosHelper::normalizar($item->campos_bloqueados ?? null);
    }

    /**
     * Detalle completo de una programación + visita asociada + vehículos + visitantes.
     *
     * @return array<string, mixed>|null
     */
    public static function get_programacion_full(int $id): ?array
    {
        $programacion = self::get_programacion_by_id($id);
        if ($programacion === null) {
            return null;
        }

        $visita = DB::selectOne('
            SELECT
                rv.id AS id_recepcion_visita,
                rv.id_motivo_ingreso,
                mi.nombre AS motivo_ingreso_nombre,
                rv.fecha_hora_ingreso,
                rv.observacion,
                rv.estado
            FROM recepcion_visita rv
            LEFT JOIN motivo_ingreso mi ON mi.id = rv.id_motivo_ingreso
            WHERE rv.id_recepcion_unidad = :id
            LIMIT 1
        ', ['id' => $id]);

        $visitaId = $visita->id_recepcion_visita ?? null;
        $visitaPayload = $visita ? (array) $visita : null;

        if ($visitaId !== null) {
            $vehiculos = DB::select('
                SELECT
                    id, id_recepcion_visita, placa, cantidad_personas, url_foto
                FROM visita_vehiculo
                WHERE id_recepcion_visita = :id
                ORDER BY id ASC
            ', ['id' => $visitaId]);

            foreach ($vehiculos as $vv) {
                $vv->url_foto = $vv->url_foto ? json_decode($vv->url_foto, true) : null;
            }

            $detalles = DB::select('
                SELECT
                    rvd.id AS id_detalle,
                    rvd.id_visitante,
                    rvd.id_visita_vehiculo,
                    rvd.es_conductor,
                    rvd.estado,
                    v.nombre AS visitante_nombre,
                    v.apellido AS visitante_apellido,
                    v.dni AS visitante_dni,
                    v.telefono AS visitante_telefono,
                    rvd.url_foto_documento
                FROM recepcion_visita_detalle rvd
                INNER JOIN visitante v ON v.id = rvd.id_visitante
                WHERE rvd.id_recepcion_visita = :id
                ORDER BY rvd.es_conductor DESC, rvd.id ASC
            ', ['id' => $visitaId]);

            foreach ($detalles as $d) {
                $d->url_foto_documento = $d->url_foto_documento ? json_decode($d->url_foto_documento, true) : null;
                if (isset($d->es_conductor)) {
                    $d->es_conductor = (int) $d->es_conductor === 1;
                }
            }

            $visitaPayload['vehiculos'] = $vehiculos;
            $visitaPayload['detalles'] = $detalles;
        }

        $programacion['visita'] = $visitaPayload;

        return $programacion;
    }

    /**
     * Listar despachos activos (no anulados y no finalizados), con su cliente y puntos de llegada.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function get_despachos_activos(): array
    {
        $rows = DB::select('
            SELECT
                d.id,
                d.correlativo,
                d.numero_correlativo,
                d.id_cliente,
                cl.razon_social AS cliente,
                cl.ruc AS cliente_ruc,
                d.id_empresa,
                e.razon_social AS empresa_razon_social,
                d.id_punto_destino,
                d.created_at
            FROM despacho d
            LEFT JOIN cliente cl ON cl.id = d.id_cliente
            LEFT JOIN empresa e ON e.id = d.id_empresa
            WHERE d.es_anulado = 0
              AND d.esta_finalizado = 0
            ORDER BY d.id DESC
        ');

        if (empty($rows)) {
            return [];
        }

        $idsCliente = array_values(array_unique(array_filter(array_map(
            static fn ($r) => (int) ($r->id_cliente ?? 0),
            $rows,
        ))));

        $puntosPorCliente = self::get_puntos_destino_por_clientes($idsCliente);

        $resultado = [];
        foreach ($rows as $row) {
            $idCliente = (int) ($row->id_cliente ?? 0);
            $resultado[] = [
                'id' => (int) $row->id,
                'correlativo' => $row->correlativo !== null ? (string) $row->correlativo : '',
                'numero_correlativo' => $row->numero_correlativo !== null ? (int) $row->numero_correlativo : null,
                'id_cliente' => $idCliente ?: null,
                'cliente' => $row->cliente !== null ? (string) $row->cliente : '',
                'cliente_ruc' => $row->cliente_ruc !== null ? (string) $row->cliente_ruc : null,
                'id_empresa' => $row->id_empresa !== null ? (int) $row->id_empresa : null,
                'empresa_razon_social' => $row->empresa_razon_social !== null ? (string) $row->empresa_razon_social : null,
                'id_punto_destino' => $row->id_punto_destino !== null ? (int) $row->id_punto_destino : null,
                'created_at' => $row->created_at !== null ? (string) $row->created_at : null,
                'puntos_destino' => $puntosPorCliente[$idCliente] ?? [],
            ];
        }

        return $resultado;
    }

    /**
     * Obtener un despacho por ID.
     */
    public static function get_despacho_by_id(int $id): ?object
    {
        return DB::selectOne('
            SELECT
                id,
                id_cliente,
                id_empresa,
                id_punto_destino,
                correlativo,
                es_anulado,
                esta_finalizado
            FROM despacho
            WHERE id = :id
            LIMIT 1
        ', ['id' => $id]);
    }

    /**
     * Listar clientes activos (para Otros Servicios).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function get_clientes(): array
    {
        $rows = DB::select('
            SELECT
                id,
                ruc,
                razon_social,
                direccion,
                para_venta_mineral
            FROM cliente
            WHERE (estado IS NULL OR estado != :eliminado)
            ORDER BY razon_social ASC
        ', ['eliminado' => EstadoBase::Eliminado->value]);

        return array_map(static fn ($r) => [
            'id' => (int) $r->id,
            'ruc' => $r->ruc !== null ? (string) $r->ruc : null,
            'razon_social' => $r->razon_social !== null ? (string) $r->razon_social : '',
            'direccion' => $r->direccion !== null ? (string) $r->direccion : null,
            'para_venta_mineral' => (int) ($r->para_venta_mineral ?? 0) === 1,
        ], $rows);
    }

    /**
     * Listar puntos de origen (punto_guia) de un proveedor.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function get_puntos_origen_proveedor(int $idProveedor): array
    {
        $rows = DB::select('
            SELECT
                pg.id,
                pg.id_proveedor,
                pg.id_cliente,
                pg.tipo,
                pg.direccion,
                pg.id_departamento,
                dep.nombre AS departamento,
                pg.id_provincia,
                prov.nombre AS provincia,
                pg.id_distrito,
                dist.nombre AS distrito,
                pg.estado
            FROM punto_guia pg
            LEFT JOIN departamento dep ON dep.id = pg.id_departamento
            LEFT JOIN provincia prov ON prov.id = pg.id_provincia
            LEFT JOIN distrito dist ON dist.id = pg.id_distrito
            WHERE pg.id_proveedor = :id_proveedor
              AND (pg.estado IS NULL OR pg.estado != :eliminado)
            ORDER BY (CASE WHEN pg.tipo = "Partida" THEN 0 ELSE 1 END), pg.direccion ASC
        ', [
            'id_proveedor' => $idProveedor,
            'eliminado' => EstadoBase::Eliminado->value,
        ]);

        return array_map([self::class, 'map_punto_guia'], $rows);
    }

    /**
     * Listar puntos de destino (punto_guia) de un cliente.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function get_puntos_destino_cliente(int $idCliente): array
    {
        return self::get_puntos_destino_por_clientes([$idCliente])[$idCliente] ?? [];
    }

    /**
     * Listar concesiones destacando primero las vinculadas al proveedor.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function get_concesiones_proveedor(int $idProveedor): array
    {
        $rows = DB::select('
            SELECT
                c.id,
                c.nombre,
                c.codigo_reinfo,
                c.estado,
                CASE WHEN cp.id_concesion IS NOT NULL THEN 1 ELSE 0 END AS es_del_proveedor
            FROM concesion c
            LEFT JOIN (
                SELECT DISTINCT id_concesion
                FROM concesion_proveedor
                WHERE id_proveedor = :id_proveedor
            ) cp ON cp.id_concesion = c.id
            WHERE (c.estado IS NULL OR c.estado != :eliminado)
            ORDER BY es_del_proveedor DESC, c.nombre ASC
        ', [
            'id_proveedor' => $idProveedor,
            'eliminado' => EstadoBase::Eliminado->value,
        ]);

        return array_map(static fn ($r) => [
            'id' => (int) $r->id,
            'nombre' => $r->nombre !== null ? (string) $r->nombre : '',
            'codigo_reinfo' => $r->codigo_reinfo !== null ? (string) $r->codigo_reinfo : null,
            'estado' => $r->estado !== null ? (string) $r->estado : null,
            'es_del_proveedor' => (int) $r->es_del_proveedor === 1,
        ], $rows);
    }

    /**
     * Validar si una guía (remitente o transportista) ya existe en otra recepción.
     */
    public static function validar_unicidad_guia(
        string $emisor,
        ?int $idProveedorEmisor,
        ?int $idEmpresaEmisora,
        ?string $guiaRemitente,
        ?string $guiaTransportista,
        ?int $excluirRecepcionId = null,
    ): ?string {
        $remitente = strtoupper(trim((string) ($guiaRemitente ?? '')));
        $transportista = strtoupper(trim((string) ($guiaTransportista ?? '')));

        if ($remitente === '' && $transportista === '') {
            return null;
        }

        if ($emisor === 'Proveedor' && ! $idProveedorEmisor) {
            return null;
        }

        if ($emisor === 'Empresa' && ! $idEmpresaEmisora) {
            return null;
        }

        $check = function (string $campo, string $valor, string $etiqueta) use ($emisor, $idProveedorEmisor, $idEmpresaEmisora, $excluirRecepcionId): ?string {
            $query = DB::table('guia')
                ->where($campo, $valor)
                ->where('emisor', $emisor)
                ->where(function ($q) {
                    $q->whereNull('estado')->orWhere('estado', '!=', EstadoBase::Eliminado->value);
                });

            if ($emisor === 'Proveedor') {
                $query->where('id_proveedor_emisor', $idProveedorEmisor);
            } else {
                $query->where('id_empresa_emisora', $idEmpresaEmisora);
            }

            if ($excluirRecepcionId !== null) {
                $query->where('id_recepcion_unidad', '!=', $excluirRecepcionId);
            }

            if ($query->exists()) {
                return "La {$etiqueta} {$valor} ya está registrada en otra programación/recepción.";
            }

            return null;
        };

        if ($remitente !== '') {
            $err = $check('guia_remitente', $remitente, 'guía remitente');
            if ($err !== null) {
                return $err;
            }
        }

        if ($transportista !== '') {
            $err = $check('guia_transportista', $transportista, 'guía transportista');
            if ($err !== null) {
                return $err;
            }
        }

        return null;
    }

    /**
     * Crear una programación (recepcion_unidad con es_programacion = 1).
     *
     * @param  array<string, mixed>  $data
     */
    public static function crear_programacion(array $data): int
    {
        $tipoIngreso = $data['tipo_ingreso'] ?? null;
        $proveedores = self::normalizar_ids($data['proveedores'] ?? []);
        $clientes = self::normalizar_ids($data['clientes'] ?? []);
        $guias = is_array($data['guias'] ?? null) ? $data['guias'] : [];
        $idEmpleadoAutoriza = (int) $data['id_empleado_autoriza'];

        $insert = [
            'id_empleado_autoriza' => $idEmpleadoAutoriza,
            'id_empresa_transporte' => $data['id_empresa_transporte'],
            'id_vehiculo' => $data['id_vehiculo'] ?? null,
            'id_tipo_vehiculo' => $data['id_tipo_vehiculo'] ?? null,
            'id_conductor' => $data['id_conductor'] ?? null,
            'id_sucursal' => $data['id_sucursal'] ?? null,
            'id_vehiculo_carreta' => $data['id_vehiculo_carreta'] ?? null,
            'tipo_ingreso' => $tipoIngreso,
            'id_despacho' => $tipoIngreso === self::TIPO_DESPACHO_MINERAL ? ($data['id_despacho'] ?? null) : null,
            'estado_despacho' => $tipoIngreso === self::TIPO_DESPACHO_MINERAL ? 'En Espera' : null,
            'fecha_estimada_llegada' => $data['fecha_estimada_llegada'] ?? null,
            'observacion' => $data['observacion'] ?? null,
            'es_programacion' => 1,
            'created_at' => now()->toDateTimeString(),
        ];

        $bloqueados = CamposBloqueadosHelper::calcular($insert);
        if (! empty($bloqueados)) {
            $insert['campos_bloqueados'] = json_encode(array_values(array_unique($bloqueados)));
        }

        return DB::transaction(function () use ($insert, $tipoIngreso, $proveedores, $clientes, $guias, $idEmpleadoAutoriza) {
            $id = (int) DB::table('recepcion_unidad')->insertGetId($insert);

            if ($tipoIngreso === self::TIPO_RECEPCION_MINERAL) {
                if (! empty($proveedores)) {
                    RecepcionUnidadesData::sync_proveedores_recepcion($id, $proveedores);
                }
                self::sync_guias($id, $guias, $idEmpleadoAutoriza);
            } elseif ($tipoIngreso === self::TIPO_OTROS_SERVICIOS) {
                self::sync_clientes_recepcion($id, $clientes);
            } elseif ($tipoIngreso === self::TIPO_DESPACHO_MINERAL) {
                if (! empty($clientes)) {
                    self::sync_clientes_recepcion($id, $clientes);
                }
                self::sync_guias($id, $guias, $idEmpleadoAutoriza);
            }

            return $id;
        });
    }

    /**
     * Actualizar programación (solo permitido mientras NO esté confirmada).
     *
     * @param  array<string, mixed>  $data
     */
    public static function actualizar_programacion(int $id, array $data, int $idEmpleado): bool
    {
        $fila = DB::table('recepcion_unidad')
            ->where('id', $id)
            ->where('es_programacion', 1)
            ->where('es_recepcion_ficticia', 0)
            ->first();

        if ($fila === null || ! empty($fila->id_empleado_recepcion)) {
            return false;
        }

        $tipoIngreso = array_key_exists('tipo_ingreso', $data)
            ? ($data['tipo_ingreso'] === '' ? null : $data['tipo_ingreso'])
            : ($fila->tipo_ingreso ?? null);

        $update = [];
        foreach (self::COLUMNAS_EDITABLES as $columna) {
            if (! array_key_exists($columna, $data)) {
                continue;
            }
            $valor = $data[$columna];
            $update[$columna] = ($valor === '' ? null : $valor);
        }

        if ($tipoIngreso === self::TIPO_DESPACHO_MINERAL) {
            $update['id_despacho'] = $data['id_despacho'] ?? $fila->id_despacho ?? null;
            if (empty($fila->estado_despacho)) {
                $update['estado_despacho'] = 'En Espera';
            }
        } else {
            $update['id_despacho'] = null;
            $update['estado_despacho'] = null;
        }

        $cambios = [];

        foreach ($update as $columna => $valorNuevo) {
            $valorAnterior = $fila->{$columna} ?? null;
            if (self::mismo_valor($valorAnterior, $valorNuevo)) {
                continue;
            }
            $cambios[] = [
                'campo_bd' => $columna,
                'campo' => self::ETIQUETAS_COLUMNAS[$columna] ?? $columna,
                'valor_anterior' => self::valor_legible($valorAnterior),
                'valor_nuevo' => self::valor_legible($valorNuevo),
            ];
        }

        $proveedoresNuevos = $tipoIngreso === self::TIPO_RECEPCION_MINERAL
            ? self::normalizar_ids($data['proveedores'] ?? [])
            : [];
        $clientesNuevos = in_array($tipoIngreso, [self::TIPO_OTROS_SERVICIOS, self::TIPO_DESPACHO_MINERAL], true)
            ? self::normalizar_ids($data['clientes'] ?? [])
            : [];
        $guiasNuevas = in_array($tipoIngreso, [self::TIPO_RECEPCION_MINERAL, self::TIPO_DESPACHO_MINERAL], true)
            ? (is_array($data['guias'] ?? null) ? $data['guias'] : [])
            : [];

        $proveedoresAnteriores = RecepcionUnidadesData::get_proveedores_recepcion($id);
        foreach (self::diff_proveedores($proveedoresAnteriores, $proveedoresNuevos) as $cambio) {
            $cambios[] = $cambio;
        }

        if (Schema::hasTable('cliente_recepcion')) {
            $clientesAnteriores = self::get_clientes_recepcion($id);
            foreach (self::diff_clientes($clientesAnteriores, $clientesNuevos) as $cambio) {
                $cambios[] = $cambio;
            }
        }

        $guiasAnteriores = self::get_guias_por_recepcion([$id])[$id] ?? [];
        $resumenAnterior = self::resumen_guias($guiasAnteriores);
        $resumenNuevo = self::resumen_guias($guiasNuevas);
        if ($resumenAnterior !== $resumenNuevo) {
            $cambios[] = [
                'campo_bd' => 'guias',
                'campo' => 'Guías',
                'valor_anterior' => $resumenAnterior,
                'valor_nuevo' => $resumenNuevo,
            ];
        }

        if (! empty($cambios)) {
            $logActual = self::normalizar_log_cambios($fila->log_cambios ?? null);
            array_unshift($logActual, RES_CambiosLog::crear($idEmpleado, 'Edición de programación', $cambios));
            $update['log_cambios'] = json_encode($logActual);
        }

        $afectadas = 0;

        DB::transaction(function () use ($id, $update, $proveedoresNuevos, $clientesNuevos, $guiasNuevas, $idEmpleado, &$afectadas) {
            if (! empty($update)) {
                $afectadas = DB::table('recepcion_unidad')
                    ->where('id', $id)
                    ->where('es_programacion', 1)
                    ->whereNull('id_empleado_recepcion')
                    ->update($update);
            }

            RecepcionUnidadesData::sync_proveedores_recepcion($id, $proveedoresNuevos);
            self::sync_clientes_recepcion($id, $clientesNuevos);
            self::sync_guias($id, $guiasNuevas, $idEmpleado);
        });

        return $afectadas > 0 || empty($cambios);
    }

    /**
     * Confirmar una programación. Marca la fila como 'En Planta' y registra id_empleado_recepcion.
     */
    public static function confirmar_programacion(
        int $id,
        int $idEmpleadoRecepcion,
        array $overrides = [],
        ?string $observacion = null,
        array $archivosEvidencias = [],
    ): bool {
        $recepcion = self::get_programacion_by_id($id);
        if (! $recepcion) {
            return false;
        }

        return DB::transaction(function () use ($recepcion, $id, $idEmpleadoRecepcion, $overrides, $observacion, $archivosEvidencias) {
            $ticketId = $recepcion['id_ticket_recepcion_unidades'] ?? null;
            if (empty($ticketId)) {
                $ticket = RecepcionUnidadesData::generar_ticket_recepcion_unidad();
                $overrides['id_ticket_recepcion_unidades'] = $ticket['id'];
            }

            $baseUpdate = [
                'id_empleado_recepcion' => $idEmpleadoRecepcion,
                'fecha_hora_ingreso' => now()->toDateTimeString(),
                'estado' => EstadoVisita::EnPlanta->value,
                'estado_pesaje' => EstadoPesaje::SinPesar->value,
            ];

            if (! empty($recepcion['id_despacho'])) {
                $baseUpdate['estado_despacho'] = 'En Planta';
            }

            $update = array_merge($baseUpdate, $overrides);

            $ok = DB::table('recepcion_unidad')
                ->where('id', $id)
                ->where('es_programacion', 1)
                ->whereNull('id_empleado_recepcion')
                ->update($update) > 0;

            if (! $ok) {
                return false;
            }

            $extraUpdate = [];
            $cambios = [];
            $motivo = 'Confirmación inicial';

            $observacionAnterior = $recepcion['observacion'] ?? null;
            if ($observacion !== null && $observacion !== ($observacionAnterior ?? '')) {
                $cambios[] = [
                    'campo_bd' => 'observacion',
                    'campo' => 'Observación',
                    'valor_anterior' => $observacionAnterior !== null && $observacionAnterior !== '' ? $observacionAnterior : '— (vacío)',
                    'valor_nuevo' => $observacion !== '' ? $observacion : '— (vacío)',
                ];
                $extraUpdate['observacion'] = $observacion;
            }

            $evidenciasAnteriores = is_array($recepcion['evidencias'] ?? null) ? $recepcion['evidencias'] : [];
            $evidenciasActuales = $evidenciasAnteriores;
            if (! empty($archivosEvidencias)) {
                $nuevas = ArchivoHelper::guardarArchivos('recepcion-unidad', $archivosEvidencias);
                $evidenciasActuales = array_merge($evidenciasActuales, $nuevas);
            }
            $nombresAnt = array_values(array_filter(array_map(
                static fn ($e) => is_array($e) ? ($e['nombre_original'] ?? null) : null,
                $evidenciasAnteriores,
            )));
            $nombresNue = array_values(array_filter(array_map(
                static fn ($e) => is_array($e) ? ($e['nombre_original'] ?? null) : null,
                $evidenciasActuales,
            )));
            sort($nombresAnt);
            sort($nombresNue);
            if ($nombresAnt !== $nombresNue) {
                $cambios[] = [
                    'campo_bd' => 'evidencias',
                    'campo' => 'Evidencias',
                    'valor_anterior' => ! empty($nombresAnt) ? implode(', ', $nombresAnt) : '— (sin evidencias)',
                    'valor_nuevo' => ! empty($nombresNue) ? implode(', ', $nombresNue) : '— (sin evidencias)',
                ];
                $extraUpdate['evidencias'] = json_encode($evidenciasActuales);
            }

            if (! empty($cambios)) {
                $logActual = self::normalizar_log_cambios($recepcion['log_cambios'] ?? null);
                array_unshift($logActual, RES_CambiosLog::crear($idEmpleadoRecepcion, $motivo, $cambios));
                $extraUpdate['log_cambios'] = json_encode($logActual);
            }

            if (! empty($extraUpdate)) {
                DB::table('recepcion_unidad')->where('id', $id)->update($extraUpdate);
            }

            // Garantizar una guía base por cada proveedor/cliente al confirmar ingreso.
            $proveedoresIds = array_map(
                static fn ($p) => (int) (is_array($p) ? ($p['id_proveedor'] ?? $p['id_proveedor_minero'] ?? 0) : ($p->id_proveedor ?? $p->id_proveedor_minero ?? 0)),
                is_array($recepcion['proveedores'] ?? null) ? $recepcion['proveedores'] : []
            );
            $clientesIds = ($recepcion['tipo_ingreso'] ?? null) === self::TIPO_OTROS_SERVICIOS
                ? array_map(
                    static fn ($c) => (int) (is_array($c) ? ($c['id_cliente'] ?? 0) : ($c->id_cliente ?? 0)),
                    is_array($recepcion['clientes'] ?? null) ? $recepcion['clientes'] : []
                )
                : [];
            RecepcionUnidadesData::asegurar_guias_entidades(
                $id,
                $proveedoresIds,
                $clientesIds,
                $idEmpleadoRecepcion
            );

            return true;
        });
    }

    /**
     * Actualizar la observación y/o evidencias de una recepción ya confirmada.
     */
    public static function actualizar_observacion_evidencias(
        int $id,
        ?string $observacion,
        ?string $observacionSalida,
        array $evidenciasExistentes,
        array $archivosNuevos,
        int $idEmpleado,
        ?string $motivo = null,
    ): int {
        return DB::transaction(function () use ($id, $observacion, $observacionSalida, $evidenciasExistentes, $archivosNuevos, $idEmpleado, $motivo) {
            $recepcion = self::get_programacion_by_id($id);
            if (! $recepcion) {
                return 0;
            }

            $cambios = [];

            $observacionAnterior = $recepcion['observacion'] ?? null;
            if (($observacion ?? '') !== ($observacionAnterior ?? '')) {
                $cambios[] = [
                    'campo_bd' => 'observacion',
                    'campo' => 'Observación',
                    'valor_anterior' => $observacionAnterior !== null && $observacionAnterior !== '' ? $observacionAnterior : '— (vacío)',
                    'valor_nuevo' => $observacion !== null && $observacion !== '' ? $observacion : '— (vacío)',
                ];
            }

            $observacionSalidaAnterior = $recepcion['observacion_salida'] ?? null;
            if (($observacionSalida ?? '') !== ($observacionSalidaAnterior ?? '')) {
                $cambios[] = [
                    'campo_bd' => 'observacion_salida',
                    'campo' => 'Observación Salida',
                    'valor_anterior' => $observacionSalidaAnterior !== null && $observacionSalidaAnterior !== '' ? $observacionSalidaAnterior : '— (vacío)',
                    'valor_nuevo' => $observacionSalida !== null && $observacionSalida !== '' ? $observacionSalida : '— (vacío)',
                ];
            }

            $evidenciasActuales = $evidenciasExistentes;
            if (! empty($archivosNuevos)) {
                $subidos = ArchivoHelper::guardarArchivos('recepcion-unidad', $archivosNuevos);
                $evidenciasActuales = array_merge($evidenciasActuales, $subidos);
            }

            $evidenciasAnteriores = is_array($recepcion['evidencias'] ?? null) ? $recepcion['evidencias'] : [];
            $nombresAnt = array_values(array_filter(array_map(
                static fn ($e) => is_array($e) ? ($e['nombre_original'] ?? null) : null,
                $evidenciasAnteriores,
            )));
            $nombresNue = array_values(array_filter(array_map(
                static fn ($e) => is_array($e) ? ($e['nombre_original'] ?? null) : null,
                $evidenciasActuales,
            )));
            sort($nombresAnt);
            sort($nombresNue);
            if ($nombresAnt !== $nombresNue) {
                $cambios[] = [
                    'campo_bd' => 'evidencias',
                    'campo' => 'Evidencias',
                    'valor_anterior' => ! empty($nombresAnt) ? implode(', ', $nombresAnt) : '— (sin evidencias)',
                    'valor_nuevo' => ! empty($nombresNue) ? implode(', ', $nombresNue) : '— (sin evidencias)',
                ];
            }

            if (empty($cambios)) {
                return 0;
            }

            $update = [];
            if (in_array('observacion', array_column($cambios, 'campo_bd'), true)) {
                $update['observacion'] = $observacion;
            }
            if (in_array('observacion_salida', array_column($cambios, 'campo_bd'), true)) {
                $update['observacion_salida'] = $observacionSalida;
            }
            if (in_array('evidencias', array_column($cambios, 'campo_bd'), true)) {
                $update['evidencias'] = json_encode($evidenciasActuales);
            }

            $logActual = self::normalizar_log_cambios($recepcion['log_cambios'] ?? null);
            array_unshift($logActual, RES_CambiosLog::crear($idEmpleado, $motivo, $cambios));
            $update['log_cambios'] = json_encode($logActual);

            DB::table('recepcion_unidad')->where('id', $id)->update($update);

            return count($cambios);
        });
    }

    /**
     * Hidratar `proveedores`, `clientes` (protegido) y `guias` (desde tabla `guia`).
     *
     * @param  array<int, object>  $rows
     */
    private static function hidratar_relaciones(array $rows): void
    {
        if (empty($rows)) {
            return;
        }

        $ids = array_map(static fn ($r) => (int) $r->id, $rows);

        $proveedoresPorRecepcion = RecepcionUnidadesData::get_proveedores_por_recepcion($ids);
        $clientesPorRecepcion = Schema::hasTable('cliente_recepcion')
            ? self::get_clientes_por_recepcion($ids)
            : [];
        $guiasPorRecepcion = self::get_guias_por_recepcion($ids);

        foreach ($rows as $row) {
            $idRecepcion = (int) $row->id;
            $row->proveedores = array_values($proveedoresPorRecepcion[$idRecepcion] ?? []);
            $row->clientes = array_values($clientesPorRecepcion[$idRecepcion] ?? []);
            $row->guias = array_values($guiasPorRecepcion[$idRecepcion] ?? []);
        }
    }

    /**
     * Obtener clientes asociados a múltiples recepciones (solo llamar si la tabla existe).
     *
     * @param  array<int, int>  $idsRecepcion
     * @return array<int, array<int, array{id_cliente: int, razon_social: string, ruc: ?string}>>
     */
    private static function get_clientes_por_recepcion(array $idsRecepcion): array
    {
        if (! Schema::hasTable('cliente_recepcion')) {
            return [];
        }

        $ids = array_values(array_unique(array_filter(array_map('intval', $idsRecepcion))));
        if (empty($ids)) {
            return [];
        }

        $placeholders = [];
        $params = [];
        foreach ($ids as $index => $id) {
            $key = 'id_rec_'.$index;
            $placeholders[] = ':'.$key;
            $params[$key] = $id;
        }

        $rows = DB::select('
            SELECT
                cr.id_recepcion_unidad,
                cr.id_cliente,
                cl.razon_social,
                cl.ruc
            FROM cliente_recepcion cr
            LEFT JOIN cliente cl ON cl.id = cr.id_cliente
            WHERE cr.id_recepcion_unidad IN ('.implode(', ', $placeholders).')
            ORDER BY cr.id_recepcion_unidad ASC, cr.id ASC
        ', $params);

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
     * Obtener clientes de una recepción.
     *
     * @return array<int, array{id_cliente: int, razon_social: string, ruc: ?string}>
     */
    private static function get_clientes_recepcion(int $idRecepcion): array
    {
        return self::get_clientes_por_recepcion([$idRecepcion])[$idRecepcion] ?? [];
    }

    /**
     * Sincronizar clientes en `cliente_recepcion` (protegido con Schema::hasTable).
     *
     * @param  array<int, int>  $idsCliente
     */
    private static function sync_clientes_recepcion(int $idRecepcion, array $idsCliente): void
    {
        if (! Schema::hasTable('cliente_recepcion')) {
            return;
        }

        DB::table('cliente_recepcion')
            ->where('id_recepcion_unidad', $idRecepcion)
            ->delete();

        $ids = self::normalizar_ids($idsCliente);
        if (empty($ids)) {
            return;
        }

        $filas = [];
        foreach ($ids as $idCliente) {
            $filas[] = [
                'id_recepcion_unidad' => $idRecepcion,
                'id_cliente' => $idCliente,
            ];
        }

        DB::table('cliente_recepcion')->insert($filas);
    }

    /**
     * Obtener guías desde la tabla `guia` para múltiples recepciones.
     *
     * @param  array<int, int>  $idsRecepcion
     * @return array<int, array<int, array<string, mixed>>>
     */
    private static function get_guias_por_recepcion(array $idsRecepcion): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $idsRecepcion))));
        if (empty($ids)) {
            return [];
        }

        $placeholders = [];
        $params = ['eliminado' => EstadoBase::Eliminado->value];
        foreach ($ids as $index => $id) {
            $key = 'id_rec_'.$index;
            $placeholders[] = ':'.$key;
            $params[$key] = $id;
        }

        $rows = DB::select('
            SELECT
                g.id,
                g.id_empleado_registro,
                g.id_recepcion_unidad,
                g.id_punto_origen,
                po.direccion AS punto_origen_direccion,
                g.id_punto_destino,
                pd.direccion AS punto_destino_direccion,
                g.momento,
                g.emisor,
                g.id_empresa_emisora,
                e.razon_social AS empresa_emisora_razon_social,
                g.id_cliente_emisor,
                cl.razon_social AS cliente_emisor_razon_social,
                g.id_proveedor_emisor,
                p.razon_social AS proveedor_emisor_razon_social,
                g.id_concesion,
                con.nombre AS concesion_nombre,
                con.codigo_reinfo AS concesion_codigo_reinfo,
                g.con_no_conformidad,
                g.peso_guia_remision,
                g.peso_vehicular_total,
                g.motivo_traslado,
                g.fecha_inicio_traslado,
                g.fecha_emision,
                g.fecha_en_planta,
                g.guia_remitente,
                g.guia_transportista,
                g.sin_guia_transportista,
                g.documentos,
                g.created_at,
                g.estado
            FROM guia g
            LEFT JOIN punto_guia po ON po.id = g.id_punto_origen
            LEFT JOIN punto_guia pd ON pd.id = g.id_punto_destino
            LEFT JOIN empresa e ON e.id = g.id_empresa_emisora
            LEFT JOIN cliente cl ON cl.id = g.id_cliente_emisor
            LEFT JOIN proveedor p ON p.id = g.id_proveedor_emisor
            LEFT JOIN concesion con ON con.id = g.id_concesion
            WHERE g.id_recepcion_unidad IN ('.implode(', ', $placeholders).')
              AND (g.estado IS NULL OR g.estado != :eliminado)
            ORDER BY g.id_recepcion_unidad ASC, g.id ASC
        ', $params);

        $porRecepcion = [];
        foreach ($rows as $row) {
            $docs = self::normalizar_documentos_guia($row->documentos ?? null);
            $porRecepcion[(int) $row->id_recepcion_unidad][] = [
                'id' => (int) $row->id,
                'id_empleado_registro' => $row->id_empleado_registro !== null ? (int) $row->id_empleado_registro : null,
                'id_recepcion_unidad' => (int) $row->id_recepcion_unidad,
                'id_punto_origen' => $row->id_punto_origen !== null ? (int) $row->id_punto_origen : null,
                'punto_origen_direccion' => $row->punto_origen_direccion !== null ? (string) $row->punto_origen_direccion : null,
                'id_punto_destino' => $row->id_punto_destino !== null ? (int) $row->id_punto_destino : null,
                'punto_destino_direccion' => $row->punto_destino_direccion !== null ? (string) $row->punto_destino_direccion : null,
                'momento' => $row->momento !== null ? (string) $row->momento : null,
                'emisor' => $row->emisor !== null ? (string) $row->emisor : null,
                'id_empresa_emisora' => $row->id_empresa_emisora !== null ? (int) $row->id_empresa_emisora : null,
                'empresa_emisora_razon_social' => $row->empresa_emisora_razon_social !== null ? (string) $row->empresa_emisora_razon_social : null,
                'id_cliente_emisor' => $row->id_cliente_emisor !== null ? (int) $row->id_cliente_emisor : null,
                'cliente_emisor_razon_social' => $row->cliente_emisor_razon_social !== null ? (string) $row->cliente_emisor_razon_social : null,
                'id_proveedor_emisor' => $row->id_proveedor_emisor !== null ? (int) $row->id_proveedor_emisor : null,
                'proveedor_emisor_razon_social' => $row->proveedor_emisor_razon_social !== null ? (string) $row->proveedor_emisor_razon_social : null,
                'id_concesion' => $row->id_concesion !== null ? (int) $row->id_concesion : null,
                'concesion_nombre' => $row->concesion_nombre !== null ? (string) $row->concesion_nombre : null,
                'concesion_codigo_reinfo' => $row->concesion_codigo_reinfo !== null ? (string) $row->concesion_codigo_reinfo : null,
                'con_no_conformidad' => (int) ($row->con_no_conformidad ?? 0) === 1,
                'peso_guia_remision' => (float) ($row->peso_guia_remision ?? 0),
                'peso_vehicular_total' => (float) ($row->peso_vehicular_total ?? 0),
                'motivo_traslado' => $row->motivo_traslado !== null ? (string) $row->motivo_traslado : null,
                'fecha_inicio_traslado' => $row->fecha_inicio_traslado !== null ? (string) $row->fecha_inicio_traslado : null,
                'fecha_emision' => $row->fecha_emision !== null ? (string) $row->fecha_emision : null,
                'fecha_en_planta' => $row->fecha_en_planta !== null ? (string) $row->fecha_en_planta : null,
                'guia_remitente' => $row->guia_remitente !== null ? (string) $row->guia_remitente : '',
                'guia_transportista' => $row->guia_transportista !== null ? (string) $row->guia_transportista : '',
                'sin_guia_transportista' => (int) ($row->sin_guia_transportista ?? 0) === 1,
                'documentos' => $docs,
                'guia_remitente_archivo' => $docs['guia_remitente'] ?? null,
                'guia_transportista_archivo' => $docs['guia_transportista'] ?? null,
                'created_at' => $row->created_at !== null ? (string) $row->created_at : null,
                'estado' => $row->estado !== null ? (string) $row->estado : null,
            ];
        }

        return $porRecepcion;
    }

    /**
     * Sincronizar las filas de la tabla `guia` para una programación no confirmada.
     *
     * Actualiza las guías existentes por `id`, inserta las nuevas y elimina las que ya no vengan.
     *
     * @param  array<int, array<string, mixed>>  $guias
     */
    private static function sync_guias(int $idRecepcion, array $guias, int $idEmpleado): void
    {
        $idsExistentes = DB::table('guia')
            ->where('id_recepcion_unidad', $idRecepcion)
            ->pluck('id')
            ->map(static fn ($v) => (int) $v)
            ->all();

        $idsConservados = [];

        foreach ($guias as $guia) {
            $idGuia = isset($guia['id']) && (int) $guia['id'] > 0 ? (int) $guia['id'] : null;
            $guiaTransportista = trim((string) ($guia['guia_transportista'] ?? ''));

            $payload = [
                'id_recepcion_unidad' => $idRecepcion,
                'id_punto_origen' => $guia['id_punto_origen'] ?? null,
                'id_punto_destino' => $guia['id_punto_destino'] ?? null,
                'momento' => $guia['momento'] ?? 'Entrada',
                'emisor' => $guia['emisor'] ?? 'Proveedor',
                'id_empresa_emisora' => $guia['id_empresa_emisora'] ?? null,
                'id_cliente_emisor' => $guia['id_cliente_emisor'] ?? null,
                'id_proveedor_emisor' => $guia['id_proveedor_emisor'] ?? null,
                'id_concesion' => $guia['id_concesion'] ?? null,
                'peso_guia_remision' => isset($guia['peso_guia_remision']) && $guia['peso_guia_remision'] !== '' ? (float) $guia['peso_guia_remision'] : 0,
                'motivo_traslado' => $guia['motivo_traslado'] ?? MotivoTraslado::VentaSujetaConfirmacion->value,
                'fecha_inicio_traslado' => ! empty($guia['fecha_inicio_traslado']) ? $guia['fecha_inicio_traslado'] : null,
                'fecha_emision' => ! empty($guia['fecha_emision']) ? $guia['fecha_emision'] : null,
                'guia_remitente' => trim((string) ($guia['guia_remitente'] ?? '')) ?: null,
                'guia_transportista' => $guiaTransportista !== '' ? $guiaTransportista : null,
                'sin_guia_transportista' => $guiaTransportista === '' ? 1 : 0,
                'documentos' => ! empty($guia['documentos']) ? json_encode($guia['documentos']) : null,
                'estado' => EstadoBase::Activo->value,
            ];

            if ($idGuia !== null && in_array($idGuia, $idsExistentes, true)) {
                DB::table('guia')->where('id', $idGuia)->update($payload);
                $idsConservados[] = $idGuia;
            } else {
                $payload['id_empleado_registro'] = $idEmpleado;
                $payload['peso_vehicular_total'] = 0;
                $payload['con_no_conformidad'] = 0;
                $payload['created_at'] = now()->toDateTimeString();
                $nuevoId = (int) DB::table('guia')->insertGetId($payload);
                $idsConservados[] = $nuevoId;
            }
        }

        $idsAEliminar = array_values(array_diff($idsExistentes, $idsConservados));
        if (! empty($idsAEliminar)) {
            DB::table('guia')->whereIn('id', $idsAEliminar)->delete();
        }
    }

    /**
     * Obtener puntos de destino de varios clientes en batch.
     *
     * @param  array<int, int>  $idsCliente
     * @return array<int, array<int, array<string, mixed>>>
     */
    private static function get_puntos_destino_por_clientes(array $idsCliente): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $idsCliente))));
        if (empty($ids)) {
            return [];
        }

        $placeholders = [];
        $params = ['eliminado' => EstadoBase::Eliminado->value];
        foreach ($ids as $index => $id) {
            $key = 'id_cli_'.$index;
            $placeholders[] = ':'.$key;
            $params[$key] = $id;
        }

        $rows = DB::select('
            SELECT
                pg.id,
                pg.id_proveedor,
                pg.id_cliente,
                pg.tipo,
                pg.direccion,
                pg.id_departamento,
                dep.nombre AS departamento,
                pg.id_provincia,
                prov.nombre AS provincia,
                pg.id_distrito,
                dist.nombre AS distrito,
                pg.estado
            FROM punto_guia pg
            LEFT JOIN departamento dep ON dep.id = pg.id_departamento
            LEFT JOIN provincia prov ON prov.id = pg.id_provincia
            LEFT JOIN distrito dist ON dist.id = pg.id_distrito
            WHERE pg.id_cliente IN ('.implode(', ', $placeholders).')
              AND (pg.estado IS NULL OR pg.estado != :eliminado)
            ORDER BY pg.id_cliente ASC, (CASE WHEN pg.tipo = "Llegada" THEN 0 ELSE 1 END), pg.direccion ASC
        ', $params);

        $porCliente = [];
        foreach ($rows as $row) {
            $porCliente[(int) $row->id_cliente][] = self::map_punto_guia($row);
        }

        return $porCliente;
    }

    /**
     * Formatear una fila de `punto_guia`.
     *
     * @return array<string, mixed>
     */
    private static function map_punto_guia(object $row): array
    {
        $ubigeo = array_values(array_filter([
            $row->distrito ?? null,
            $row->provincia ?? null,
            $row->departamento ?? null,
        ]));

        return [
            'id' => (int) $row->id,
            'id_proveedor' => $row->id_proveedor !== null ? (int) $row->id_proveedor : null,
            'id_cliente' => $row->id_cliente !== null ? (int) $row->id_cliente : null,
            'tipo' => $row->tipo !== null ? (string) $row->tipo : null,
            'direccion' => $row->direccion !== null ? (string) $row->direccion : '',
            'id_departamento' => $row->id_departamento !== null ? (int) $row->id_departamento : null,
            'departamento' => $row->departamento !== null ? (string) $row->departamento : null,
            'id_provincia' => $row->id_provincia !== null ? (int) $row->id_provincia : null,
            'provincia' => $row->provincia !== null ? (string) $row->provincia : null,
            'id_distrito' => $row->id_distrito !== null ? (int) $row->id_distrito : null,
            'distrito' => $row->distrito !== null ? (string) $row->distrito : null,
            'ubigeo' => implode(' - ', $ubigeo),
            'estado' => $row->estado !== null ? (string) $row->estado : null,
        ];
    }

    /**
     * Normalizar documentos JSON de una guía.
     *
     * @return array<string, mixed>
     */
    private static function normalizar_documentos_guia(mixed $valor): array
    {
        if (is_string($valor)) {
            $valor = json_decode($valor, true);
        }

        if (! is_array($valor)) {
            return [
                'guia_remitente' => null,
                'guia_transportista' => null,
            ];
        }

        return [
            'guia_remitente' => is_array($valor['guia_remitente'] ?? null) ? $valor['guia_remitente'] : null,
            'guia_transportista' => is_array($valor['guia_transportista'] ?? null) ? $valor['guia_transportista'] : null,
            'nota_no_conformidad' => is_array($valor['nota_no_conformidad'] ?? null) ? $valor['nota_no_conformidad'] : null,
        ];
    }

    /**
     * Normalizar evidencias JSON de una recepción.
     *
     * @return array<int, mixed>
     */
    private static function normalizar_evidencias(mixed $valor): array
    {
        if (is_string($valor)) {
            $valor = json_decode($valor, true);
        }

        if (! is_array($valor)) {
            return [];
        }

        return array_values($valor);
    }

    /**
     * Normalizar log_cambios JSON de una recepción.
     *
     * @return array<int, mixed>
     */
    private static function normalizar_log_cambios(mixed $valor): array
    {
        if (is_string($valor)) {
            $valor = json_decode($valor, true);
        }

        if (! is_array($valor)) {
            return [];
        }

        return array_values($valor);
    }

    private static function mismo_valor(mixed $anterior, mixed $nuevo): bool
    {
        if ($anterior === null || $anterior === '') {
            return $nuevo === null || $nuevo === '';
        }
        if ($nuevo === null || $nuevo === '') {
            return false;
        }

        $anteriorTexto = (string) $anterior;
        $nuevoTexto = (string) $nuevo;

        if (
            preg_match('/^\d{4}-\d{2}-\d{2}/', $anteriorTexto) === 1
            && preg_match('/^\d{4}-\d{2}-\d{2}/', $nuevoTexto) === 1
        ) {
            return substr($anteriorTexto, 0, 10) === substr($nuevoTexto, 0, 10);
        }

        return $anteriorTexto === $nuevoTexto;
    }

    private static function valor_legible(mixed $valor): string
    {
        if ($valor === null || $valor === '') {
            return '— (vacío)';
        }

        return (string) $valor;
    }

    /**
     * @param  array<int, mixed>  $ids
     * @return array<int, int>
     */
    private static function normalizar_ids(array $ids): array
    {
        $normalizados = [];
        foreach ($ids as $id) {
            $id = (int) $id;
            if ($id > 0 && ! in_array($id, $normalizados, true)) {
                $normalizados[] = $id;
            }
        }

        return $normalizados;
    }

    /**
     * @param  array<int, array<string, mixed>>  $guias
     */
    private static function resumen_guias(array $guias): string
    {
        if (empty($guias)) {
            return '— (sin guías)';
        }

        $partes = [];
        foreach ($guias as $guia) {
            $remitente = trim((string) ($guia['guia_remitente'] ?? ''));
            $transportista = trim((string) ($guia['guia_transportista'] ?? ''));
            $docs = is_array($guia['documentos'] ?? null) ? $guia['documentos'] : [];
            $archRemitente = $docs['guia_remitente']['nombre_original'] ?? ($guia['guia_remitente_archivo']['nombre_original'] ?? null);
            $archTransportista = $docs['guia_transportista']['nombre_original'] ?? ($guia['guia_transportista_archivo']['nombre_original'] ?? null);
            $emisor = ($guia['emisor'] ?? '') === 'Empresa'
                ? 'E'.(string) ($guia['id_empresa_emisora'] ?? '—')
                : 'P'.(string) ($guia['id_proveedor_emisor'] ?? '—');

            $partes[] = sprintf(
                '%s | Rem: %s (%s) | Trans: %s (%s) | Peso: %s',
                $emisor,
                $remitente !== '' ? $remitente : '—',
                ! empty($archRemitente) ? (string) $archRemitente : 'sin archivo',
                $transportista !== '' ? $transportista : '—',
                ! empty($archTransportista) ? (string) $archTransportista : 'sin archivo',
                (string) ((float) ($guia['peso_guia_remision'] ?? 0)),
            );
        }

        return implode(' || ', $partes);
    }

    /**
     * @param  array<int, array{id_proveedor: int, razon_social: string, ruc: ?string}>  $anteriores
     * @param  array<int, int>  $nuevos
     * @return array<int, array{campo_bd: string, campo: string, valor_anterior: ?string, valor_nuevo: ?string}>
     */
    private static function diff_proveedores(array $anteriores, array $nuevos): array
    {
        $mapaAnterior = [];
        foreach ($anteriores as $proveedor) {
            $mapaAnterior[(int) $proveedor['id_proveedor']] = (string) $proveedor['razon_social'];
        }

        $razones = ! empty($nuevos)
            ? DB::table('proveedor')->whereIn('id', $nuevos)->pluck('razon_social', 'id')->all()
            : [];

        $cambios = [];
        foreach ($nuevos as $idProveedor) {
            if (! isset($mapaAnterior[$idProveedor])) {
                $cambios[] = [
                    'campo_bd' => 'proveedor_recepcion',
                    'campo' => 'Proveedor agregado',
                    'valor_anterior' => null,
                    'valor_nuevo' => isset($razones[$idProveedor]) ? (string) $razones[$idProveedor] : null,
                ];
            }
        }
        foreach ($mapaAnterior as $idProveedor => $razonSocial) {
            if (! in_array($idProveedor, $nuevos, true)) {
                $cambios[] = [
                    'campo_bd' => 'proveedor_recepcion',
                    'campo' => 'Proveedor eliminado',
                    'valor_anterior' => $razonSocial,
                    'valor_nuevo' => null,
                ];
            }
        }

        return $cambios;
    }

    /**
     * @param  array<int, array{id_cliente: int, razon_social: string, ruc: ?string}>  $anteriores
     * @param  array<int, int>  $nuevos
     * @return array<int, array{campo_bd: string, campo: string, valor_anterior: ?string, valor_nuevo: ?string}>
     */
    private static function diff_clientes(array $anteriores, array $nuevos): array
    {
        $mapaAnterior = [];
        foreach ($anteriores as $cliente) {
            $mapaAnterior[(int) $cliente['id_cliente']] = (string) $cliente['razon_social'];
        }

        $razones = ! empty($nuevos)
            ? DB::table('cliente')->whereIn('id', $nuevos)->pluck('razon_social', 'id')->all()
            : [];

        $cambios = [];
        foreach ($nuevos as $idCliente) {
            if (! isset($mapaAnterior[$idCliente])) {
                $cambios[] = [
                    'campo_bd' => 'cliente_recepcion',
                    'campo' => 'Cliente agregado',
                    'valor_anterior' => null,
                    'valor_nuevo' => isset($razones[$idCliente]) ? (string) $razones[$idCliente] : null,
                ];
            }
        }
        foreach ($mapaAnterior as $idCliente => $razonSocial) {
            if (! in_array($idCliente, $nuevos, true)) {
                $cambios[] = [
                    'campo_bd' => 'cliente_recepcion',
                    'campo' => 'Cliente eliminado',
                    'valor_anterior' => $razonSocial,
                    'valor_nuevo' => null,
                ];
            }
        }

        return $cambios;
    }
}
