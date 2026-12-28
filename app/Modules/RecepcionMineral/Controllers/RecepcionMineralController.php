<?php

namespace App\Modules\RecepcionMineral\Controllers;

use App\Modules\RecepcionMineral\Services\RecepcionMineralService;
use App\Services\CorreoService;
use App\Shared\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\Rule;

class RecepcionMineralController extends Controller
{
    /**
     * Obtener listado de recepciones filtradas por sucursal
     */
    public function get_recepciones_mineral(Request $request): JsonResponse
    {
        $filters = [
            'id_sucursal' => $request->query('id_sucursal'),
            'estado_pesaje' => $request->query('estado_pesaje'),
            'fecha_inicio' => $request->query('fecha_inicio'),
            'fecha_fin' => $request->query('fecha_fin'),
        ];

        return response()->json(RecepcionMineralService::get_recepciones_mineral($filters));
    }

    /**
     * Iniciar el proceso de pesaje
     */
    public function iniciar_pesaje(Request $request, int $id): JsonResponse
    {
        return response()->json(RecepcionMineralService::iniciar_pesaje($id));
    }

    /**
     * Validar y actualizar un campo específico paso a paso
     */
    public function validar_campo(Request $request, int $id): JsonResponse
    {
        $request->validate([
            'field' => 'required|string|in:tipo_ingreso,condicion_ingreso,placa,empresa_transporte,tipo_vehiculo,id_vehiculo_carreta,conductor,fecha_hora_ingreso',
            'value' => 'nullable',
        ]);

        $field = $request->input('field');
        $value = $request->input('value');

        return response()->json(RecepcionMineralService::validar_campo($id, $field, $value));
    }

    /**
     * Crear un lote vacío asociado a una recepción de unidad.
     * Si `particionar=true`, crea además una partición A atómicamente.
     */
    public function crear_lote(Request $request, int $id): JsonResponse
    {
        $authUser = $request->attributes->get('auth_user');
        if (! $authUser || empty($authUser->id_empleado)) {
            return response()->json(ApiResponse::error('No se pudo determinar el empleado logueado.'), 401);
        }

        $request->validate([
            'id_empresa' => ['required', 'integer', 'exists:empresa,id'],
            'particionar' => 'nullable|boolean',
            'correlativo' => 'nullable|string|max:20',
            'numero_correlativo' => 'nullable|integer|min:1',
            'id_proveedor_minero' => 'nullable|integer|exists:proveedor,id',
            'id_cliente' => 'nullable|integer|exists:cliente,id',
            'id_punto_origen' => 'nullable|integer|exists:punto_guia,id',
            'numero_contacto' => 'nullable|string|max:50',
            'guia_remitente' => 'nullable|string|max:100',
            'guia_transportista' => 'nullable|string|max:100',
            'observaciones' => 'nullable|string',
        ]);

        $idEmpresa = (int) $request->input('id_empresa');
        $particionar = $request->boolean('particionar');
        $correlativoManual = $request->input('correlativo');
        $numeroCorrelativoManual = $request->input('numero_correlativo');
        $extras = [
            'id_proveedor_minero' => $request->input('id_proveedor_minero'),
            'id_cliente' => $request->input('id_cliente'),
            'id_punto_origen' => $request->input('id_punto_origen'),
            'numero_contacto' => $request->input('numero_contacto'),
            'guia_remitente' => $request->input('guia_remitente'),
            'guia_transportista' => $request->input('guia_transportista'),
            'observaciones' => $request->input('observaciones'),
        ];

        return response()->json(RecepcionMineralService::crear_lote(
            $id,
            (int) $authUser->id_empleado,
            $idEmpresa,
            $particionar,
            $correlativoManual,
            $numeroCorrelativoManual !== null ? (int) $numeroCorrelativoManual : null,
            $extras,
        ));
    }

    /**
     * Previsualiza el correlativo que se generará para el próximo lote.
     *
     * Permite mostrarlo en el modal "Nuevo Lote" y que el usuario pueda
     * ajustarlo antes de crear el registro.
     */
    public function preview_correlativo_lote(Request $request): JsonResponse
    {
        $request->validate([
            'id_empresa' => 'required|integer|exists:empresa,id',
            'tipo_ingreso' => 'nullable|string',
        ]);

        $result = RecepcionMineralService::preview_correlativo_lote(
            (int) $request->input('id_empresa'),
            (string) ($request->input('tipo_ingreso') ?: 'Recepción de Mineral')
        );

        return response()->json($result);
    }

    /**
     * Eliminar un lote por su ID
     */
    public function eliminar_lote(Request $request, int $loteId): JsonResponse
    {
        return response()->json(RecepcionMineralService::eliminar_lote($loteId));
    }

