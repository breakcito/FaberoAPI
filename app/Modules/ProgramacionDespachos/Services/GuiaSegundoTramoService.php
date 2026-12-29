<?php

namespace App\Modules\ProgramacionDespachos\Services;

use App\Modules\ProgramacionDespachos\Data\GuiaSegundoTramoData;
use App\Shared\Enums\_Generic\EstadoBase;
use App\Shared\Enums\_Generic\EstadoGuiaPrimerTramo;
use App\Shared\Enums\_Generic\MotivoTraslado;
use App\Shared\Enums\_Generic\TipoRemitente;
use App\Shared\Helpers\ArchivoHelper;
use App\Shared\Responses\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

class GuiaSegundoTramoService
{
    /**
     * Resolver el id_empleado desde el request (inyectado por JwtAuthMiddleware).
     */
    private static function getIdEmpleadoFromRequest(?Request $request): ?int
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
     * Construye el JSON `documentos` a partir de archivos subidos + previos.
     *
     * @param  array{guia_remitente: ?UploadedFile, guia_transportista: ?UploadedFile}  $archivos
     * @param  array<string, mixed>  $previos
     * @return array{guia_remitente: mixed, guia_transportista: mixed}
     */
    private static function build_documentos(array $archivos, array $previos, bool $sinGuiaTransportista): array
    {
        $doc = [
            'guia_remitente' => $previos['guia_remitente'] ?? null,
            'guia_transportista' => $sinGuiaTransportista ? null : ($previos['guia_transportista'] ?? null),
        ];

        if ($archivos['guia_remitente'] !== null) {
            $saved = ArchivoHelper::guardarArchivos('guias', [$archivos['guia_remitente']]);
            $doc['guia_remitente'] = $saved[0] ?? null;
        }

        if (! $sinGuiaTransportista && $archivos['guia_transportista'] !== null) {
            $saved = ArchivoHelper::guardarArchivos('guias', [$archivos['guia_transportista']]);
            $doc['guia_transportista'] = $saved[0] ?? null;
        }

        return $doc;
    }

    /**
     * Resuelve emisor, id_empresa_emisora e id_cliente_emisor para una guía de salida.
     * Por defecto emisor = 'Empresa' con id_empresa_emisora = empresa del despacho.
     *
     * @param  array<string, mixed>  $data
     * @param  array{id_despacho: int, id_empresa: ?int, id_cliente: ?int, id_punto_destino: ?int}  $contexto
     * @return array{emisor: string, id_empresa_emisora: ?int, id_cliente_emisor: ?int}
     */
    private static function resolver_emisor(array $data, array $contexto): array
    {
        $idEmpresaEmisora = null;
        $idClienteEmisor = null;
        $emisor = 'Empresa';

        $idRemitenteRaw = $data['id_remitente'] ?? null;
        $idRemitente = ($idRemitenteRaw !== null && $idRemitenteRaw !== '' && (int) $idRemitenteRaw > 0)
            ? (int) $idRemitenteRaw
            : null;
        $tipoRemitente = isset($data['tipo_remitente']) ? (string) $data['tipo_remitente'] : null;

        if (! empty($data['id_empresa_emisora']) && (int) $data['id_empresa_emisora'] > 0) {
            $idEmpresaEmisora = (int) $data['id_empresa_emisora'];
            $emisor = 'Empresa';
        } elseif (! empty($data['id_cliente_emisor']) && (int) $data['id_cliente_emisor'] > 0) {
            $idClienteEmisor = (int) $data['id_cliente_emisor'];
            $emisor = 'Cliente';
        } elseif ($idRemitente !== null) {
            if ($tipoRemitente === TipoRemitente::PlantaDestino->value || $tipoRemitente === 'CLIENTE') {
                $idClienteEmisor = $idRemitente;
                $emisor = 'Cliente';
            } else {
                $idEmpresaEmisora = $idRemitente;
                $emisor = 'Empresa';
            }
        } else {
            $emisor = 'Empresa';
            $idEmpresaEmisora = ! empty($contexto['id_empresa']) ? (int) $contexto['id_empresa'] : 1;
        }

        return [
            'emisor' => $emisor,
            'id_empresa_emisora' => $idEmpresaEmisora,
            'id_cliente_emisor' => $idClienteEmisor,
        ];
    }

    /**
     * GET /api/programacion-despachos/distribuciones/{id}/guia-segundo-tramo
     *
     * @return array<string, mixed>
     */
    public static function get_guia_by_distribucion(int $idRecepcionUnidad): array
    {
        $guia = GuiaSegundoTramoData::get_by_distribucion($idRecepcionUnidad);

        return ApiResponse::success($guia, $guia === null
            ? 'La unidad de despacho aún no tiene guía de salida.'
            : 'Guía de salida obtenida correctamente.');
    }

