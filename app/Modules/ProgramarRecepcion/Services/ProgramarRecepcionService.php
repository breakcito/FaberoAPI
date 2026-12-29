<?php

namespace App\Modules\ProgramarRecepcion\Services;

use App\Modules\ProgramarRecepcion\Data\ProgramarRecepcionData;
use App\Modules\RecepcionUnidades\Services\RecepcionUnidadesService;
use App\Modules\RecepcionUnidades\Services\UnidadesParaPesarNotifier;
use App\Shared\Enums\_Generic\MotivoTraslado;
use App\Shared\Helpers\ArchivoHelper;
use App\Shared\Responses\ApiResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;

class ProgramarRecepcionService
{
    public static function get_programaciones(array $filtros): array
    {
        $data = ProgramarRecepcionData::get_programaciones($filtros);

        return ApiResponse::success($data, 'Programaciones obtenidas correctamente');
    }

    public static function get_programacion(int $id): array
    {
        $data = ProgramarRecepcionData::get_programacion_full($id);
        if ($data === null) {
            return ApiResponse::error('No se encontró la programación.');
        }

        return ApiResponse::success($data, 'Programación obtenida correctamente');
    }

    public static function get_despachos_activos(): array
    {
        $data = ProgramarRecepcionData::get_despachos_activos();

        return ApiResponse::success($data, 'Despachos activos obtenidos correctamente');
    }

    public static function get_clientes(): array
    {
        $data = ProgramarRecepcionData::get_clientes();

        return ApiResponse::success($data, 'Clientes obtenidos correctamente');
    }

    public static function get_puntos_origen_proveedor(int $idProveedor): array
    {
        $data = ProgramarRecepcionData::get_puntos_origen_proveedor($idProveedor);

        return ApiResponse::success($data, 'Puntos de origen obtenidos correctamente');
    }

    public static function get_puntos_destino_cliente(int $idCliente): array
    {
        $data = ProgramarRecepcionData::get_puntos_destino_cliente($idCliente);

        return ApiResponse::success($data, 'Puntos de destino obtenidos correctamente');
    }

    public static function get_concesiones_proveedor(int $idProveedor): array
    {
        $data = ProgramarRecepcionData::get_concesiones_proveedor($idProveedor);

        return ApiResponse::success($data, 'Concesiones obtenidas correctamente');
    }

    public static function crear_programacion(array $data): array
    {
        $preparado = self::preparar_contrato($data, null);
        if (! $preparado['ok']) {
            return ApiResponse::error($preparado['message']);
        }

        $payload = $preparado['data'];

        $errorUnicidad = self::validar_unicidad_guias($payload['guias'], null);
        if ($errorUnicidad !== null) {
            return ApiResponse::error($errorUnicidad);
        }

        $id = ProgramarRecepcionData::crear_programacion($payload);
        $nueva = ProgramarRecepcionData::get_programacion_by_id($id);

        return ApiResponse::success($nueva, 'Programación registrada correctamente');
    }

    public static function actualizar_programacion(int $id, array $data, int $idEmpleado): array
    {
        $existente = ProgramarRecepcionData::get_programacion_by_id($id);
        if ($existente === null) {
            return ApiResponse::error('No se encontró la programación indicada.');
        }
        if (! empty($existente['id_empleado_recepcion'])) {
            return ApiResponse::error('Esta programación ya fue confirmada y no admite cambios.');
        }

        $preparado = self::preparar_contrato($data, $id, $existente);
        if (! $preparado['ok']) {
            return ApiResponse::error($preparado['message']);
        }

        $payload = $preparado['data'];

        $errorUnicidad = self::validar_unicidad_guias($payload['guias'], $id);
        if ($errorUnicidad !== null) {
            return ApiResponse::error($errorUnicidad);
        }

        $ok = ProgramarRecepcionData::actualizar_programacion($id, $payload, $idEmpleado);
        if (! $ok) {
            return ApiResponse::error('No se pudo actualizar la programación.');
        }

        $actualizada = ProgramarRecepcionData::get_programacion_by_id($id);

        return ApiResponse::success($actualizada, 'Programación actualizada correctamente');
    }