    /**
     * Registrar peso inicial del lote
     */
    public function registrar_peso_inicial(Request $request, int $loteId): JsonResponse
    {
        $authUser = $request->attributes->get('auth_user');
        $idEmpleado = $authUser && ! empty($authUser->id_empleado) ? (int) $authUser->id_empleado : null;

        $request->validate([
            'id_proveedor_minero' => 'nullable|integer|exists:proveedor,id',
            'id_cliente' => 'nullable|integer|exists:cliente,id',
            'id_punto_origen' => 'nullable|integer|exists:punto_guia,id',
            'numero_contacto' => 'nullable|string|max:50',
            'tipo_producto' => 'nullable|string|max:100',
            'tipo_mineral' => 'nullable|string|max:100',
            'peso_inicial' => 'required|numeric|gt:0',
            'observaciones' => 'nullable|string',
            'observacion_peso_inicial' => 'nullable|string',
            'guia_remitente' => 'nullable|string|max:100',
            'guia_transportista' => 'nullable|string|max:100',
            'evidencias' => 'nullable|array',
            'evidencias.*' => 'file',
        ]);

        $data = [
            'id_proveedor_minero' => $request->input('id_proveedor_minero'),
            'id_cliente' => $request->input('id_cliente'),
            'numero_contacto' => $request->input('numero_contacto'),
            'tipo_producto' => $request->input('tipo_producto'),
            'tipo_mineral' => $request->input('tipo_mineral'),
            'peso_inicial' => $request->input('peso_inicial'),
            'observaciones' => $request->input('observaciones', $request->input('observacion_peso_inicial')),
            'observacion_peso_inicial' => $request->input('observacion_peso_inicial'),
            'guia_remitente' => $request->input('guia_remitente'),
            'guia_transportista' => $request->input('guia_transportista'),
        ];
        if ($request->exists('id_punto_origen')) {
            $data['id_punto_origen'] = $request->input('id_punto_origen');
        }

        $archivos = [];
        if ($request->hasFile('evidencias')) {
            $archivos = $request->file('evidencias');
            if (! is_array($archivos)) {
                $archivos = [$archivos];
            }
        }

        return response()->json(RecepcionMineralService::registrar_peso_inicial($loteId, $data, $archivos, $idEmpleado));
    }

    /**
     * Registrar peso final del lote
     */
    public function registrar_peso_final(Request $request, int $loteId): JsonResponse
    {
        $authUser = $request->attributes->get('auth_user');
        $idEmpleado = $authUser && ! empty($authUser->id_empleado) ? (int) $authUser->id_empleado : null;

        $request->validate([
            'peso_final' => 'required|numeric|gt:0',
            'observaciones' => 'nullable|string',
            'observacion_peso_final' => 'nullable|string',
            'evidencias' => 'nullable|array',
            'evidencias.*' => 'file',
            'evidencias_existentes' => 'nullable|string',
            'id_proveedor_minero' => 'nullable|integer|exists:proveedor,id',
            'id_cliente' => 'nullable|integer|exists:cliente,id',
            'id_punto_origen' => 'nullable|integer|exists:punto_guia,id',
            'numero_contacto' => 'nullable|string|max:50',
            'tipo_producto' => 'nullable|string|max:100',
            'tipo_mineral' => 'nullable|string|max:100',
            'peso_inicial' => 'nullable|numeric|gt:0',
            'observacion_peso_inicial' => 'nullable|string',
            'guia_remitente' => 'nullable|string|max:100',
            'guia_transportista' => 'nullable|string|max:100',
            'id_vehiculo' => 'nullable|integer|exists:vehiculo,id',
            'id_empresa_transporte' => 'nullable|integer|exists:empresa_transporte,id',
            'id_tipo_vehiculo' => 'nullable|integer|exists:tipo_vehiculo,id',
            'id_conductor' => 'nullable|integer|exists:conductor,id',
        ]);

        $data = [
            'peso_final' => $request->input('peso_final'),
            'observaciones' => $request->input('observaciones', $request->input('observacion_peso_final')),
            'observacion_peso_final' => $request->input('observacion_peso_final'),
            'evidencias_existentes' => $request->input('evidencias_existentes'),
            'id_proveedor_minero' => $request->input('id_proveedor_minero'),
            'id_cliente' => $request->input('id_cliente'),
            'numero_contacto' => $request->input('numero_contacto'),
            'tipo_producto' => $request->input('tipo_producto'),
            'tipo_mineral' => $request->input('tipo_mineral'),
            'peso_inicial' => $request->input('peso_inicial'),
            'observacion_peso_inicial' => $request->input('observacion_peso_inicial'),
            'guia_remitente' => $request->input('guia_remitente'),
            'guia_transportista' => $request->input('guia_transportista'),
            'id_vehiculo' => $request->input('id_vehiculo'),
            'id_empresa_transporte' => $request->input('id_empresa_transporte'),
            'id_tipo_vehiculo' => $request->input('id_tipo_vehiculo'),
            'id_conductor' => $request->input('id_conductor'),
        ];
        if ($request->exists('id_punto_origen')) {
            $data['id_punto_origen'] = $request->input('id_punto_origen');
        }

        $archivos = [];
        if ($request->hasFile('evidencias')) {
            $archivos = $request->file('evidencias');
            if (! is_array($archivos)) {
                $archivos = [$archivos];
            }
        }

        return response()->json(RecepcionMineralService::registrar_peso_final($loteId, $data, $archivos, $idEmpleado));
    }

