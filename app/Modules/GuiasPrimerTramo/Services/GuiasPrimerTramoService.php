<?php

namespace App\Modules\GuiasPrimerTramo\Services;

use App\Modules\GuiasPrimerTramo\Data\GuiasPrimerTramoData;
use App\Services\CorreoService;
use App\Shared\Enums\_Generic\EstadoGuiaPrimerTramo;
use App\Shared\Helpers\ArchivoHelper;
use App\Shared\Responses\_Generic\RES_CambiosLog;
use App\Shared\Responses\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class GuiasPrimerTramoService
{
    /**
     * Listar guías filtradas por sucursal.
     */
    public static function get_guias(array $filters): array
    {
        if (empty($filters['id_sucursal'])) {
            return ApiResponse::error('Debe seleccionar una sucursal.');
        }

        $data = GuiasPrimerTramoData::get_guias($filters);

        return ApiResponse::success($data, 'Guías obtenidas correctamente.');
    }

    /**
     * Obtener metadatos para los filtros.
     */
    public static function get_filtros_metadata(int $idSucursal): array
    {
        $data = GuiasPrimerTramoData::get_filtros_metadata($idSucursal);

        return ApiResponse::success($data, 'Metadatos de filtros obtenidos correctamente.');
    }

    /**
     * Obtener una guía por id.
     */
    public static function get_guia_by_id(int $id): array
    {
        $guia = GuiasPrimerTramoData::get_guia_by_id($id);
        if (! $guia) {
            return ApiResponse::error('No se encontró la guía.', ['codigo' => 'NO_ENCONTRADA']);
        }

        return ApiResponse::success($guia, 'Guía obtenida correctamente.');
    }

    /**
     * Unidades con items de mineral pendientes de guía.
     */
    public static function get_unidades_disponibles(?int $idSucursal = null): array
    {
        $data = GuiasPrimerTramoData::get_unidades_disponibles($idSucursal);

        return ApiResponse::success($data, 'Unidades disponibles obtenidas correctamente.');
    }

    /**
     * Proveedores de la carga de una unidad.
     */
    public static function get_proveedores_unidad(int $idUnidad): array
    {
        $data = GuiasPrimerTramoData::get_proveedores_unidad($idUnidad);

        return ApiResponse::success($data, 'Proveedores de la unidad obtenidos correctamente.');
    }

    /**
     * Construye el JSON `documentos` a partir de los archivos subidos y los previos.
     */
    private static function build_documentos(array $archivos, array $previos, bool $sin_guia_transportista): array
    {
        $doc = [
            'guia_remitente' => $previos['guia_remitente'] ?? null,
            'nota_no_conformidad' => $previos['nota_no_conformidad'] ?? null,
            'guia_transportista' => $sin_guia_transportista ? null : ($previos['guia_transportista'] ?? null),
        ];

        if (isset($archivos['guia_remitente']) && $archivos['guia_remitente'] !== null) {
            $saved = ArchivoHelper::guardarArchivos('guias-primer-tramo', [$archivos['guia_remitente']]);
            $doc['guia_remitente'] = $saved[0] ?? null;
        }

        if (! $sin_guia_transportista && isset($archivos['guia_transportista']) && $archivos['guia_transportista'] !== null) {
            $saved = ArchivoHelper::guardarArchivos('guias-primer-tramo', [$archivos['guia_transportista']]);
            $doc['guia_transportista'] = $saved[0] ?? null;
        }

        if (isset($archivos['nota_no_conformidad']) && $archivos['nota_no_conformidad'] !== null) {
            $saved = ArchivoHelper::guardarArchivos('guias-primer-tramo', [$archivos['nota_no_conformidad']]);
            $doc['nota_no_conformidad'] = $saved[0] ?? null;
        }

        return $doc;
    }

    /**
     * Valida duplicados de una guía contra el resto de guías activas en `guia`.
     *
     * @return array{
     *     existe: bool,
     *     existe_combinacion: bool,
     *     existe_remitente: bool,
     *     existe_transportista: bool,
     *     id_guia_combinacion: ?int,
     *     id_guia_remitente: ?int,
     *     id_guia_transportista: ?int,
     *     messages: array<string, string>
     * }|null
     */
    public static function validar_duplicado_guia_activa(
        string $guiaRemitente,
        ?string $guiaTransportista,
        bool $sinGuiaTransportista,
        ?int $idExcluir = null,
    ): ?array {
        $guiaRemitenteTrim = trim($guiaRemitente);
        if ($guiaRemitenteTrim === '') {
            return null;
        }

        $combinacionHit = GuiasPrimerTramoData::buscar_duplicado_combinacion(
            $guiaRemitenteTrim,
            $guiaTransportista,
            $sinGuiaTransportista,
            $idExcluir,
        );

        $remitenteHit = GuiasPrimerTramoData::buscar_duplicado_remitente(
            $guiaRemitenteTrim,
            $idExcluir,
        );

        $transportistaHit = null;
        if (! $sinGuiaTransportista && $guiaTransportista !== null && trim($guiaTransportista) !== '') {
            $transportistaHit = GuiasPrimerTramoData::buscar_duplicado_transportista(
                $guiaTransportista,
                $idExcluir,
            );
        }

        $messages = [];

        if ($combinacionHit) {
            $trans = $sinGuiaTransportista || $guiaTransportista === null || trim($guiaTransportista) === ''
                ? 'sin guía transportista'
                : "guía transportista '{$guiaTransportista}'";
            $messages['combinacion'] = "Ya existe una guía activa con la misma guía remitente '{$guiaRemitenteTrim}' y {$trans}.";
        }

        if ($remitenteHit) {
            $messages['remitente'] = "Ya existe otra guía activa con el mismo número de guía remitente '{$guiaRemitenteTrim}'.";
        }

        if ($transportistaHit) {
            $messages['transportista'] = "Ya existe otra guía activa con el mismo número de guía transportista '{$guiaTransportista}'.";
        }

        return [
            'existe' => count($messages) > 0,
            'existe_combinacion' => $combinacionHit !== null,
            'existe_remitente' => $remitenteHit !== null,
            'existe_transportista' => $transportistaHit !== null,
            'id_guia_combinacion' => $combinacionHit ? (int) $combinacionHit->id : null,
            'id_guia_remitente' => $remitenteHit ? (int) $remitenteHit->id : null,
            'id_guia_transportista' => $transportistaHit ? (int) $transportistaHit->id : null,
            'messages' => $messages,
        ];
    }

    /**
     * Endpoint público de validación de duplicados.
     */
    public static function validar_duplicado(array $params): array
    {
        $guiaRemitente = trim((string) ($params['guia_remitente'] ?? ''));
        $sinGuiaTransportista = ! empty($params['sin_guia_transportista']);
        $guiaTransportista = $sinGuiaTransportista
            ? null
            : (isset($params['guia_transportista']) && $params['guia_transportista'] !== null && trim((string) $params['guia_transportista']) !== ''
                ? trim((string) $params['guia_transportista'])
                : null);
        $idExcluir = isset($params['id_excluir']) && $params['id_excluir'] !== null
            ? (int) $params['id_excluir']
            : null;

        $resultado = self::validar_duplicado_guia_activa(
            $guiaRemitente,
            $guiaTransportista,
            $sinGuiaTransportista,
            $idExcluir,
        );

        $data = $resultado ?? [
            'existe' => false,
            'existe_combinacion' => false,
            'existe_remitente' => false,
            'existe_transportista' => false,
            'id_guia_combinacion' => null,
            'id_guia_remitente' => null,
            'id_guia_transportista' => null,
            'messages' => [],
        ];

        $firstExistingId = $data['id_guia_combinacion']
            ?? $data['id_guia_remitente']
            ?? $data['id_guia_transportista']
            ?? null;
        if ($firstExistingId !== null) {
            $data['guia'] = GuiasPrimerTramoData::get_guia_by_id($firstExistingId);
        }

        return ApiResponse::success(
            $data,
            $data['existe'] ? 'Se detectaron conflictos con guías existentes.' : 'No se encontraron duplicados.'
        );
    }

    /**
     * Normaliza un entero nullable.
     */
    private static function to_nullable_int(mixed $value): ?int
    {
        if ($value === null || $value === '' || ! is_numeric($value)) {
            return null;
        }

        return (int) $value;
    }

    /**
     * Extrae el id_empleado autenticado desde el Request.
     */
    private static function get_auth_empleado_id(?Request $request): ?int
    {
        if (! $request) {
            return null;
        }

        $authUser = $request->attributes->get('auth_user');
        if ($authUser && ! empty($authUser->id_empleado)) {
            return (int) $authUser->id_empleado;
        }

        return null;
    }

    /**
     * Arma los campos de cabecera válidos de la tabla `guia` aplicando defaults seguros.
     *
     * @return array<string, mixed>
     */
    private static function build_guia_payload(array $data, array $documentos, bool $sinGuiaTransportista): array
    {
        $momento = ! empty($data['momento']) ? (string) $data['momento'] : 'Entrada';
        $emisor = ! empty($data['emisor']) ? (string) $data['emisor'] : 'Proveedor';

        $idProveedorEmisor = self::to_nullable_int($data['id_proveedor_emisor'] ?? $data['id_proveedor'] ?? null);
        $idEmpresaEmisora = self::to_nullable_int($data['id_empresa_emisora'] ?? null);
        $idClienteEmisor = self::to_nullable_int($data['id_cliente_emisor'] ?? null);
        $idConcesion = self::to_nullable_int($data['id_concesion'] ?? null);

        if ($emisor === 'Proveedor') {
            $idClienteEmisor = null;
            $idEmpresaEmisora = null;
        } elseif ($emisor === 'Cliente') {
            $idProveedorEmisor = null;
            $idEmpresaEmisora = null;
            $idConcesion = null;
        } elseif ($emisor === 'Empresa') {
            $idProveedorEmisor = null;
            $idClienteEmisor = null;
            $idConcesion = null;
        }

        return [
            'id_recepcion_unidad' => self::to_nullable_int($data['id_recepcion_unidad'] ?? null),
            'id_punto_origen' => self::to_nullable_int($data['id_punto_origen'] ?? null),
            'id_punto_destino' => self::to_nullable_int($data['id_punto_destino'] ?? null),
            'momento' => $momento,
            'emisor' => $emisor,
            'id_empresa_emisora' => $idEmpresaEmisora,
            'id_cliente_emisor' => $idClienteEmisor,
            'id_proveedor_emisor' => $idProveedorEmisor,
            'id_concesion' => $idConcesion,
            'con_no_conformidad' => filter_var($data['con_no_conformidad'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'peso_guia_remision' => isset($data['peso_guia_remision']) && $data['peso_guia_remision'] !== null && $data['peso_guia_remision'] !== ''
                ? round((float) $data['peso_guia_remision'], 6)
                : 0.0,
            'peso_vehicular_total' => isset($data['peso_vehicular_total']) && $data['peso_vehicular_total'] !== null && $data['peso_vehicular_total'] !== ''
                ? round((float) $data['peso_vehicular_total'], 6)
                : 0.0,
            'motivo_traslado' => $data['motivo_traslado'] ?? null,
            'numero_contacto' => isset($data['numero_contacto']) && trim((string) $data['numero_contacto']) !== ''
                ? trim((string) $data['numero_contacto'])
                : null,
            'fecha_inicio_traslado' => $data['fecha_inicio_traslado'] ?? null,
            'fecha_emision' => $data['fecha_emision'] ?? null,
            'fecha_en_planta' => $data['fecha_en_planta'] ?? null,
            'guia_remitente' => $data['guia_remitente'] ?? null,
            'guia_transportista' => $sinGuiaTransportista ? null : ($data['guia_transportista'] ?? null),
            'sin_guia_transportista' => $sinGuiaTransportista,
            'documentos' => json_encode($documentos),
        ];
    }

    /**
     * Valida que los items pertenezcan al proveedor emisor declarado.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array{codigo: string, mensaje: string, idx: int}|null
     */
    public static function validar_proveedor_items(array $items, int $idProveedorDeclarado): ?array
    {
        foreach ($items as $idx => $item) {
            $idLote = self::to_nullable_int($item['id_lote_mineral'] ?? null);
            $idPart = self::to_nullable_int($item['id_particion_lote_mineral'] ?? null);

            if ($idLote !== null) {
                $row = GuiasPrimerTramoData::get_lote_mineral_raw($idLote);
                if (! $row) {
                    continue;
                }
                $proveedorItem = $row->id_proveedor_minero !== null ? (int) $row->id_proveedor_minero : null;
                $correlativo = $row->correlativo ?: "Lote #{$idLote}";

                if ($proveedorItem !== $idProveedorDeclarado) {
                    $proveedorLabel = $proveedorItem !== null
                        ? (GuiasPrimerTramoData::get_proveedor_razon_social($proveedorItem) ?? "ID #{$proveedorItem}")
                        : 'sin proveedor asignado';

                    return [
                        'codigo' => 'PROVEEDOR_ITEM_INCONSISTENTE',
                        'mensaje' => "Item {$idx} ({$correlativo}) pertenece al proveedor '{$proveedorLabel}', no se puede asociar a una guía del proveedor seleccionado.",
                        'idx' => $idx,
                    ];
                }
            }

            if ($idPart !== null) {
                $row = GuiasPrimerTramoData::get_particion_con_proveedor($idPart);
                if (! $row) {
                    continue;
                }
                $proveedorItem = $row->id_proveedor_minero !== null ? (int) $row->id_proveedor_minero : null;
                $correlativo = $row->correlativo ?: "Partición #{$idPart}";

                if ($proveedorItem !== $idProveedorDeclarado) {
                    $proveedorLabel = $proveedorItem !== null
                        ? (GuiasPrimerTramoData::get_proveedor_razon_social($proveedorItem) ?? "ID #{$proveedorItem}")
                        : 'sin proveedor asignado';

                    return [
                        'codigo' => 'PROVEEDOR_ITEM_INCONSISTENTE',
                        'mensaje' => "Item {$idx} ({$correlativo}) pertenece al proveedor '{$proveedorLabel}', no se puede asociar a una guía del proveedor seleccionado.",
                        'idx' => $idx,
                    ];
                }
            }
        }

        return null;
    }

    /**
     * Valida existencia de lotes/particiones de un payload de items.
     */
    public static function validar_existencia_items(array $items, ?int $idGuiaExistente = null): ?string
    {
        foreach ($items as $idx => $lote) {
            if (! is_array($lote)) {
                return "Item en posición {$idx} con formato inválido.";
            }

            $idLote = self::to_nullable_int($lote['id_lote_mineral'] ?? null);
            $idPart = self::to_nullable_int($lote['id_particion_lote_mineral'] ?? null);

            if ($idLote !== null && $idPart !== null) {
                return "Item {$idx}: solo uno de id_lote_mineral o id_particion_lote_mineral, no ambos.";
            }

            if ($idLote === null && $idPart === null) {
                return "Item {$idx}: debe indicar id_lote_mineral o id_particion_lote_mineral.";
            }

            if ($idLote !== null) {
                $yaAsociado = $idGuiaExistente !== null
                    && GuiasPrimerTramoData::existe_lote_en_guia($idGuiaExistente, $idLote, null);
                if (! $yaAsociado && ! GuiasPrimerTramoData::lote_mineral_activo_exists($idLote)) {
                    return "Item {$idx}: id_lote_mineral no existe o fue eliminado.";
                }
            }

            if ($idPart !== null) {
                $yaAsociado = $idGuiaExistente !== null
                    && GuiasPrimerTramoData::existe_lote_en_guia($idGuiaExistente, null, $idPart);
                if (! $yaAsociado && ! GuiasPrimerTramoData::particion_activa_exists($idPart)) {
                    return "Item {$idx}: id_particion_lote_mineral no existe o fue eliminada.";
                }
            }
        }

        return null;
    }

    /**
     * Crear una nueva guía con sus items en `guia` y `lote_guia`.
     */
    public static function crear_guia(array $data, array $items, array $archivos, ?Request $request = null): array
    {
        $sinGuiaTransportista = ! empty($data['sin_guia_transportista']);
        $guiaRemitente = trim((string) ($data['guia_remitente'] ?? ''));
        $guiaTransportista = $sinGuiaTransportista
            ? null
            : (isset($data['guia_transportista']) && $data['guia_transportista'] !== null && trim((string) $data['guia_transportista']) !== ''
                ? trim((string) $data['guia_transportista'])
                : null);

        $resultadoDuplicado = self::validar_duplicado_guia_activa(
            $guiaRemitente,
            $guiaTransportista,
            $sinGuiaTransportista,
        );
        if ($resultadoDuplicado !== null && $resultadoDuplicado['existe']) {
            $msgPrincipal = $resultadoDuplicado['messages']['combinacion']
                ?? $resultadoDuplicado['messages']['remitente']
                ?? $resultadoDuplicado['messages']['transportista']
                ?? 'Ya existe una guía activa con los mismos datos.';

            return ApiResponse::error($msgPrincipal, [
                'codigo' => 'GUIA_DUPLICADA',
                'detalles' => $resultadoDuplicado['messages'],
            ]);
        }

        try {
            $guiaId = DB::transaction(function () use ($data, $items, $archivos, $request, $sinGuiaTransportista) {
                $idEmpleadoRegistro = self::get_auth_empleado_id($request);
                $documentos = self::build_documentos($archivos, [], $sinGuiaTransportista);
                $now = now()->toDateTimeString();

                $payload = self::build_guia_payload($data, $documentos, $sinGuiaTransportista);
                $payload['id_empleado_registro'] = $idEmpleadoRegistro;
                $payload['estado'] = EstadoGuiaPrimerTramo::Activo->value;
                $payload['created_at'] = $now;

                $guiaId = GuiasPrimerTramoData::insert_guia($payload);

                $rows = [];
                foreach ($items as $item) {
                    $rows[] = [
                        'id_guia' => $guiaId,
                        'id_lote_mineral' => self::to_nullable_int($item['id_lote_mineral'] ?? null),
                        'id_particion_lote_mineral' => self::to_nullable_int($item['id_particion_lote_mineral'] ?? null),
                        'peso_inicial' => isset($item['peso_inicial']) && $item['peso_inicial'] !== null
                            ? round((float) $item['peso_inicial'], 6)
                            : 0.0,
                        'peso_final' => isset($item['peso_final']) && $item['peso_final'] !== null
                            ? round((float) $item['peso_final'], 6)
                            : 0.0,
                        'peso_neto' => isset($item['peso_neto']) && $item['peso_neto'] !== null
                            ? round((float) $item['peso_neto'], 6)
                            : 0.0,
                        'created_at' => $now,
                    ];
                }
                if (count($rows) > 0) {
                    GuiasPrimerTramoData::insert_lotes_guia($rows);
                }

                return $guiaId;
            });
        } catch (\Throwable $e) {
            return ApiResponse::error('Error al registrar la guía: '.$e->getMessage());
        }

        $guiaCreada = GuiasPrimerTramoData::get_guia_by_id($guiaId);

        return ApiResponse::success($guiaCreada, 'Guía registrada correctamente.');
    }

    /**
     * Actualizar una guía existente con sus items en `guia` y `lote_guia`.
     * Nota: `guia` no tiene columna `log_cambios`; `lote_guia` sí registra auditoría de pesos.
     */
    public static function actualizar_guia(int $id, array $data, array $items, array $archivos, ?Request $request = null): array
    {
        $guiaPrevio = GuiasPrimerTramoData::get_guia_raw($id);
        if (! $guiaPrevio) {
            return ApiResponse::error('No se encontró la guía.', ['codigo' => 'NO_ENCONTRADA']);
        }

        $sinGuiaTransportista = ! empty($data['sin_guia_transportista']);
        $guiaRemitente = trim((string) ($data['guia_remitente'] ?? ''));
        $guiaTransportista = $sinGuiaTransportista
            ? null
            : (isset($data['guia_transportista']) && $data['guia_transportista'] !== null && trim((string) $data['guia_transportista']) !== ''
                ? trim((string) $data['guia_transportista'])
                : null);

        $resultadoDuplicado = self::validar_duplicado_guia_activa(
            $guiaRemitente,
            $guiaTransportista,
            $sinGuiaTransportista,
            $id,
        );
        if ($resultadoDuplicado !== null && $resultadoDuplicado['existe']) {
            $msgPrincipal = $resultadoDuplicado['messages']['combinacion']
                ?? $resultadoDuplicado['messages']['remitente']
                ?? $resultadoDuplicado['messages']['transportista']
                ?? 'Ya existe una guía activa con los mismos datos.';

            return ApiResponse::error($msgPrincipal, [
                'codigo' => 'GUIA_DUPLICADA',
                'detalles' => $resultadoDuplicado['messages'],
            ]);
        }

        try {
            DB::transaction(function () use ($id, $guiaPrevio, $data, $items, $archivos, $request, $sinGuiaTransportista) {
                $previosDocumentos = isset($guiaPrevio->documentos) ? json_decode($guiaPrevio->documentos, true) ?? [] : [];
                $documentos = self::build_documentos(
                    $archivos,
                    is_array($previosDocumentos) ? $previosDocumentos : [],
                    $sinGuiaTransportista
                );

                $payload = self::build_guia_payload($data, $documentos, $sinGuiaTransportista);
                GuiasPrimerTramoData::update_guia($id, $payload);

                $idEmpleado = self::get_auth_empleado_id($request);
                $now = now()->toDateTimeString();
                $pairsActuales = [];

                foreach ($items as $item) {
                    $idLoteMineral = self::to_nullable_int($item['id_lote_mineral'] ?? null);
                    $idParticion = self::to_nullable_int($item['id_particion_lote_mineral'] ?? null);
                    $pairsActuales[] = ['lote' => $idLoteMineral, 'part' => $idParticion];

                    $pesoInicial = isset($item['peso_inicial']) && $item['peso_inicial'] !== null ? round((float) $item['peso_inicial'], 6) : 0.0;
                    $pesoFinal = isset($item['peso_final']) && $item['peso_final'] !== null ? round((float) $item['peso_final'], 6) : 0.0;
                    $pesoNeto = isset($item['peso_neto']) && $item['peso_neto'] !== null ? round((float) $item['peso_neto'], 6) : 0.0;

                    $existente = GuiasPrimerTramoData::get_lote_guia_existente($id, $idLoteMineral, $idParticion);

                    if (! $existente) {
                        GuiasPrimerTramoData::insert_lotes_guia([[
                            'id_guia' => $id,
                            'id_lote_mineral' => $idLoteMineral,
                            'id_particion_lote_mineral' => $idParticion,
                            'peso_inicial' => $pesoInicial,
                            'peso_final' => $pesoFinal,
                            'peso_neto' => $pesoNeto,
                            'log_cambios' => null,
                            'created_at' => $now,
                        ]]);
                        continue;
                    }

                    $cambiosItem = [];
                    $valAntIni = $existente->peso_inicial !== null ? round((float) $existente->peso_inicial, 6) : 0.0;
                    $valAntFin = $existente->peso_final !== null ? round((float) $existente->peso_final, 6) : 0.0;
                    $valAntNet = $existente->peso_neto !== null ? round((float) $existente->peso_neto, 6) : 0.0;

                    if (abs($valAntIni - $pesoInicial) > 0.01) {
                        $cambiosItem[] = [
                            'campo_bd' => 'peso_inicial',
                            'campo' => 'Peso inicial (guía)',
                            'valor_anterior' => $valAntIni,
                            'valor_nuevo' => $pesoInicial,
                        ];
                    }
                    if (abs($valAntFin - $pesoFinal) > 0.01) {
                        $cambiosItem[] = [
                            'campo_bd' => 'peso_final',
                            'campo' => 'Peso final (guía)',
                            'valor_anterior' => $valAntFin,
                            'valor_nuevo' => $pesoFinal,
                        ];
                    }
                    if (abs($valAntNet - $pesoNeto) > 0.01) {
                        $cambiosItem[] = [
                            'campo_bd' => 'peso_neto',
                            'campo' => 'Peso neto (guía)',
                            'valor_anterior' => $valAntNet,
                            'valor_nuevo' => $pesoNeto,
                        ];
                    }

                    $updateLoteGuia = [
                        'peso_inicial' => $pesoInicial,
                        'peso_final' => $pesoFinal,
                        'peso_neto' => $pesoNeto,
                    ];

                    if (! empty($cambiosItem)) {
                        $logItemActual = isset($existente->log_cambios) ? json_decode($existente->log_cambios, true) ?? [] : [];
                        $nuevoLogItem = RES_CambiosLog::crear($idEmpleado ?? 0, $data['motivo'] ?? null, $cambiosItem);
                        array_unshift($logItemActual, $nuevoLogItem);
                        $updateLoteGuia['log_cambios'] = json_encode($logItemActual);
                    }

                    GuiasPrimerTramoData::update_lote_guia((int) $existente->id, $updateLoteGuia);
                }

                $existentes = GuiasPrimerTramoData::get_lotes_guia_raw($id);
                foreach ($existentes as $ex) {
                    $match = false;
                    foreach ($pairsActuales as $p) {
                        if ($p['part'] !== null) {
                            if ((int) $ex->id_particion_lote_mineral === $p['part']) {
                                $match = true;
                                break;
                            }
                        } elseif ((int) $ex->id_lote_mineral === $p['lote'] && $ex->id_particion_lote_mineral === null) {
                            $match = true;
                            break;
                        }
                    }
                    if (! $match) {
                        GuiasPrimerTramoData::delete_lote_guia((int) $ex->id);
                    }
                }
            });
        } catch (\Throwable $e) {
            return ApiResponse::error('Error al actualizar la guía: '.$e->getMessage());
        }

        $guiaActualizada = GuiasPrimerTramoData::get_guia_by_id($id);

        return ApiResponse::success($guiaActualizada, 'Guía actualizada correctamente.');
    }

    /**
     * Anular una guía (cambiar estado a Anulado).
     */
    public static function anular_guia(int $id, ?Request $request = null): array
    {
        $guia = GuiasPrimerTramoData::get_guia_raw($id);
        if (! $guia) {
            return ApiResponse::error('No se encontró la guía.', ['codigo' => 'NO_ENCONTRADA']);
        }

        try {
            DB::transaction(function () use ($id) {
                GuiasPrimerTramoData::update_guia($id, [
                    'estado' => EstadoGuiaPrimerTramo::Anulado->value,
                ]);
            });
        } catch (\Throwable $e) {
            return ApiResponse::error('Error al anular la guía: '.$e->getMessage());
        }

        $guiaAnulada = GuiasPrimerTramoData::get_guia_by_id($id);

        return ApiResponse::success($guiaAnulada, 'Guía anulada correctamente.');
    }

    /**
     * Enviar por correo la guía firmada y sus tickets de balanza adjuntos.
     * Solo habilitado para guías de Recepción de Mineral con al menos un
     * lote o partición con ticket de balanza.
     *
     * @param  array<string, mixed>  $archivosGuia
     * @param  array<int, \Illuminate\Http\UploadedFile>  $ticketsPdf
     */
    public static function enviar_correo(
        int $id,
        string $correo,
        ?string $mensaje = null,
        array $archivosGuia = [],
        array $ticketsPdf = [],
    ): array {
        $guia = GuiasPrimerTramoData::get_guia_by_id($id);
        if (! $guia) {
            return ApiResponse::error('No se encontró la guía.', ['codigo' => 'NO_ENCONTRADA']);
        }

        if (($guia['recepcion_tipo_ingreso'] ?? null) !== 'Recepción de Mineral') {
            return ApiResponse::error(
                'El envío por correo solo está disponible para guías de Recepción de Mineral.',
                ['codigo' => 'SOLO_RECEPCION_MINERAL'],
            );
        }

        $itemsConTicket = array_values(array_filter(
            $guia['lotes'] ?? [],
            static fn ($l): bool => isset($l->id_ticket_balanza) && $l->id_ticket_balanza !== null,
        ));
        if (count($itemsConTicket) === 0) {
            return ApiResponse::error(
                'La guía no tiene lotes o particiones con ticket de balanza asociado.',
                ['codigo' => 'SIN_TICKETS_BALANZA'],
            );
        }

        // Si el usuario subió o reemplazó archivos de guía desde el modal de correo, persistirlos.
        $hayNuevoRemitente = isset($archivosGuia['guia_remitente']) && $archivosGuia['guia_remitente'] !== null;
        $hayNuevoTransportista = isset($archivosGuia['guia_transportista']) && $archivosGuia['guia_transportista'] !== null;
        if ($hayNuevoRemitente || $hayNuevoTransportista) {
            $docsPrevios = is_array($guia['documentos'] ?? null) ? $guia['documentos'] : [];
            $docsActualizados = self::build_documentos(
                $archivosGuia,
                $docsPrevios,
                (bool) ($guia['sin_guia_transportista'] ?? false),
            );
            GuiasPrimerTramoData::update_guia($id, [
                'documentos' => json_encode($docsActualizados),
            ]);
            $guiaRecargada = GuiasPrimerTramoData::get_guia_by_id($id);
            if ($guiaRecargada !== null) {
                $guia = $guiaRecargada;
            }
        }

        $emisorNombre = match ($guia['emisor'] ?? 'Proveedor') {
            'Empresa' => $guia['empresa_emisora_razon_social'] ?? null,
            'Cliente' => $guia['cliente_razon_social'] ?? null,
            default => $guia['proveedor_razon_social'] ?? null,
        };

        $ticketsResumen = array_map(static fn ($item): array => [
            'correlativo' => $item->correlativo ?? null,
            'ticket_correlativo' => $item->ticket_correlativo ?? null,
            'tipo_item' => $item->tipo_item ?? null,
            'peso_neto' => $item->balanza_peso_neto ?? $item->peso_neto ?? null,
        ], $itemsConTicket);

        $datosGuia = [
            'guia_remitente' => $guia['guia_remitente'] ?? null,
            'guia_transportista' => $guia['guia_transportista'] ?? null,
            'momento' => $guia['momento'] ?? null,
            'motivo_traslado' => $guia['motivo_traslado'] ?? null,
            'fecha_emision' => $guia['fecha_emision'] ?? null,
            'emisor_nombre' => $emisorNombre,
            'mensaje' => $mensaje !== null && trim($mensaje) !== '' ? trim($mensaje) : null,
            'tickets' => $ticketsResumen,
        ];

        $adjuntos = [];
        $documentos = is_array($guia['documentos'] ?? null) ? $guia['documentos'] : [];
        foreach ($documentos as $doc) {
            if (is_array($doc) && (! empty($doc['path_relativo']) || ! empty($doc['path']))) {
                $adjuntos[] = [
                    'path_relativo' => $doc['path_relativo'] ?? null,
                    'path' => $doc['path'] ?? null,
                    'nombre_original' => $doc['nombre_original'] ?? null,
                ];
            }
        }

        foreach ($ticketsPdf as $pdfFile) {
            $realPath = $pdfFile->getRealPath();
            if ($realPath) {
                $adjuntos[] = [
                    'path' => $realPath,
                    'nombre_original' => $pdfFile->getClientOriginalName(),
                ];
            }
        }

        $res = CorreoService::enviar_guia_firmada($correo, $datosGuia, $adjuntos);
        if (($res['success'] ?? false) === true) {
            GuiasPrimerTramoData::marcar_correo_enviado($id);
            $guia = GuiasPrimerTramoData::get_guia_by_id($id) ?? $guia;
            if (is_array($res['data'] ?? null)) {
                $res['data']['guia'] = $guia;
            }
        }

        return $res;
    }
}