    /**
     * POST /api/programacion-despachos/distribuciones/{id}/guia-segundo-tramo
     *
     * @param  array<string, mixed>  $data
     * @param  array{guia_remitente: ?UploadedFile, guia_transportista: ?UploadedFile}  $archivos
     * @return array<string, mixed>
     */
    public static function crear_guia(int $idRecepcionUnidad, array $data, array $archivos, ?Request $request = null): array
    {
        $contexto = GuiaSegundoTramoData::get_contexto_recepcion_unidad($idRecepcionUnidad);
        if ($contexto === null) {
            return ApiResponse::error('La unidad de despacho indicada no existe.');
        }

        $existente = GuiaSegundoTramoData::get_by_distribucion($idRecepcionUnidad);
        if ($existente !== null) {
            return ApiResponse::error(
                'La unidad de despacho ya tiene una guía de salida registrada. Use la opción de editar.'
            );
        }

        try {
            $idGuia = DB::transaction(function () use ($idRecepcionUnidad, $contexto, $data, $archivos, $request): int {
                $sinGuiaTransportista = (bool) ($data['sin_guia_transportista'] ?? false);
                $documentos = self::build_documentos($archivos, [], $sinGuiaTransportista);
                $idEmpleadoRegistro = self::getIdEmpleadoFromRequest($request);
                $emisorData = self::resolver_emisor($data, $contexto);

                $idPuntoDestino = ! empty($data['id_punto_destino'])
                    ? (int) $data['id_punto_destino']
                    : $contexto['id_punto_destino'];

                $guiaRemitente = trim((string) ($data['guia_remitente'] ?? ''));
                $guiaTransportista = trim((string) ($data['guia_transportista'] ?? ''));

                $payload = [
                    'id_empleado_registro' => $idEmpleadoRegistro,
                    'id_recepcion_unidad' => $idRecepcionUnidad,
                    'id_punto_origen' => null,
                    'id_punto_destino' => $idPuntoDestino,
                    'momento' => 'Salida',
                    'emisor' => $emisorData['emisor'],
                    'id_empresa_emisora' => $emisorData['id_empresa_emisora'],
                    'id_cliente_emisor' => $emisorData['id_cliente_emisor'],
                    'id_proveedor_emisor' => null,
                    'id_concesion' => null,
                    'peso_guia_remision' => isset($data['peso_guia_remision']) ? (float) $data['peso_guia_remision'] : 0,
                    'peso_vehicular_total' => isset($data['peso_vehicular_total']) ? (float) $data['peso_vehicular_total'] : 0,
                    'con_no_conformidad' => 0,
                    'motivo_traslado' => ! empty($data['motivo_traslado'])
                        ? (string) $data['motivo_traslado']
                        : MotivoTraslado::VentaSujetaConfirmacion->value,
                    'fecha_inicio_traslado' => $data['fecha_inicio_traslado'] ?? null,
                    'fecha_emision' => $data['fecha_emision'] ?? null,
                    'fecha_en_planta' => $data['fecha_en_planta'] ?? null,
                    'guia_remitente' => $guiaRemitente !== '' ? $guiaRemitente : null,
                    'guia_transportista' => $sinGuiaTransportista || $guiaTransportista === '' ? null : $guiaTransportista,
                    'sin_guia_transportista' => $sinGuiaTransportista ? 1 : 0,
                    'documentos' => json_encode($documentos),
                    'created_at' => now()->toDateTimeString(),
                    'estado' => EstadoBase::Activo->value,
                ];

                return GuiaSegundoTramoData::insertar($payload);
            });
        } catch (\Throwable $e) {
            return ApiResponse::error('Error al registrar la guía de salida: '.$e->getMessage());
        }

        $guiaCreada = GuiaSegundoTramoData::get_by_id($idGuia);

        return ApiResponse::success($guiaCreada, 'Guía de salida registrada correctamente.');
    }