    /**
     * Cerrar el proceso de balanza
     */
    public function cerrar_proceso(Request $request, int $id): JsonResponse
    {
        $authUser = $request->attributes->get('auth_user');
        $idEmpleado = $authUser && ! empty($authUser->id_empleado) ? (int) $authUser->id_empleado : null;

        return response()->json(RecepcionMineralService::cerrar_proceso($id, $idEmpleado));
    }

    /**
     * Obtener el resumen de balanza filtrado
     */
    public function get_resumen_balanza(Request $request): JsonResponse
    {
        $filters = [
            'id_sucursal' => $request->query('id_sucursal'),
            'fecha_inicio' => $request->query('fecha_inicio'),
            'fecha_fin' => $request->query('fecha_fin'),
            'tipo_ingreso' => $request->query('tipo_ingreso'),
            'placa' => $request->query('placa'),
            'lote_correlativo' => $request->query('lote_correlativo'),
            'id_empresa_transporte' => $request->query('id_empresa_transporte'),
        ];

        return response()->json(RecepcionMineralService::get_resumen_balanza($filters));
    }

    /**
     * Guardar el archivo (ej. PDF del ticket) en evidencias.peso_inicial o evidencias.peso_final de un lote.
     */
    public function guardar_evidencia_peso_lote(Request $request, int $loteId): JsonResponse
    {
        $request->validate([
            'etapa' => ['required', Rule::in(['peso_inicial', 'peso_final'])],
            'archivo' => 'required|file',
        ]);

        $archivo = $request->file('archivo');
        $result = RecepcionMineralService::guardar_evidencia_peso_lote(
            $loteId,
            (string) $request->input('etapa'),
            $archivo,
        );
        $status = ($result['success'] ?? false) ? 200 : 422;

        return response()->json($result, $status);
    }

    /**
     * Guardar el archivo (ej. PDF del ticket) en evidencias.peso_inicial o evidencias.peso_final de una partición.
     */
    public function guardar_evidencia_peso_particion(Request $request, int $idParticion): JsonResponse
    {
        $request->validate([
            'etapa' => ['required', Rule::in(['peso_inicial', 'peso_final'])],
            'archivo' => 'required|file',
        ]);

        $archivo = $request->file('archivo');
        $result = RecepcionMineralService::guardar_evidencia_peso_particion(
            $idParticion,
            (string) $request->input('etapa'),
            $archivo,
        );
        $status = ($result['success'] ?? false) ? 200 : 422;

        return response()->json($result, $status);
    }

    /**
     * Eliminar el archivo en evidencias.peso_inicial o evidencias.peso_final de un lote.
     */
    public function eliminar_evidencia_peso_lote(Request $request, int $loteId): JsonResponse
    {
        $request->validate([
            'etapa' => ['required', Rule::in(['peso_inicial', 'peso_final'])],
        ]);

        $result = RecepcionMineralService::eliminar_evidencia_peso_lote(
            $loteId,
            (string) $request->input('etapa'),
        );
        $status = ($result['success'] ?? false) ? 200 : 422;

        return response()->json($result, $status);
    }

    /**
     * Eliminar el archivo en evidencias.peso_inicial o evidencias.peso_final de una partición.
     */
    public function eliminar_evidencia_peso_particion(Request $request, int $idParticion): JsonResponse
    {
        $request->validate([
            'etapa' => ['required', Rule::in(['peso_inicial', 'peso_final'])],
        ]);

        $result = RecepcionMineralService::eliminar_evidencia_peso_particion(
            $idParticion,
            (string) $request->input('etapa'),
        );
        $status = ($result['success'] ?? false) ? 200 : 422;

        return response()->json($result, $status);
    }