    public static function confirmar_programacion(
        int $id,
        int $idEmpleadoRecepcion,
        array $overrides = [],
        ?string $observacion = null,
        array $archivosEvidencias = [],
        ?array $guias = null,
        array $guiasArchivos = [],
        ?array $proveedores = null,
        ?array $clientes = null,
        ?array $guiasSalida = null,
        array $guiasSalidaArchivos = [],
    ): array {
        $recepcionActual = ProgramarRecepcionData::get_programacion_by_id($id);
        if (! $recepcionActual) {
            return ApiResponse::error('No se encontró la programación indicada.');
        }

        // Respetar lo ya definido en la programación: solo permitir completar lo que llegó vacío.
        if (array_key_exists('tipo_ingreso', $overrides) && ! empty($recepcionActual['tipo_ingreso'])) {
            unset($overrides['tipo_ingreso']);
        }

        if ($proveedores !== null && ! empty($proveedores) && empty($recepcionActual['proveedores'])) {
            $resProv = RecepcionUnidadesService::set_proveedores($id, $proveedores, $idEmpleadoRecepcion);
            if (! ($resProv['success'] ?? false)) {
                return $resProv;
            }
        }

        if ($clientes !== null && ! empty($clientes) && empty($recepcionActual['clientes'])) {
            $resCli = RecepcionUnidadesService::set_clientes($id, $clientes, $idEmpleadoRecepcion);
            if (! ($resCli['success'] ?? false)) {
                return $resCli;
            }
        }

        if ($guias !== null) {
            $resGuias = RecepcionUnidadesService::set_guias(
                $id,
                $guias,
                $idEmpleadoRecepcion,
                $guiasArchivos,
            );
            if (! ($resGuias['success'] ?? false)) {
                return $resGuias;
            }
        }

        if ($guiasSalida !== null) {
            $resGuiasSalida = RecepcionUnidadesService::set_guias_salida(
                $id,
                $guiasSalida,
                $idEmpleadoRecepcion,
                $guiasSalidaArchivos,
            );
            if (! ($resGuiasSalida['success'] ?? false)) {
                return $resGuiasSalida;
            }
        }

        $ok = ProgramarRecepcionData::confirmar_programacion(
            $id,
            $idEmpleadoRecepcion,
            $overrides,
            $observacion,
            $archivosEvidencias,
        );

        if (! $ok) {
            try {
                $recepcion = ProgramarRecepcionData::get_programacion_by_id($id);

                if (! $recepcion) {
                    return ApiResponse::error('No se encontró la programación indicada.');
                }

                if (! ($recepcion['es_programacion'] ?? false)) {
                    return ApiResponse::error('El registro indicado no es una programación de unidad.');
                }

                if (! empty($recepcion['id_empleado_recepcion'])) {
                    return ApiResponse::error('Esta programación ya fue confirmada.');
                }
            } catch (\Throwable $e) {
                Log::warning('No se pudo diagnosticar el error de confirmación de la programación {id}: {msg}', [
                    'id' => $id,
                    'msg' => $e->getMessage(),
                ]);
            }

            return ApiResponse::error('No se pudo confirmar la programación.');
        }

        $actualizada = ProgramarRecepcionData::get_programacion_full($id);
        UnidadesParaPesarNotifier::notificar($id);

        return ApiResponse::success($actualizada, 'Programación confirmada correctamente');
    }

    public static function actualizar_observacion_evidencias(
        int $id,
        ?string $observacion,
        ?string $observacionSalida,
        array $evidenciasExistentes,
        array $archivosNuevos,
        int $idEmpleado,
        ?string $motivo = null,
    ): array {
        $existe = ProgramarRecepcionData::get_programacion_by_id($id);
        if (! $existe) {
            return ApiResponse::error('No se encontró la recepción a editar.');
        }

        $cambios = ProgramarRecepcionData::actualizar_observacion_evidencias(
            $id,
            $observacion,
            $observacionSalida,
            $evidenciasExistentes,
            $archivosNuevos,
            $idEmpleado,
            $motivo ?: 'Edición de observación de la recepción de unidad',
        );

        $actualizada = ProgramarRecepcionData::get_programacion_full($id);

        $msg = $cambios > 0
            ? "Recepción actualizada ({$cambios} cambio(s) registrado(s))."
            : 'Sin cambios para guardar.';

        return ApiResponse::success($actualizada, $msg);
    }

