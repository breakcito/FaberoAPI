<?php

namespace App\Modules\ValidacionDistribucion\Controllers;

use App\Modules\ValidacionDistribucion\Services\ValidacionDistribucionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ValidacionDistribucionController
{
    private static function jsonResponse(array $result): JsonResponse
    {
        $status = (int) ($result['http_status'] ?? 200);
        unset($result['http_status']);

        return response()->json($result, $status);
    }

    private static function getIdEmpleado(Request $request): int
    {
        $authUser = $request->attributes->get('auth_user');

        return (int) ($authUser->id_empleado ?? $authUser->id_usuario ?? 0);
    }

    public function get_lotes_pendientes(Request $request): JsonResponse
    {
        $filtros = [
            'id_sucursal' => $request->query('id_sucursal'),
            'fecha_inicio' => $request->query('fecha_inicio'),
            'fecha_fin' => $request->query('fecha_fin'),
        ];

        return self::jsonResponse(ValidacionDistribucionService::get_lotes_pendientes($filtros));
    }

    public function get_lote_detalle(int $idLote): JsonResponse
    {
        return self::jsonResponse(ValidacionDistribucionService::get_lote_detalle($idLote));
    }

    public function update_lote(Request $request, int $idLote): JsonResponse
    {
        $data = $request->validate([
            'id_proveedor_minero' => 'nullable|integer|exists:proveedor,id',
            'id_cliente' => 'nullable|integer|exists:cliente,id',
            'id_punto_origen' => 'nullable|integer|exists:punto_guia,id',
            'guia_remitente' => 'nullable|string|max:100',
            'guia_transportista' => 'nullable|string|max:100',
            'tipo_producto' => 'nullable|string|max:100',
            'tipo_mineral' => 'nullable|string|max:100',
            'numero_contacto' => 'nullable|string|max:50',
            'observaciones' => 'nullable|string|max:2000',
            'fecha_muestreo' => 'nullable|date',
            'fecha_hora_peso_inicial' => 'nullable|date',
            'fecha_hora_peso_final' => 'nullable|date',
            'motivo' => 'nullable|string|max:500',
            'recepcion' => 'nullable|array',
            'recepcion.id_empresa_transporte' => 'nullable|integer|exists:empresa_transporte,id',
            'recepcion.id_vehiculo' => 'nullable|integer|exists:vehiculo,id',
            'recepcion.id_vehiculo_carreta' => 'nullable|integer|exists:vehiculo,id',
            'recepcion.id_conductor' => 'nullable|integer|exists:conductor,id',
            'recepcion.fecha_hora_ingreso' => 'nullable|date',
        ]);

        return self::jsonResponse(ValidacionDistribucionService::update_lote(
            $idLote,
            $data,
            self::getIdEmpleado($request)
        ));
    }

    public function verificar_disponibilidad_ticket(Request $request): JsonResponse
    {
        $data = $request->validate([
            'fecha' => 'required|date_format:Y-m-d',
            'numero_correlativo' => 'required|integer|min:1',
            'excluir_ticket_id' => 'nullable|integer|min:1',
        ]);

        return self::jsonResponse(ValidacionDistribucionService::verificar_disponibilidad_ticket(
            (string) $data['fecha'],
            (int) $data['numero_correlativo'],
            isset($data['excluir_ticket_id']) ? (int) $data['excluir_ticket_id'] : null,
        ));
    }

    public function cambiar_correlativo_ticket_lote(Request $request, int $idLote): JsonResponse
    {
        $data = $request->validate([
            'fecha' => 'required|date_format:Y-m-d',
            'nuevo_numero_correlativo' => 'required|integer|min:1',
            'motivo' => 'nullable|string|max:500',
        ]);

        return self::jsonResponse(ValidacionDistribucionService::cambiar_correlativo_ticket_lote(
            $idLote,
            (string) $data['fecha'],
            (int) $data['nuevo_numero_correlativo'],
            $data['motivo'] ?? null,
            self::getIdEmpleado($request)
        ));
    }

    public function cambiar_correlativo_ticket_particion(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'fecha' => 'required|date_format:Y-m-d',
            'nuevo_numero_correlativo' => 'required|integer|min:1',
            'motivo' => 'nullable|string|max:500',
        ]);

        return self::jsonResponse(ValidacionDistribucionService::cambiar_correlativo_ticket_particion(
            $id,
            (string) $data['fecha'],
            (int) $data['nuevo_numero_correlativo'],
            $data['motivo'] ?? null,
            self::getIdEmpleado($request)
        ));
    }

    public function get_validar_lote(int $idLote): JsonResponse
    {
        return self::jsonResponse(ValidacionDistribucionService::get_validar_lote($idLote));
    }

    public function get_particiones(int $idLote): JsonResponse
    {
        return self::jsonResponse(ValidacionDistribucionService::get_particiones($idLote));
    }

    public function get_particion(int $id): JsonResponse
    {
        return self::jsonResponse(ValidacionDistribucionService::get_particion($id));
    }

    public function crear_particion(Request $request, int $idLote): JsonResponse
    {
        $data = $request->validate([
            'peso_inicial' => 'nullable|numeric|min:0',
            'fecha_hora_peso_inicial' => 'nullable|date',
            'peso_final' => 'nullable|numeric|min:0',
            'fecha_hora_peso_final' => 'nullable|date',
            'peso_neto' => 'nullable|numeric|min:0',
            'id_punto_origen' => 'nullable|integer|exists:punto_guia,id',
            'numero_contacto' => 'nullable|string|max:50',
            'guia_remitente' => 'nullable|string|max:100',
            'guia_transportista' => 'nullable|string|max:100',
            'recepcion' => 'nullable|array',
            'recepcion.id_vehiculo' => 'nullable|integer',
            'recepcion.id_conductor' => 'nullable|integer',
            'recepcion.id_sucursal' => 'nullable|integer',
            'recepcion.fecha_hora_ingreso' => 'nullable|date',
            'recepcion.fecha_hora_salida' => 'nullable|date',
            'recepcion.id_vehiculo_carreta' => 'nullable|integer|exists:vehiculo,id',
            'recepcion.id_empresa_transporte' => 'nullable|integer|exists:empresa_transporte,id',
            'recepcion.id_tipo_vehiculo' => 'nullable|integer|exists:tipo_vehiculo,id',
        ]);

        $data['id_empleado_registro'] = self::getIdEmpleado($request);

        return self::jsonResponse(ValidacionDistribucionService::crear_particion($idLote, $data));
    }

    public function registrar_peso_inicial(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'peso_inicial' => 'required|numeric|min:0',
            'fecha_hora_peso_inicial' => 'required|date',
        ]);

        return self::jsonResponse(ValidacionDistribucionService::registrar_peso_inicial($id, $data));
    }

    public function registrar_peso_final(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'peso_final' => 'required|numeric|min:0',
            'fecha_hora_peso_final' => 'required|date',
        ]);

        return self::jsonResponse(ValidacionDistribucionService::registrar_peso_final($id, $data));
    }

    public function update_particion(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'peso_inicial' => 'nullable|numeric|min:0',
            'peso_final' => 'nullable|numeric|min:0',
            'peso_neto' => 'nullable|numeric|min:0',
            'fecha_hora_peso_inicial' => 'nullable|date',
            'fecha_hora_peso_final' => 'nullable|date',
            'es_bloqueado' => 'nullable|boolean',
            'estado' => 'nullable|string|in:Activo,Inactivo,Eliminado',
            'con_codigo_temporal' => 'nullable|boolean',
            'muestreo_confirmado' => 'nullable|boolean',
            'id_punto_origen' => 'nullable|integer|exists:punto_guia,id',
            'numero_contacto' => 'nullable|string|max:50',
            'guia_remitente' => 'nullable|string|max:100',
            'guia_transportista' => 'nullable|string|max:100',
            'recepcion' => 'nullable|array',
            'recepcion.id_vehiculo' => 'nullable|integer',
            'recepcion.id_vehiculo_carreta' => 'nullable|integer',
            'recepcion.id_conductor' => 'nullable|integer',
            'recepcion.id_sucursal' => 'nullable|integer',
            'recepcion.id_empresa_transporte' => 'nullable|integer',
            'recepcion.id_tipo_vehiculo' => 'nullable|integer',
            'recepcion.fecha_hora_ingreso' => 'nullable|date',
            'recepcion.fecha_hora_salida' => 'nullable|date',
        ]);

        $data['id_empleado'] = self::getIdEmpleado($request);

        return self::jsonResponse(ValidacionDistribucionService::update_particion($id, $data));
    }

    public function get_ticket_balanza(int $id): JsonResponse
    {
        return self::jsonResponse(ValidacionDistribucionService::get_ticket_balanza($id));
    }

    public function get_ticket_balanza_lote(int $idLote): JsonResponse
    {
        return self::jsonResponse(ValidacionDistribucionService::get_ticket_balanza_lote($idLote));
    }

    public function get_evaluacion_validacion_lote(int $idLote): JsonResponse
    {
        return self::jsonResponse(ValidacionDistribucionService::get_evaluacion_validacion_lote($idLote));
    }

    public function validar_particion(Request $request, int $id): JsonResponse
    {
        return self::jsonResponse(ValidacionDistribucionService::validar_particion($id, [
            'id_empleado' => self::getIdEmpleado($request),
        ]));
    }

    public function validar_lote(Request $request, int $idLote): JsonResponse
    {
        return self::jsonResponse(ValidacionDistribucionService::validar_lote($idLote, [
            'id_empleado' => self::getIdEmpleado($request),
        ]));
    }

    public function validar_lotes(Request $request): JsonResponse
    {
        $data = $request->validate([
            'id_lotes' => 'required|array|min:1',
            'id_lotes.*' => 'required|integer|min:1',
        ]);

        $data['id_empleado'] = self::getIdEmpleado($request);

        return self::jsonResponse(ValidacionDistribucionService::validar_lotes($data));
    }
}