    /**
     * Actualizar información de cabecera/guías de un lote desde el modal de Balanza.
     */
    public function actualizar_informacion_lote(Request $request, int $loteId): JsonResponse
    {
        $authUser = $request->attributes->get('auth_user');
        $idEmpleado = $authUser && ! empty($authUser->id_empleado) ? (int) $authUser->id_empleado : null;

        $request->validate([
            'id_proveedor_minero' => 'nullable|integer|exists:proveedor,id',
            'id_cliente' => 'nullable|integer|exists:cliente,id',
            'id_punto_origen' => 'nullable|integer|exists:punto_guia,id',
            'numero_contacto' => 'nullable|string|max:50',
            'guia_remitente' => 'nullable|string|max:100',
            'guia_transportista' => 'nullable|string|max:100',
            'observaciones' => 'nullable|string',
        ]);

        $data = [];
        foreach (['id_proveedor_minero', 'id_cliente', 'id_punto_origen', 'numero_contacto', 'guia_remitente', 'guia_transportista', 'observaciones'] as $campo) {
            if ($request->exists($campo)) {
                $data[$campo] = $request->input($campo);
            }
        }

        $result = RecepcionMineralService::actualizar_informacion_lote($loteId, $data, $idEmpleado);
        $status = ($result['success'] ?? false) ? 200 : 422;

        return response()->json($result, $status);
    }

    /**
     * Actualizar toda la información de un lote de mineral (para Resumen de Balanza)
     */
    public function actualizar_lote(Request $request, int $loteId): JsonResponse
    {
        $authUser = $request->attributes->get('auth_user');
        $idEmpleado = $authUser ? (int) $authUser->id_empleado : null;

        $request->validate([
            'id_proveedor_minero' => 'nullable|integer|exists:proveedor,id',
            'id_punto_origen' => 'nullable|integer|exists:punto_guia,id',
            'numero_contacto' => 'nullable|string|max:50',
            'tipo_producto' => 'required|string|max:100',
            'tipo_mineral' => 'required|string|max:100',
            'peso_inicial' => 'nullable|numeric|min:0.01',
            'observacion_peso_inicial' => 'nullable|string',
            'peso_final' => 'nullable|numeric|min:0.01',
            'observacion_peso_final' => 'nullable|string',
            'evidencias' => 'nullable|array',
            'evidencias.*' => 'file',
            'evidencias_existentes' => 'nullable|string',
            'id_vehiculo' => 'nullable|integer|exists:vehiculo,id',
            'id_empresa_transporte' => 'nullable|integer|exists:empresa_transporte,id',
            'id_conductor' => 'nullable|integer|exists:conductor,id',
            'motivo' => 'nullable|string',
        ]);

        $data = [
            'id_proveedor_minero' => $request->input('id_proveedor_minero'),
            'numero_contacto' => $request->input('numero_contacto'),
            'tipo_producto' => $request->input('tipo_producto'),
            'tipo_mineral' => $request->input('tipo_mineral'),
            'peso_inicial' => $request->input('peso_inicial'),
            'observacion_peso_inicial' => $request->input('observacion_peso_inicial'),
            'peso_final' => $request->input('peso_final'),
            'observacion_peso_final' => $request->input('observacion_peso_final'),
            'id_vehiculo' => $request->input('id_vehiculo'),
            'id_empresa_transporte' => $request->input('id_empresa_transporte'),
            'id_conductor' => $request->input('id_conductor'),
            'motivo' => $request->input('motivo'),
        ];
        if ($request->exists('evidencias_existentes')) {
            $data['evidencias_existentes'] = $request->input('evidencias_existentes');
        }
        if ($request->exists('id_punto_origen')) {
            $data['id_punto_origen'] = $request->input('id_punto_origen');
        }

        $archivos = [];
        if ($request->hasFile('evidencias')) {
            $archivos = $request->file('evidencias');
            if (! is_array($archivos)) {
                $archivos = [$archivos];
            }
        }

        return response()->json(RecepcionMineralService::actualizar_lote($loteId, $data, $archivos, $idEmpleado));
    }

    /**
     * Obtener los filtros para el resumen de balanza
     */
    public function get_resumen_filtros(Request $request): JsonResponse
    {
        $idSucursal = (int) $request->query('id_sucursal');
        if (! $idSucursal) {
            return response()->json(ApiResponse::error('Debe especificar la sucursal.'), 400);
        }

        return response()->json(RecepcionMineralService::get_resumen_filtros($idSucursal));
    }

    /**
     * Obtener datos para la impresión del Ticket de Balanza PDF
     */
    public function get_ticket_balanza(int $loteId): JsonResponse
    {
        return response()->json(RecepcionMineralService::get_ticket_balanza($loteId));
    }

    /**
     * Obtener datos para la impresión del Ticket de Balanza PDF a partir de un
     * id de distribucion_detalle (filas del Bloque B del Resumen de Balanza).
     */
    public function get_ticket_balanza_by_distribucion_detalle(int $idDistribucionDetalle): JsonResponse
    {
        return response()->json(RecepcionMineralService::get_ticket_balanza_by_distribucion_detalle($idDistribucionDetalle));
    }