    /**
     * Construir el contrato normalizado de proveedores, clientes, despacho y guías.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>|null  $existente
     * @return array{ok: bool, data?: array<string, mixed>, message?: string, code?: int}
     */
    private static function preparar_contrato(array $data, ?int $excluirId, ?array $existente = null): array
    {
        $tipoIngreso = isset($data['tipo_ingreso']) && $data['tipo_ingreso'] !== ''
            ? (string) $data['tipo_ingreso']
            : null;

        $proveedoresCrudos = $data['proveedores'] ?? [];
        $clientesCrudos = $data['clientes'] ?? [];
        $guiasCrudas = is_array($data['guias'] ?? null) ? array_values($data['guias']) : [];
        $archivosPorIndice = is_array($data['guias_archivos'] ?? null) ? $data['guias_archivos'] : [];

        $data['tipo_ingreso'] = $tipoIngreso;
        $data['proveedores'] = [];
        $data['clientes'] = [];
        $data['guias'] = [];
        $data['id_despacho'] = $tipoIngreso === ProgramarRecepcionData::TIPO_DESPACHO_MINERAL
            ? (! empty($data['id_despacho']) ? (int) $data['id_despacho'] : null)
            : null;

        if ($tipoIngreso === ProgramarRecepcionData::TIPO_RECEPCION_MINERAL) {
            $proveedores = self::normalizar_ids($proveedoresCrudos);
            $data['proveedores'] = $proveedores;
            $proveedoresConGuia = [];

            foreach ($guiasCrudas as $indice => $entrada) {
                if (! is_array($entrada)) {
                    continue;
                }

                $archivos = is_array($archivosPorIndice[$indice] ?? null) ? $archivosPorIndice[$indice] : [];
                $documentos = self::resolver_documentos_guia($entrada, $archivos);

                if (($entrada['momento'] ?? '') === 'Salida') {
                    $guiaSalida = self::armar_guia_despacho($entrada, 1, $documentos);
                    if (self::guia_tiene_datos($guiaSalida)) {
                        $data['guias'][] = $guiaSalida;
                    }

                    continue;
                }

                $idProveedor = (int) ($entrada['id_proveedor_emisor'] ?? $entrada['id_proveedor'] ?? 0);
                if ($idProveedor <= 0) {
                    continue;
                }
                if (! empty($proveedores) && ! in_array($idProveedor, $proveedores, true)) {
                    continue;
                }

                $guiaRow = self::armar_guia_entrada($entrada, $idProveedor, $documentos);
                $data['guias'][] = $guiaRow;
                $proveedoresConGuia[$idProveedor] = true;
            }

            // Garantizar una fila en `guia` por cada proveedor seleccionado aunque no se llenen datos todavía.
            foreach ($proveedores as $idProveedor) {
                if (! isset($proveedoresConGuia[$idProveedor])) {
                    $data['guias'][] = self::armar_guia_entrada([], $idProveedor, self::resolver_documentos_guia([], []));
                }
            }
        } elseif ($tipoIngreso === ProgramarRecepcionData::TIPO_OTROS_SERVICIOS) {
            $clientes = self::normalizar_ids($clientesCrudos);
            $data['clientes'] = $clientes;
            $clientesConGuia = [];

            foreach ($guiasCrudas as $indice => $entrada) {
                if (! is_array($entrada)) {
                    continue;
                }

                $archivos = is_array($archivosPorIndice[$indice] ?? null) ? $archivosPorIndice[$indice] : [];
                $documentos = self::resolver_documentos_guia($entrada, $archivos);

                if (($entrada['momento'] ?? '') === 'Salida') {
                    $guiaSalida = self::armar_guia_despacho($entrada, 1, $documentos);
                    if (self::guia_tiene_datos($guiaSalida)) {
                        $data['guias'][] = $guiaSalida;
                    }

                    continue;
                }

                $idCliente = (int) ($entrada['id_cliente_emisor'] ?? $entrada['id_cliente'] ?? 0);
                if ($idCliente <= 0) {
                    continue;
                }
                if (! empty($clientes) && ! in_array($idCliente, $clientes, true)) {
                    continue;
                }

                $data['guias'][] = self::armar_guia_entrada_cliente($entrada, $idCliente, $documentos);
                $clientesConGuia[$idCliente] = true;
            }

            // Garantizar una fila en `guia` por cada cliente seleccionado aunque no se llenen datos todavía.
            foreach ($clientes as $idCliente) {
                if (! isset($clientesConGuia[$idCliente])) {
                    $data['guias'][] = self::armar_guia_entrada_cliente([], $idCliente, self::resolver_documentos_guia([], []));
                }
            }
        } elseif ($tipoIngreso === ProgramarRecepcionData::TIPO_DESPACHO_MINERAL) {
            $idDespacho = $data['id_despacho'];
            if (! $idDespacho) {
                return [
                    'ok' => false,
                    'message' => 'Debe seleccionar el despacho asociado.',
                    'code' => 422,
                ];
            }

            $despacho = ProgramarRecepcionData::get_despacho_by_id($idDespacho);
            if (! $despacho) {
                return [
                    'ok' => false,
                    'message' => 'El despacho seleccionado no existe.',
                    'code' => 404,
                ];
            }

            $cambioDespacho = $excluirId === null || (int) ($existente['id_despacho'] ?? 0) !== $idDespacho;
            if ($cambioDespacho && ((int) ($despacho->es_anulado ?? 0) === 1 || (int) ($despacho->esta_finalizado ?? 0) === 1)) {
                return [
                    'ok' => false,
                    'message' => 'El despacho seleccionado ya está anulado o finalizado.',
                    'code' => 409,
                ];
            }

            if (! empty($despacho->id_cliente)) {
                $data['clientes'] = [(int) $despacho->id_cliente];
            }

            $idEmpresaEmisora = ! empty($despacho->id_empresa) ? (int) $despacho->id_empresa : 1;
            $tieneGuiaSalida = false;

            foreach ($guiasCrudas as $indice => $entrada) {
                if (! is_array($entrada)) {
                    continue;
                }

                $archivos = is_array($archivosPorIndice[$indice] ?? null) ? $archivosPorIndice[$indice] : [];
                $documentos = self::resolver_documentos_guia($entrada, $archivos);

                if (($entrada['momento'] ?? '') === 'Entrada') {
                    $guiaEntrada = self::armar_guia_entrada_empresa($entrada, $idEmpresaEmisora, $documentos);
                    if (self::guia_tiene_datos($guiaEntrada)) {
                        $data['guias'][] = $guiaEntrada;
                    }

                    continue;
                }

                $data['guias'][] = self::armar_guia_despacho($entrada, $idEmpresaEmisora, $documentos);
                $tieneGuiaSalida = true;
            }

            // Garantizar al menos 1 registro de guía de salida para el despacho.
            if (! $tieneGuiaSalida) {
                $data['guias'][] = self::armar_guia_despacho(
                    ['id_punto_destino' => $despacho->id_punto_destino ?? null],
                    $idEmpresaEmisora,
                    self::resolver_documentos_guia([], [])
                );
            }
        } else {
            // Sin tipo_ingreso definido: guardar cualquier guía de entrada/salida con datos asignada a Empresa (id = 1).
            foreach ($guiasCrudas as $indice => $entrada) {
                if (! is_array($entrada)) {
                    continue;
                }

                $archivos = is_array($archivosPorIndice[$indice] ?? null) ? $archivosPorIndice[$indice] : [];
                $documentos = self::resolver_documentos_guia($entrada, $archivos);
                $esSalida = ($entrada['momento'] ?? '') === 'Salida';
                $guiaRow = $esSalida
                    ? self::armar_guia_despacho($entrada, 1, $documentos)
                    : self::armar_guia_entrada_empresa($entrada, 1, $documentos);

                if (self::guia_tiene_datos($guiaRow)) {
                    $data['guias'][] = $guiaRow;
                }
            }
        }

        unset($data['guias_archivos']);

        return ['ok' => true, 'data' => $data];
    }

