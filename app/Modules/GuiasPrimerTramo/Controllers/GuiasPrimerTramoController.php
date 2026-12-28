<?php

namespace App\Modules\GuiasPrimerTramo\Controllers;

use App\Modules\GuiasPrimerTramo\Services\GuiasPrimerTramoService;
use App\Shared\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\Rule;

class GuiasPrimerTramoController extends Controller
{
    /**
     * Listar guías filtradas.
     */
    public function get_guias(Request $request): JsonResponse
    {
        $filters = [
            'id_sucursal' => $request->query('id_sucursal'),
            'id_proveedor' => $request->query('id_proveedor') ?? $request->query('id_proveedor_emisor'),
            'momento' => $request->query('momento'),
            'emisor' => $request->query('emisor'),
            'fecha_inicio' => $request->query('fecha_inicio'),
            'fecha_fin' => $request->query('fecha_fin'),
            'guia_remitente' => $request->query('guia_remitente'),
        ];

        return response()->json(GuiasPrimerTramoService::get_guias($filters));
    }

    /**
     * Obtener metadatos para los filtros (proveedores según sucursal).
     */
    public function get_filtros_metadata(Request $request): JsonResponse
    {
        $idSucursal = (int) $request->query('id_sucursal');
        if (! $idSucursal) {
            return response()->json(ApiResponse::error('Debe especificar la sucursal.'), 400);
        }

        return response()->json(GuiasPrimerTramoService::get_filtros_metadata($idSucursal));
    }

    /**
     * Listar las unidades (recepciones de unidad) que todavía tienen items de
     * mineral pendientes de asociar a una guía.
     */
    public function get_unidades_disponibles(Request $request): JsonResponse
    {
        $idSucursal = $request->query('id_sucursal');
        $idSucursal = $idSucursal !== null && $idSucursal !== '' ? (int) $idSucursal : null;

        return response()->json(GuiasPrimerTramoService::get_unidades_disponibles($idSucursal));
    }

    /**
     * Listar los proveedores de la carga de una unidad.
     */
    public function get_proveedores_unidad(Request $request, int $idUnidad): JsonResponse
    {
        return response()->json(GuiasPrimerTramoService::get_proveedores_unidad($idUnidad));
    }

    /**
     * Obtener una guía específica.
     */
    public function get_guia_by_id(Request $request, int $id): JsonResponse
    {
        $resultado = GuiasPrimerTramoService::get_guia_by_id($id);

        return response()->json($resultado, $this->http_status_from_service_result($resultado));
    }

    /**
     * Validar si existe una guía activa con la misma combinación
     * (guia_remitente, guia_transportista / sin_guia_transportista).
     */
    public function validar_duplicado(Request $request): JsonResponse
    {
        $request->validate([
            'id_sucursal' => 'nullable|integer',
            'guia_remitente' => 'required|string|max:20',
            'guia_transportista' => 'nullable|string|max:20',
            'sin_guia_transportista' => 'nullable|boolean',
            'id_excluir' => 'nullable|integer',
        ]);

        $params = [
            'id_sucursal' => $request->input('id_sucursal') !== null ? (int) $request->input('id_sucursal') : null,
            'guia_remitente' => (string) $request->input('guia_remitente'),
            'guia_transportista' => $request->input('guia_transportista'),
            'sin_guia_transportista' => $request->boolean('sin_guia_transportista'),
            'id_excluir' => $request->input('id_excluir'),
        ];

        return response()->json(GuiasPrimerTramoService::validar_duplicado($params));
    }