    /**
     * Listar los lotes padre particionados desde Balanza con particiones activas en una sucursal.
     */
    public function get_lotes_padre_particionados(Request $request): JsonResponse
    {
        $idSucursal = (int) $request->query('id_sucursal');
        if (! $idSucursal) {
            return response()->json(ApiResponse::error('Debe especificar la sucursal.'), 400);
        }

        return response()->json(RecepcionMineralService::get_lotes_padre_particionados($idSucursal));
    }

    /**
     * Crear una partición adicional para un lote padre (drag a otra unidad).
     */
    public function crear_particion(Request $request, int $idLote): JsonResponse
    {
        $authUser = $request->attributes->get('auth_user');
        if (! $authUser || empty($authUser->id_empleado)) {
            return response()->json(ApiResponse::error('No se pudo determinar el empleado logueado.'), 401);
        }

        $request->validate([
            'id_recepcion_unidad' => 'required|integer|exists:recepcion_unidad,id',
        ]);

        return response()->json(RecepcionMineralService::crear_particion(
            $idLote,
            (int) $request->input('id_recepcion_unidad'),
            (int) $authUser->id_empleado,
        ));
    }

    /**
     * Listar las particiones activas de un lote.
     */
    public function listar_particiones(int $idLote): JsonResponse
    {
        return response()->json(RecepcionMineralService::listar_particiones($idLote));
    }

    /**
     * Detalle de una partición.
     */
    public function get_particion(int $idParticion): JsonResponse
    {
        return response()->json(RecepcionMineralService::get_particion($idParticion));
    }

    /**
     * Eliminar (físicamente) una partición. La fila se borra de la tabla
     * `particion_lote_mineral`, junto con sus archivos adjuntos. Antes del
     * borrado se genera un log de cambios en `lote_mineral.log_cambios`.
     */
    public function eliminar_particion(Request $request, int $idParticion): JsonResponse
    {
        $authUser = $request->attributes->get('auth_user');
        $idEmpleado = $authUser ? (int) $authUser->id_empleado : null;

        return response()->json(RecepcionMineralService::eliminar_particion($idParticion, $idEmpleado));
    }

    /**
     * Actualizar campos no-peso del lote padre desde una partición (cascada).
     */
    public function actualizar_campos_no_peso(Request $request, int $idParticion): JsonResponse
    {
        $authUser = $request->attributes->get('auth_user');
        $idEmpleado = $authUser ? (int) $authUser->id_empleado : null;

        $request->validate([
            'id_proveedor_minero' => 'nullable|integer|exists:proveedor,id',
            'id_cliente' => 'nullable|integer|exists:cliente,id',
            'id_punto_origen' => 'nullable|integer|exists:punto_guia,id',
            'numero_contacto' => 'nullable|string|max:50',
            'tipo_producto' => 'nullable|string|max:100',
            'tipo_mineral' => 'nullable|string|max:100',
            'guia_remitente' => 'nullable|string|max:100',
            'guia_transportista' => 'nullable|string|max:100',
            'observaciones' => 'nullable|string',
        ]);

        $data = [];
        foreach (['id_proveedor_minero', 'id_cliente', 'numero_contacto', 'tipo_producto', 'tipo_mineral', 'guia_remitente', 'guia_transportista', 'observaciones'] as $campo) {
            if ($request->exists($campo)) {
                $data[$campo] = $request->input($campo);
            }
        }
        if ($request->exists('id_punto_origen')) {
            $data['id_punto_origen'] = $request->input('id_punto_origen');
        }

        return response()->json(RecepcionMineralService::actualizar_campos_no_peso(
            $idParticion,
            $data,
            $idEmpleado,
        ));
    }