    /**
     * POST /api/programacion-despachos/distribuciones/{id}/guia-segundo-tramo/{idGuia}/update
     *
     * @param  array<string, mixed>  $data
     * @param  array{guia_remitente: ?UploadedFile, guia_transportista: ?UploadedFile}  $archivos
     * @return array<string, mixed>
     */
    public static function actualizar_guia(
        int $idRecepcionUnidad,
        int $idGuia,
        array $data,
        array $archivos,
        ?Request $request = null,
    ): array {
        $guiaPrevio = GuiaSegundoTramoData::get_by_id($idGuia);
        if (! $guiaPrevio) {
            return ApiResponse::error('No se encontró la guía de salida.');
        }
        if ((int) ($guiaPrevio['id_recepcion_unidad'] ?? 0) !== $idRecepcionUnidad) {
            return ApiResponse::error('La guía no pertenece a la unidad de despacho indicada.');
        }
        if (($guiaPrevio['estado'] ?? null) !== EstadoBase::Activo->value) {
            return ApiResponse::error('Solo se pueden editar guías activas.');
        }

        $contexto = GuiaSegundoTramoData::get_contexto_recepcion_unidad($idRecepcionUnidad);
        if ($contexto === null) {
            return ApiResponse::error('La unidad de despacho indicada no existe.');
        }

        try {
            DB::transaction(function () use ($idGuia, $guiaPrevio, $contexto, $data, $archivos): void {
                $sinGuiaTransportista = (bool) ($data['sin_guia_transportista'] ?? false);
                $previosDocumentos = is_array($guiaPrevio['documentos'] ?? null) ? $guiaPrevio['documentos'] : [];
                $documentos = self::build_documentos($archivos, $previosDocumentos, $sinGuiaTransportista);
                $emisorData = self::resolver_emisor($data, $contexto);

                $idPuntoDestino = array_key_exists('id_punto_destino', $data)
                    ? (! empty($data['id_punto_destino']) ? (int) $data['id_punto_destino'] : null)
                    : ($guiaPrevio['id_punto_destino'] ?? $contexto['id_punto_destino']);

                $guiaRemitente = trim((string) ($data['guia_remitente'] ?? ''));
                $guiaTransportista = trim((string) ($data['guia_transportista'] ?? ''));

                $updates = [
                    'id_punto_destino' => $idPuntoDestino,
                    'emisor' => $emisorData['emisor'],
                    'id_empresa_emisora' => $emisorData['id_empresa_emisora'],
                    'id_cliente_emisor' => $emisorData['id_cliente_emisor'],
                    'motivo_traslado' => ! empty($data['motivo_traslado'])
                        ? (string) $data['motivo_traslado']
                        : MotivoTraslado::VentaSujetaConfirmacion->value,
                    'fecha_inicio_traslado' => $data['fecha_inicio_traslado'] ?? null,
                    'fecha_emision' => $data['fecha_emision'] ?? null,
                    'fecha_en_planta' => $data['fecha_en_planta'] ?? null,
                    'guia_remitente' => $guiaRemitente !== '' ? $guiaRemitente : null,
                    'guia_transportista' => $sinGuiaTransportista || $guiaTransportista === '' ? null : $guiaTransportista,
                    'sin_guia_transportista' => $sinGuiaTransportista ? 1 : 0,
                    'documentos' => json_encode($documentos),
                ];

                GuiaSegundoTramoData::update($idGuia, $updates);
            });
        } catch (\Throwable $e) {
            return ApiResponse::error('Error al actualizar la guía de salida: '.$e->getMessage());
        }

        $guiaActualizada = GuiaSegundoTramoData::get_by_id($idGuia);

        return ApiResponse::success($guiaActualizada, 'Guía de salida actualizada correctamente.');
    }

    /**
     * PATCH /api/programacion-despachos/distribuciones/{id}/guia-segundo-tramo/{idGuia}/anular
     *
     * @return array<string, mixed>
     */
    public static function anular_guia(int $idRecepcionUnidad, int $idGuia, ?Request $request = null): array
    {
        try {
            $error = DB::transaction(function () use ($idRecepcionUnidad, $idGuia): ?string {
                $guia = GuiaSegundoTramoData::get_by_id($idGuia);
                if (! $guia) {
                    return 'No se encontró la guía de salida.';
                }
                if ((int) ($guia['id_recepcion_unidad'] ?? 0) !== $idRecepcionUnidad) {
                    return 'La guía no pertenece a la unidad de despacho indicada.';
                }
                if (($guia['estado'] ?? null) !== EstadoBase::Activo->value) {
                    return 'La guía ya se encuentra anulada.';
                }

                GuiaSegundoTramoData::update_estado($idGuia, EstadoGuiaPrimerTramo::Anulado->value);

                return null;
            });

            if ($error !== null) {
                return ApiResponse::error($error);
            }
        } catch (\Throwable $e) {
            return ApiResponse::error('Error al anular la guía de salida: '.$e->getMessage());
        }

        return ApiResponse::success(
            GuiaSegundoTramoData::get_by_id($idGuia),
            'Guía de salida anulada correctamente.',
        );
    }
}