    /**
     * @param  array<string, mixed>  $entrada
     * @param  array<string, mixed>  $documentos
     * @return array<string, mixed>
     */
    private static function armar_guia_entrada(array $entrada, int $idProveedor, array $documentos): array
    {
        $guiaRemitente = strtoupper(trim((string) ($entrada['guia_remitente'] ?? '')));
        $guiaTransportista = strtoupper(trim((string) ($entrada['guia_transportista'] ?? '')));

        return [
            'id' => ! empty($entrada['id']) ? (int) $entrada['id'] : null,
            'momento' => 'Entrada',
            'emisor' => 'Proveedor',
            'id_empresa_emisora' => null,
            'id_cliente_emisor' => null,
            'id_proveedor_emisor' => $idProveedor,
            'id_punto_origen' => ! empty($entrada['id_punto_origen']) ? (int) $entrada['id_punto_origen'] : null,
            'id_punto_destino' => null,
            'id_concesion' => ! empty($entrada['id_concesion']) ? (int) $entrada['id_concesion'] : null,
            'peso_guia_remision' => isset($entrada['peso_guia_remision']) && $entrada['peso_guia_remision'] !== '' ? (float) $entrada['peso_guia_remision'] : 0,
            'motivo_traslado' => MotivoTraslado::VentaSujetaConfirmacion->value,
            'fecha_emision' => ! empty($entrada['fecha_emision']) ? substr((string) $entrada['fecha_emision'], 0, 10) : null,
            'fecha_inicio_traslado' => ! empty($entrada['fecha_inicio_traslado']) ? substr((string) $entrada['fecha_inicio_traslado'], 0, 10) : null,
            'guia_remitente' => $guiaRemitente,
            'guia_transportista' => $guiaTransportista,
            'documentos' => $documentos,
        ];
    }