    /**
     * Editar una partición: pesos y evidencias propias + campos no-peso del
     * lote padre (cascada). Las fechas de pesaje no se modifican.
     */
    public function actualizar_particion(Request $request, int $idParticion): JsonResponse
    {
        $authUser = $request->attributes->get('auth_user');
        $idEmpleado = $authUser ? (int) $authUser->id_empleado : null;

        $request->validate([
            'peso_inicial' => 'nullable|numeric|min:0.01',
            'peso_final' => 'nullable|numeric|min:0.01',
            'evidencias' => 'nullable|array',
            'evidencias.*' => 'file',
            'evidencias_existentes' => 'nullable',
            'id_proveedor_minero' => 'nullable|integer|exists:proveedor,id',
            'id_punto_origen' => 'nullable|integer|exists:punto_guia,id',
            'numero_contacto' => 'nullable|string|max:50',
            'tipo_producto' => 'nullable|string|max:100',
            'tipo_mineral' => 'nullable|string|max:100',
            'motivo' => 'nullable|string',
        ]);

        $data = [
            'peso_inicial' => $request->input('peso_inicial'),
            'peso_final' => $request->input('peso_final'),
            'id_proveedor_minero' => $request->input('id_proveedor_minero'),
            'numero_contacto' => $request->input('numero_contacto'),
            'tipo_producto' => $request->input('tipo_producto'),
            'tipo_mineral' => $request->input('tipo_mineral'),
            'motivo' => $request->input('motivo'),
        ];
        if ($request->exists('evidencias_existentes')) {
            $data['evidencias_existentes'] = $request->input('evidencias_existentes');
        }
        if ($request->exists('id_punto_origen')) {
            $data['id_punto_origen'] = $request->input('id_punto_origen');
        }

        $archivos = [];
        if ($request->hasFile('evidencias')) {
            $archivos = $request->file('evidencias');
            if (! is_array($archivos)) {
                $archivos = [$archivos];
            }
        }

        return response()->json(RecepcionMineralService::actualizar_particion(
            $idParticion,
            $data,
            $archivos,
            $idEmpleado,
        ));
    }

    /**
     * Registrar peso inicial de una partición (crea ticket si no tiene).
     */
    public function registrar_peso_inicial_particion(Request $request, int $idParticion): JsonResponse
    {
        $authUser = $request->attributes->get('auth_user');
        $idEmpleado = $authUser && ! empty($authUser->id_empleado) ? (int) $authUser->id_empleado : null;

        $request->validate([
            'peso_inicial' => 'required|numeric|gt:0',
            'observaciones' => 'nullable|string',
            'observacion_peso_inicial' => 'nullable|string',
            'evidencias' => 'nullable|array',
            'evidencias.*' => 'file',
            'evidencias_existentes' => 'nullable',
            'id_proveedor_minero' => 'nullable|integer|exists:proveedor,id',
            'id_cliente' => 'nullable|integer|exists:cliente,id',
            'id_punto_origen' => 'nullable|integer|exists:punto_guia,id',
            'numero_contacto' => 'nullable|string|max:50',
            'tipo_producto' => 'nullable|string|max:100',
            'tipo_mineral' => 'nullable|string|max:100',
            'guia_remitente' => 'nullable|string|max:100',
            'guia_transportista' => 'nullable|string|max:100',
        ]);

        $pesoInicial = (float) $request->input('peso_inicial');
        if ($pesoInicial <= 0) {
            return response()->json(ApiResponse::error('El peso inicial debe ser mayor a cero.', 422), 422);
        }

        $data = [
            'peso_inicial' => $pesoInicial,
            'observaciones' => $request->input('observaciones', $request->input('observacion_peso_inicial')),
            'observacion_peso_inicial' => $request->input('observacion_peso_inicial'),
            'evidencias_existentes' => $request->input('evidencias_existentes'),
            'id_proveedor_minero' => $request->input('id_proveedor_minero'),
            'id_cliente' => $request->input('id_cliente'),
            'numero_contacto' => $request->input('numero_contacto'),
            'tipo_producto' => $request->input('tipo_producto'),
            'tipo_mineral' => $request->input('tipo_mineral'),
            'guia_remitente' => $request->input('guia_remitente'),
            'guia_transportista' => $request->input('guia_transportista'),
        ];
        if ($request->exists('id_punto_origen')) {
            $data['id_punto_origen'] = $request->input('id_punto_origen');
        }

        $archivos = [];
        if ($request->hasFile('evidencias')) {
            $archivos = $request->file('evidencias');
            if (! is_array($archivos)) {
                $archivos = [$archivos];
            }
        }

        return response()->json(RecepcionMineralService::registrar_peso_inicial_particion(
            $idParticion,
            $data,
            $archivos,
            $idEmpleado,
        ));
    }