    /**
     * Enviar guía firmada y sus documentos adjuntos por correo.
     */
    public function enviar_correo(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'correo' => 'required|email',
            'mensaje' => 'nullable|string|max:1000',
            'documento_guia_remitente' => 'nullable|file|max:10240',
            'documento_guia_transportista' => 'nullable|file|max:10240',
            'tickets_pdf' => 'nullable|array',
            'tickets_pdf.*' => 'file|mimes:pdf|max:10240',
        ]);

        $archivosGuia = [
            'guia_remitente' => $request->hasFile('documento_guia_remitente')
                ? $request->file('documento_guia_remitente')
                : null,
            'guia_transportista' => $request->hasFile('documento_guia_transportista')
                ? $request->file('documento_guia_transportista')
                : null,
        ];

        $ticketsPdf = $request->file('tickets_pdf', []);
        if (! is_array($ticketsPdf)) {
            $ticketsPdf = $ticketsPdf ? [$ticketsPdf] : [];
        }

        $resultado = GuiasPrimerTramoService::enviar_correo(
            $id,
            (string) $validated['correo'],
            $validated['mensaje'] ?? null,
            $archivosGuia,
            $ticketsPdf,
        );

        return response()->json($resultado, $this->http_status_from_service_result($resultado));
    }

    /**
     * Determina el status HTTP de la respuesta de un service según códigos semánticos en `errors`.
     *
     * @param  array{success: bool, message?: string, errors?: mixed}  $result
     */
    private function http_status_from_service_result(array $result): int
    {
        if (($result['success'] ?? false) === true) {
            return 200;
        }

        $errors = $result['errors'] ?? null;
        if (is_int($errors) && in_array($errors, [400, 404, 422, 500], true)) {
            return $errors;
        }

        if (is_array($errors) && isset($errors['codigo'])) {
            return match ($errors['codigo']) {
                'NO_ENCONTRADA' => 404,
                'GUIA_DUPLICADA', 'PROVEEDOR_ITEM_INCONSISTENTE', 'SOLO_RECEPCION_MINERAL', 'SIN_TICKETS_BALANZA' => 422,
                default => 200,
            };
        }

        return 200;
    }

    /**
     * Decodifica campos JSON que pueden llegar como string en multipart/form-data.
     */
    private function decode_json_fields(Request $request): void
    {
        foreach (['lotes', 'pesos_oficiales_lotes'] as $field) {
            if (is_string($request->input($field))) {
                $decoded = json_decode($request->input($field), true);
                if (is_array($decoded)) {
                    $request->merge([$field => $decoded]);
                }
            }
        }
    }

    /**
     * Reglas de validación comunes para crear/actualizar `guia`.
     *
     * @return array<string, mixed>
     */
    private function guia_validation_rules(bool $isUpdate = false): array
    {
        $rules = [
            'id_recepcion_unidad' => 'nullable|integer|exists:recepcion_unidad,id',
            'id_punto_origen' => 'nullable|integer|exists:punto_guia,id',
            'id_punto_destino' => 'nullable|integer|exists:punto_guia,id',
            'momento' => ['nullable', 'string', Rule::in(['Entrada', 'Salida'])],
            'emisor' => ['nullable', 'string', Rule::in(['Empresa', 'Proveedor', 'Cliente'])],
            'id_empresa_emisora' => 'nullable|integer|exists:empresa,id',
            'id_cliente_emisor' => 'nullable|integer|exists:cliente,id',
            'id_proveedor_emisor' => 'nullable|integer|exists:proveedor,id',
            'id_proveedor' => 'nullable|integer|exists:proveedor,id',
            'id_concesion' => 'nullable|integer|exists:concesion,id',
            // Campos legacy aceptados sin persistirse en `guia` (vienen de `recepcion_unidad`).
            'id_sucursal' => 'nullable|integer|exists:sucursal,id',
            'id_conductor' => 'nullable|integer|exists:conductor,id',
            'id_vehiculo' => 'nullable|integer|exists:vehiculo,id',
            'id_empresa_transporte' => 'nullable|integer|exists:empresa_transporte,id',
            'id_vehiculo_carreta' => 'nullable|integer|exists:vehiculo,id',
            'motivo_traslado' => 'required|string|max:100',
            'numero_contacto' => 'nullable|string|max:50',
            'fecha_inicio_traslado' => 'nullable|date',
            'fecha_emision' => 'nullable|date',
            'fecha_en_planta' => 'nullable|date',
            'guia_remitente' => 'nullable|string|max:20',
            'guia_transportista' => 'nullable|string|max:20',
            'sin_guia_transportista' => 'nullable|boolean',
            'con_no_conformidad' => 'nullable|boolean',
            'peso_guia_remision' => 'nullable|numeric|min:0',
            'peso_vehicular_total' => 'nullable|numeric|min:0',
            'documento_guia_remitente' => 'nullable|file',
            'documento_guia_transportista' => 'nullable|file',
            'documento_nota_no_conformidad' => 'nullable|file',
            'pesos_oficiales_lotes' => 'nullable|array',
        ];

        if ($isUpdate) {
            $rules['motivo'] = 'nullable|string';
        }

        return $rules;
    }

    /**
     * Extrae el payload normalizado de cabecera y archivos desde el Request.
     *
     * @return array{data: array<string, mixed>, archivos: array<string, mixed>}
     */
    private function extract_guia_input(Request $request, bool $isUpdate = false): array
    {
        $idProveedorEmisor = $request->input('id_proveedor_emisor') ?? $request->input('id_proveedor');

        $data = [
            'id_recepcion_unidad' => $request->input('id_recepcion_unidad'),
            'id_punto_origen' => $request->input('id_punto_origen'),
            'id_punto_destino' => $request->input('id_punto_destino'),
            'momento' => $request->input('momento') ?: 'Entrada',
            'emisor' => $request->input('emisor') ?: 'Proveedor',
            'id_empresa_emisora' => $request->input('id_empresa_emisora'),
            'id_cliente_emisor' => $request->input('id_cliente_emisor'),
            'id_proveedor_emisor' => $idProveedorEmisor,
            'id_proveedor' => $idProveedorEmisor,
            'id_concesion' => $request->input('id_concesion'),
            'motivo_traslado' => $request->input('motivo_traslado'),
            'numero_contacto' => $request->input('numero_contacto'),
            'fecha_inicio_traslado' => $request->input('fecha_inicio_traslado'),
            'fecha_emision' => $request->input('fecha_emision'),
            'fecha_en_planta' => $request->input('fecha_en_planta'),
            'guia_remitente' => $request->input('guia_remitente'),
            'guia_transportista' => $request->input('guia_transportista'),
            'sin_guia_transportista' => $request->boolean('sin_guia_transportista'),
            'con_no_conformidad' => $request->boolean('con_no_conformidad'),
            'peso_guia_remision' => $request->input('peso_guia_remision'),
            'peso_vehicular_total' => $request->input('peso_vehicular_total'),
            'pesos_oficiales_lotes' => $request->input('pesos_oficiales_lotes'),
        ];

        if ($isUpdate) {
            $data['motivo'] = $request->input('motivo');
        }

        $archivos = [
            'guia_remitente' => $request->hasFile('documento_guia_remitente') ? $request->file('documento_guia_remitente') : null,
            'guia_transportista' => $request->hasFile('documento_guia_transportista') ? $request->file('documento_guia_transportista') : null,
            'nota_no_conformidad' => $request->hasFile('documento_nota_no_conformidad') ? $request->file('documento_nota_no_conformidad') : null,
        ];

        return ['data' => $data, 'archivos' => $archivos];
    }

    /**
     * Crea una guía con sus items (lotes o particiones) y documentos.
     */
    public function crear_guia(Request $request): JsonResponse
    {
        $this->decode_json_fields($request);
        $request->validate($this->guia_validation_rules(false));

        $emisor = $request->input('emisor') ?: 'Proveedor';
        $idProveedorEmisor = $request->input('id_proveedor_emisor') ?? $request->input('id_proveedor');
        if ($emisor === 'Proveedor' && empty($idProveedorEmisor)) {
            return response()->json(ApiResponse::error('Debe indicar el proveedor emisor.'), 422);
        }
        if ($emisor === 'Cliente' && empty($request->input('id_cliente_emisor'))) {
            return response()->json(ApiResponse::error('Debe indicar el cliente emisor.'), 422);
        }
        if ($emisor === 'Empresa' && empty($request->input('id_empresa_emisora'))) {
            return response()->json(ApiResponse::error('Debe indicar la empresa emisora.'), 422);
        }

        $lotesRaw = $request->input('lotes');
        $lotes = is_string($lotesRaw) ? json_decode($lotesRaw, true) : $lotesRaw;
        $lotes = is_array($lotes) ? $lotes : [];

        if (count($lotes) > 0) {
            $errorItem = GuiasPrimerTramoService::validar_existencia_items($lotes, null);
            if ($errorItem !== null) {
                return response()->json(ApiResponse::error($errorItem), 422);
            }

            if ($emisor === 'Proveedor' && ! empty($idProveedorEmisor)) {
                $inconsistencia = GuiasPrimerTramoService::validar_proveedor_items($lotes, (int) $idProveedorEmisor);
                if ($inconsistencia !== null) {
                    return response()->json(
                        ApiResponse::error($inconsistencia['mensaje'], ['codigo' => $inconsistencia['codigo']]),
                        422,
                    );
                }
            }
        }

        ['data' => $data, 'archivos' => $archivos] = $this->extract_guia_input($request, false);
        $resultado = GuiasPrimerTramoService::crear_guia($data, $lotes, $archivos, $request);

        return response()->json($resultado, $this->http_status_from_service_result($resultado));
    }

    /**
     * Actualiza una guía con sus items y documentos.
     */
    public function actualizar_guia(Request $request, int $id): JsonResponse
    {
        $this->decode_json_fields($request);
        $request->validate($this->guia_validation_rules(true));

        $emisor = $request->input('emisor') ?: 'Proveedor';
        $idProveedorEmisor = $request->input('id_proveedor_emisor') ?? $request->input('id_proveedor');
        if ($emisor === 'Proveedor' && empty($idProveedorEmisor)) {
            return response()->json(ApiResponse::error('Debe indicar el proveedor emisor.'), 422);
        }
        if ($emisor === 'Cliente' && empty($request->input('id_cliente_emisor'))) {
            return response()->json(ApiResponse::error('Debe indicar el cliente emisor.'), 422);
        }
        if ($emisor === 'Empresa' && empty($request->input('id_empresa_emisora'))) {
            return response()->json(ApiResponse::error('Debe indicar la empresa emisora.'), 422);
        }

        $lotesRaw = $request->input('lotes');
        $lotes = is_string($lotesRaw) ? json_decode($lotesRaw, true) : $lotesRaw;
        $lotes = is_array($lotes) ? $lotes : [];

        if (count($lotes) > 0) {
            $errorItem = GuiasPrimerTramoService::validar_existencia_items($lotes, $id);
            if ($errorItem !== null) {
                return response()->json(ApiResponse::error($errorItem), 422);
            }

            if ($emisor === 'Proveedor' && ! empty($idProveedorEmisor)) {
                $inconsistencia = GuiasPrimerTramoService::validar_proveedor_items($lotes, (int) $idProveedorEmisor);
                if ($inconsistencia !== null) {
                    return response()->json(
                        ApiResponse::error($inconsistencia['mensaje'], ['codigo' => $inconsistencia['codigo']]),
                        422,
                    );
                }
            }
        }

        ['data' => $data, 'archivos' => $archivos] = $this->extract_guia_input($request, true);
        $resultado = GuiasPrimerTramoService::actualizar_guia($id, $data, $lotes, $archivos, $request);

        return response()->json($resultado, $this->http_status_from_service_result($resultado));
    }

    /**
     * Anular una guía (cambiar su estado a Anulado).
     */
    public function anular_guia(Request $request, int $id): JsonResponse
    {
        $resultado = GuiasPrimerTramoService::anular_guia($id, $request);

        return response()->json($resultado, $this->http_status_from_service_result($resultado));
    }
}