    /**
     * @param  array<string, mixed>  $entrada
     * @param  array<string, mixed>  $documentos
     * @return array<string, mixed>
     */
    private static function armar_guia_entrada_cliente(array $entrada, int $idCliente, array $documentos): array
    {
        $guiaRemitente = strtoupper(trim((string) ($entrada['guia_remitente'] ?? '')));
        $guiaTransportista = strtoupper(trim((string) ($entrada['guia_transportista'] ?? '')));

        return [
            'id' => ! empty($entrada['id']) ? (int) $entrada['id'] : null,
            'momento' => 'Entrada',
            'emisor' => 'Cliente',
            'id_empresa_emisora' => null,
            'id_cliente_emisor' => $idCliente,
            'id_proveedor_emisor' => null,
            'id_punto_origen' => ! empty($entrada['id_punto_origen']) ? (int) $entrada['id_punto_origen'] : null,
            'id_punto_destino' => null,
            'id_concesion' => null,
            'peso_guia_remision' => isset($entrada['peso_guia_remision']) && $entrada['peso_guia_remision'] !== '' ? (float) $entrada['peso_guia_remision'] : 0,
            'motivo_traslado' => MotivoTraslado::VentaSujetaConfirmacion->value,
            'fecha_emision' => ! empty($entrada['fecha_emision']) ? substr((string) $entrada['fecha_emision'], 0, 10) : null,
            'fecha_inicio_traslado' => ! empty($entrada['fecha_inicio_traslado']) ? substr((string) $entrada['fecha_inicio_traslado'], 0, 10) : null,
            'guia_remitente' => $guiaRemitente,
            'guia_transportista' => $guiaTransportista,
            'documentos' => $documentos,
        ];
    }

    /**
     * @param  array<string, mixed>  $entrada
     * @param  array<string, mixed>  $documentos
     * @return array<string, mixed>
     */
    private static function armar_guia_entrada_empresa(array $entrada, int $idEmpresaEmisora, array $documentos): array
    {
        $guiaRemitente = strtoupper(trim((string) ($entrada['guia_remitente'] ?? '')));
        $guiaTransportista = strtoupper(trim((string) ($entrada['guia_transportista'] ?? '')));

        return [
            'id' => ! empty($entrada['id']) ? (int) $entrada['id'] : null,
            'momento' => 'Entrada',
            'emisor' => 'Empresa',
            'id_empresa_emisora' => $idEmpresaEmisora,
            'id_cliente_emisor' => null,
            'id_proveedor_emisor' => null,
            'id_punto_origen' => null,
            'id_punto_destino' => null,
            'id_concesion' => null,
            'peso_guia_remision' => isset($entrada['peso_guia_remision']) && $entrada['peso_guia_remision'] !== '' ? (float) $entrada['peso_guia_remision'] : 0,
            'motivo_traslado' => MotivoTraslado::VentaSujetaConfirmacion->value,
            'fecha_emision' => ! empty($entrada['fecha_emision']) ? substr((string) $entrada['fecha_emision'], 0, 10) : null,
            'fecha_inicio_traslado' => ! empty($entrada['fecha_inicio_traslado']) ? substr((string) $entrada['fecha_inicio_traslado'], 0, 10) : null,
            'guia_remitente' => $guiaRemitente,
            'guia_transportista' => $guiaTransportista,
            'documentos' => $documentos,
        ];
    }