    /**
     * Registrar peso final de una partición.
     */
    public function registrar_peso_final_particion(Request $request, int $idParticion): JsonResponse
    {
        $authUser = $request->attributes->get('auth_user');
        $idEmpleado = $authUser && ! empty($authUser->id_empleado) ? (int) $authUser->id_empleado : null;

        $request->validate([
            'peso_final' => 'required|numeric|gt:0',
            'observaciones' => 'nullable|string',
            'observacion_peso_final' => 'nullable|string',
            'evidencias' => 'nullable|array',
            'evidencias.*' => 'file',
            'evidencias_existentes' => 'nullable',
            'id_proveedor_minero' => 'nullable|integer|exists:proveedor,id',
            'id_cliente' => 'nullable|integer|exists:cliente,id',
            'id_punto_origen' => 'nullable|integer|exists:punto_guia,id',
            'numero_contacto' => 'nullable|string|max:50',
            'tipo_producto' => 'nullable|string|max:100',
            'tipo_mineral' => 'nullable|string|max:100',
            'guia_remitente' => 'nullable|string|max:100',
            'guia_transportista' => 'nullable|string|max:100',
        ]);

        $pesoFinal = (float) $request->input('peso_final');
        if ($pesoFinal <= 0) {
            return response()->json(ApiResponse::error('El peso final debe ser mayor a cero.', 422), 422);
        }

        $data = [
            'peso_final' => $pesoFinal,
            'observaciones' => $request->input('observaciones', $request->input('observacion_peso_final')),
            'observacion_peso_final' => $request->input('observacion_peso_final'),
            'evidencias_existentes' => $request->input('evidencias_existentes'),
            'id_proveedor_minero' => $request->input('id_proveedor_minero'),
            'id_cliente' => $request->input('id_cliente'),
            'numero_contacto' => $request->input('numero_contacto'),
            'tipo_producto' => $request->input('tipo_producto'),
            'tipo_mineral' => $request->input('tipo_mineral'),
            'guia_remitente' => $request->input('guia_remitente'),
            'guia_transportista' => $request->input('guia_transportista'),
        ];
        if ($request->exists('id_punto_origen')) {
            $data['id_punto_origen'] = $request->input('id_punto_origen');
        }

        $archivos = [];
        if ($request->hasFile('evidencias')) {
            $archivos = $request->file('evidencias');
            if (! is_array($archivos)) {
                $archivos = [$archivos];
            }
        }

        return response()->json(RecepcionMineralService::registrar_peso_final_particion(
            $idParticion,
            $data,
            $archivos,
            $idEmpleado,
        ));
    }

    /**
     * Finalizar el lote padre particionado desde Balanza.
     */
    public function finalizar_particion_lote(Request $request, int $idLote): JsonResponse
    {
        $authUser = $request->attributes->get('auth_user');
        if (! $authUser || empty($authUser->id_empleado)) {
            return response()->json(ApiResponse::error('No se pudo determinar el empleado logueado.'), 401);
        }

        return response()->json(RecepcionMineralService::finalizar_particion_lote(
            $idLote,
            (int) $authUser->id_empleado,
        ));
    }

    /**
     * Metadatos del ticket de balanza de una partición para impresión PDF.
     */
    public function get_ticket_balanza_particion(int $idParticion): JsonResponse
    {
        return response()->json(RecepcionMineralService::get_ticket_balanza_particion($idParticion));
    }

    /**
     * Enviar resumen/ticket de balanza por correo electrónico (opcional con PDF adjunto).
     */
    public function enviar_ticket_correo(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'correo' => 'required|email|max:255',
            'ticket' => 'nullable|string|max:100',
            'lote' => 'nullable|string|max:100',
            'proveedor' => 'nullable|string|max:255',
            'placa' => 'nullable|string|max:50',
            'peso_inicial' => 'nullable|numeric',
            'peso_final' => 'nullable|numeric',
            'peso_neto' => 'nullable|numeric',
            'fecha' => 'nullable|string|max:50',
            'mensaje' => 'nullable|string|max:1000',
            'pdf' => 'nullable|file|mimes:pdf|max:10240',
        ]);

        $pdfPath = null;
        $pdfName = null;
        if ($request->hasFile('pdf')) {
            $file = $request->file('pdf');
            $pdfPath = $file->getRealPath() ?: null;
            $pdfName = $file->getClientOriginalName();
        }

        $resultado = CorreoService::enviar_ticket_balanza(
            (string) $validated['correo'],
            [
                'ticket' => $validated['ticket'] ?? null,
                'lote' => $validated['lote'] ?? null,
                'proveedor' => $validated['proveedor'] ?? null,
                'placa' => $validated['placa'] ?? null,
                'peso_inicial' => $validated['peso_inicial'] ?? null,
                'peso_final' => $validated['peso_final'] ?? null,
                'peso_neto' => $validated['peso_neto'] ?? null,
                'fecha' => $validated['fecha'] ?? null,
                'mensaje' => $validated['mensaje'] ?? null,
            ],
            $pdfPath,
            $pdfName,
        );

        $status = ($resultado['success'] ?? false) ? 200 : 500;

        return response()->json($resultado, $status);
    }

    /**
     * Asignar o actualizar el tipo_ingreso de una unidad en balanza y, si es
     * Despacho de Mineral, vincularla a un despacho disponible.
     */
    public function actualizar_tipo_ingreso(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'tipo_ingreso' => ['required', Rule::in(['Recepción de Mineral', 'Despacho de Mineral', 'Otros Servicios'])],
            'id_despacho' => [
                Rule::requiredIf(fn () => $request->input('tipo_ingreso') === 'Despacho de Mineral'),
                'nullable',
                'integer',
                'exists:despacho,id',
            ],
            'asignaciones_lotes' => ['nullable', 'array'],
            'asignaciones_lotes.*.id_lote_mineral' => ['required', 'integer', 'exists:lote_mineral,id'],
            'asignaciones_lotes.*.id_proveedor_minero' => ['nullable', 'integer', 'exists:proveedor,id'],
            'asignaciones_lotes.*.id_cliente' => ['nullable', 'integer', 'exists:cliente,id'],
        ]);

        $idDespacho = isset($validated['id_despacho']) && $validated['id_despacho'] !== null
            ? (int) $validated['id_despacho']
            : null;
        $asignacionesLotes = is_array($validated['asignaciones_lotes'] ?? null)
            ? $validated['asignaciones_lotes']
            : [];

        $result = RecepcionMineralService::actualizar_tipo_ingreso(
            $id,
            (string) $validated['tipo_ingreso'],
            $idDespacho,
            $asignacionesLotes,
        );
        $status = ($result['success'] ?? false) ? 200 : 422;

        return response()->json($result, $status);
    }

    /**
     * Subir o reemplazar los archivos PDF/imagen de guía remitente y/o transportista desde Balanza.
     */
    public function actualizar_archivos_guia(Request $request, int $id): JsonResponse
    {
        $authUser = $request->attributes->get('auth_user');
        $idEmpleado = $authUser && ! empty($authUser->id_empleado) ? (int) $authUser->id_empleado : null;

        $request->validate([
            'id_guia' => 'nullable|integer|exists:guia,id',
            'guia_remitente_archivo' => 'nullable|file',
            'guia_transportista_archivo' => 'nullable|file',
        ]);

        $remitente = $request->file('guia_remitente_archivo');
        $transportista = $request->file('guia_transportista_archivo');

        if (! $remitente && ! $transportista) {
            return response()->json(ApiResponse::error('Debe seleccionar al menos un archivo para subir.', 422), 422);
        }

        $idGuia = $request->filled('id_guia') ? (int) $request->input('id_guia') : null;
        $result = RecepcionMineralService::actualizar_archivos_guia($id, $idGuia, $remitente, $transportista, $idEmpleado);
        $status = ($result['success'] ?? false) ? 200 : 422;

        return response()->json($result, $status);
    }

    /**
     * Listar despachos disponibles (no anulados y no finalizados) con sus detalles.
     */
    public function get_despachos_disponibles(): JsonResponse
    {
        return response()->json(RecepcionMineralService::get_despachos_disponibles());
    }

    /**
     * Agregar una carga (`distribucion_detalle`) de despacho a una unidad en balanza.
     */
    public function agregar_carga_despacho(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'id_despacho_detalle' => 'required|integer|exists:despacho_detalle,id',
            'peso_tomado' => 'nullable|numeric|min:0',
            'peso_tara' => 'nullable|numeric|gt:0',
            'observaciones' => 'nullable|string|max:1000',
        ]);

        $result = RecepcionMineralService::agregar_carga_despacho(
            $id,
            (int) $validated['id_despacho_detalle'],
            isset($validated['peso_tomado']) ? (float) $validated['peso_tomado'] : null,
            isset($validated['peso_tara']) ? (float) $validated['peso_tara'] : null,
            $validated['observaciones'] ?? null,
        );
        $status = ($result['success'] ?? false) ? 200 : 422;

        return response()->json($result, $status);
    }

    /**
     * Registrar y confirmar peso tara de una carga de despacho.
     */
    public function registrar_peso_tara_despacho(Request $request, int $idDetalle): JsonResponse
    {
        $validated = $request->validate([
            'peso_tara' => 'required|numeric|gt:0',
            'observaciones' => 'nullable|string|max:1000',
        ]);

        $result = RecepcionMineralService::registrar_peso_tara_despacho(
            $idDetalle,
            (float) $validated['peso_tara'],
            array_key_exists('observaciones', $validated) ? $validated['observaciones'] : null,
        );
        $status = ($result['success'] ?? false) ? 200 : 422;

        return response()->json($result, $status);
    }

    /**
     * Registrar y confirmar peso bruto de una carga de despacho.
     */
    public function registrar_peso_bruto_despacho(Request $request, int $idDetalle): JsonResponse
    {
        $validated = $request->validate([
            'peso_bruto' => 'required|numeric|gt:0',
            'observaciones' => 'nullable|string|max:1000',
        ]);

        $result = RecepcionMineralService::registrar_peso_bruto_despacho(
            $idDetalle,
            (float) $validated['peso_bruto'],
            array_key_exists('observaciones', $validated) ? $validated['observaciones'] : null,
        );
        $status = ($result['success'] ?? false) ? 200 : 422;

        return response()->json($result, $status);
    }
}