    /**
     * @param  array<string, mixed>  $entrada
     * @param  array<string, mixed>  $documentos
     * @return array<string, mixed>
     */
    private static function armar_guia_despacho(array $entrada, int $idEmpresaEmisora, array $documentos): array
    {
        $guiaRemitente = strtoupper(trim((string) ($entrada['guia_remitente'] ?? '')));
        $guiaTransportista = strtoupper(trim((string) ($entrada['guia_transportista'] ?? '')));

        return [
            'id' => ! empty($entrada['id']) ? (int) $entrada['id'] : null,
            'momento' => 'Salida',
            'emisor' => 'Empresa',
            'id_empresa_emisora' => $idEmpresaEmisora,
            'id_cliente_emisor' => null,
            'id_proveedor_emisor' => null,
            'id_punto_origen' => null,
            'id_punto_destino' => ! empty($entrada['id_punto_destino']) ? (int) $entrada['id_punto_destino'] : null,
            'id_concesion' => null,
            'peso_guia_remision' => isset($entrada['peso_guia_remision']) && $entrada['peso_guia_remision'] !== '' ? (float) $entrada['peso_guia_remision'] : 0,
            'motivo_traslado' => MotivoTraslado::VentaSujetaConfirmacion->value,
            'fecha_emision' => ! empty($entrada['fecha_emision']) ? substr((string) $entrada['fecha_emision'], 0, 10) : null,
            'fecha_inicio_traslado' => ! empty($entrada['fecha_inicio_traslado']) ? substr((string) $entrada['fecha_inicio_traslado'], 0, 10) : null,
            'guia_remitente' => $guiaRemitente,
            'guia_transportista' => $guiaTransportista,
            'documentos' => $documentos,
        ];
    }

    /**
     * @param  array<string, mixed>  $entrada
     * @param  array<string, mixed>  $archivos
     * @return array<string, mixed>
     */
    private static function resolver_documentos_guia(array $entrada, array $archivos): array
    {
        $docsEntrada = is_array($entrada['documentos'] ?? null) ? $entrada['documentos'] : [];

        $remitenteExistente = $entrada['guia_remitente_archivo'] ?? ($docsEntrada['guia_remitente'] ?? null);
        $transportistaExistente = $entrada['guia_transportista_archivo'] ?? ($docsEntrada['guia_transportista'] ?? null);

        $remitente = self::resolver_archivo($remitenteExistente, $archivos['guia_remitente'] ?? null);
        $transportista = self::resolver_archivo($transportistaExistente, $archivos['guia_transportista'] ?? null);

        return array_filter([
            'guia_remitente' => is_array($remitente) ? $remitente : null,
            'guia_transportista' => is_array($transportista) ? $transportista : null,
        ], static fn ($v) => $v !== null);
    }

    private static function resolver_archivo(mixed $existente, mixed $nuevo): mixed
    {
        if ($nuevo instanceof UploadedFile && $nuevo->isValid()) {
            $subidos = ArchivoHelper::guardarArchivos('guias', [$nuevo]);

            return $subidos[0] ?? null;
        }

        return is_array($existente) ? $existente : null;
    }

    /**
     * Verificar si una fila de guía contiene al menos un dato real antes de persistirla.
     *
     * @param  array<string, mixed>  $guia
     */
    private static function guia_tiene_datos(array $guia): bool
    {
        return ($guia['guia_remitente'] ?? '') !== ''
            || ($guia['guia_transportista'] ?? '') !== ''
            || ! empty($guia['id_punto_origen'])
            || ! empty($guia['id_punto_destino'])
            || ! empty($guia['id_concesion'])
            || (float) ($guia['peso_guia_remision'] ?? 0) > 0
            || ! empty($guia['fecha_emision'])
            || ! empty($guia['fecha_inicio_traslado'])
            || ! empty($guia['documentos']);
    }

    /**
     * @param  array<int, array<string, mixed>>  $guias
     */
    private static function validar_unicidad_guias(array $guias, ?int $excluirId): ?string
    {
        foreach ($guias as $guia) {
            $err = ProgramarRecepcionData::validar_unicidad_guia(
                (string) ($guia['emisor'] ?? 'Proveedor'),
                ! empty($guia['id_proveedor_emisor']) ? (int) $guia['id_proveedor_emisor'] : null,
                ! empty($guia['id_empresa_emisora']) ? (int) $guia['id_empresa_emisora'] : null,
                $guia['guia_remitente'] ?? null,
                $guia['guia_transportista'] ?? null,
                $excluirId,
            );

            if ($err !== null) {
                return $err;
            }
        }

        return null;
    }

    /**
     * @param  array<int, mixed>  $ids
     * @return array<int, int>
     */
    private static function normalizar_ids(array $ids): array
    {
        $out = [];
        foreach ($ids as $id) {
            $id = (int) $id;
            if ($id > 0 && ! in_array($id, $out, true)) {
                $out[] = $id;
            }
        }

        return $out;
    }
}
