<?php

namespace App\Modules\CierreLeyes\Controllers;

use App\Modules\CierreLeyes\Services\CierreLeyesService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;

class CierreLeyesController
{
    private function resolveIdEmpleado(Request $request): int
    {
        $authUser = $request->attributes->get('auth_user');
        if ($authUser && ! empty($authUser->id_empleado)) {
            return (int) $authUser->id_empleado;
        }

        $user = auth()->user();
        if ($user && ! empty($user->id_empleado)) {
            return (int) $user->id_empleado;
        }

        return (int) (auth()->id() ?? 1);
    }

    /**
     * Normaliza la entrada de análisis en lote (`analisis[*]`) o individual plana.
     *
     * @return array<int, array<string, mixed>>
     */
    private function extractAnalisisItems(Request $request, string $defaultOrigen): array
    {
        $itemsInput = $request->input('analisis');
        if (is_array($itemsInput) && count($itemsInput) > 0) {
            $result = [];
            foreach ($itemsInput as $idx => $item) {
                if (! is_array($item)) {
                    continue;
                }

                $files = $request->file("analisis.{$idx}.documentos") ?? [];
                if (! is_array($files)) {
                    $files = [$files];
                }
                $files = array_values(array_filter($files, fn ($f) => $f instanceof UploadedFile));

                $result[] = [
                    'id_laboratorio' => ! empty($item['id_laboratorio']) ? (int) $item['id_laboratorio'] : null,
                    'asumido_por' => ! empty($item['asumido_por']) ? trim((string) $item['asumido_por']) : 'Proveedor',
                    'numero_ensayo' => ! empty($item['numero_ensayo']) ? (int) $item['numero_ensayo'] : null,
                    'tipo_origen' => ! empty($item['tipo_origen']) ? trim((string) $item['tipo_origen']) : $defaultOrigen,
                    'ley_oro' => isset($item['ley_oro']) && $item['ley_oro'] !== '' ? (float) $item['ley_oro'] : null,
                    'ley_plata' => isset($item['ley_plata']) && $item['ley_plata'] !== '' ? (float) $item['ley_plata'] : null,
                    'ley_humedad' => isset($item['ley_humedad']) && $item['ley_humedad'] !== '' ? (float) $item['ley_humedad'] : null,
                    'ley_recuperacion' => isset($item['ley_recuperacion']) && $item['ley_recuperacion'] !== '' ? (float) $item['ley_recuperacion'] : null,
                    'archivos' => $files,
                ];
            }

            return $result;
        }

        $flatFiles = $request->file('documentos') ?? [];
        if (! is_array($flatFiles)) {
            $flatFiles = [$flatFiles];
        }
        $flatFiles = array_values(array_filter($flatFiles, fn ($f) => $f instanceof UploadedFile));

        if (
            $request->filled('id_laboratorio') ||
            $request->filled('asumido_por') ||
            $request->filled('numero_ensayo') ||
            count($flatFiles) > 0
        ) {
            return [[
                'id_laboratorio' => $request->filled('id_laboratorio') ? (int) $request->input('id_laboratorio') : null,
                'asumido_por' => $request->filled('asumido_por') ? trim((string) $request->input('asumido_por')) : 'Proveedor',
                'numero_ensayo' => $request->filled('numero_ensayo') ? (int) $request->input('numero_ensayo') : null,
                'tipo_origen' => $request->filled('tipo_origen') ? trim((string) $request->input('tipo_origen')) : $defaultOrigen,
                'ley_oro' => $request->filled('ley_oro') ? (float) $request->input('ley_oro') : null,
                'ley_plata' => $request->filled('ley_plata') ? (float) $request->input('ley_plata') : null,
                'ley_humedad' => $request->filled('ley_humedad') ? (float) $request->input('ley_humedad') : null,
                'ley_recuperacion' => $request->filled('ley_recuperacion') ? (float) $request->input('ley_recuperacion') : null,
                'archivos' => $flatFiles,
            ]];
        }

        return [];
    }

    /**
     * @return array<string, string>
     */
    private function analisisValidationRules(): array
    {
        return [
            'id_laboratorio' => 'nullable|integer',
            'asumido_por' => 'nullable|string|max:20',
            'numero_ensayo' => 'nullable|integer|min:1',
            'tipo_origen' => 'nullable|string|in:Interno,Externo',
            'ley_oro' => 'nullable|numeric|min:0',
            'ley_plata' => 'nullable|numeric|min:0',
            'ley_humedad' => 'nullable|numeric|min:0|max:100',
            'ley_recuperacion' => 'nullable|numeric|min:0|max:100',
            'documentos.*' => 'nullable|file|max:20480',
            'analisis' => 'nullable|array',
            'analisis.*.id_laboratorio' => 'nullable|integer',
            'analisis.*.asumido_por' => 'nullable|string|max:20',
            'analisis.*.numero_ensayo' => 'nullable|integer|min:1',
            'analisis.*.tipo_origen' => 'nullable|string|in:Interno,Externo',
            'analisis.*.ley_oro' => 'nullable|numeric|min:0',
            'analisis.*.ley_plata' => 'nullable|numeric|min:0',
            'analisis.*.ley_humedad' => 'nullable|numeric|min:0|max:100',
            'analisis.*.ley_recuperacion' => 'nullable|numeric|min:0|max:100',
            'analisis.*.documentos.*' => 'nullable|file|max:20480',
        ];
    }

    public function get_lotes_sugeridos(): JsonResponse
    {
        return response()->json(CierreLeyesService::get_lotes_sugeridos());
    }

    public function get_lotes_cierre(Request $request): JsonResponse
    {
        $request->validate([
            'estado' => 'nullable|string',
            'fecha_inicio' => 'nullable|date_format:Y-m-d',
            'fecha_fin' => 'nullable|date_format:Y-m-d',
        ]);

        return response()->json(CierreLeyesService::get_lotes_cierre(
            $request->query('estado'),
            $request->query('fecha_inicio'),
            $request->query('fecha_fin')
        ));
    }

    public function crear_grupo(Request $request): JsonResponse
    {
        $request->validate(array_merge([
            'id_lote_mineral' => 'nullable|integer',
            'id_muestra_externa' => 'nullable|integer',
            'nombre' => 'nullable|string|max:20',
        ], $this->analisisValidationRules()));

        $idEmpleado = $this->resolveIdEmpleado($request);
        $analisisItems = $this->extractAnalisisItems($request, 'Interno');

        return response()->json(CierreLeyesService::crear_grupo(
            $request->all(),
            $idEmpleado,
            $analisisItems
        ));
    }

    public function agregar_analisis_grupo(Request $request, int $idGrupo): JsonResponse
    {
        $request->validate($this->analisisValidationRules());

        $idEmpleado = $this->resolveIdEmpleado($request);
        $analisisItems = $this->extractAnalisisItems($request, 'Interno');

        return response()->json(CierreLeyesService::agregar_analisis_a_grupo(
            $idGrupo,
            $analisisItems,
            $idEmpleado
        ));
    }

    public function guardar_valores_analisis(Request $request, int $idAnalisis): JsonResponse
    {
        $request->validate([
            'ley_oro' => 'nullable|numeric|min:0',
            'ley_plata' => 'nullable|numeric|min:0',
            'ley_humedad' => 'nullable|numeric|min:0|max:100',
            'ley_recuperacion' => 'nullable|numeric|min:0|max:100',
            'ley_oro_confirmada' => 'nullable|boolean',
            'ley_plata_confirmada' => 'nullable|boolean',
            'tipo_origen' => 'nullable|string|in:Interno,Externo',
            'asumido_por' => 'nullable|string|max:20',
            'numero_ensayo' => 'nullable|integer',
            'id_laboratorio' => 'nullable|integer',
            'motivo' => 'nullable|string',
        ]);

        $idEmpleado = $this->resolveIdEmpleado($request);

        return response()->json(CierreLeyesService::guardar_valores_analisis(
            $idAnalisis,
            $request->all(),
            $idEmpleado,
            $request->input('motivo')
        ));
    }

    public function guardar_leyes_cierre_grupo(Request $request, int $idGrupo): JsonResponse
    {
        $request->validate([
            'ley_oro_cierre' => 'nullable|numeric|min:0',
            'ley_plata_cierre' => 'nullable|numeric|min:0',
            'ley_humedad_cierre' => 'nullable|numeric|min:0|max:100',
            'ley_recuperacion_cierre' => 'nullable|numeric|min:0|max:100',
            'motivo' => 'nullable|string',
        ]);

        $idEmpleado = $this->resolveIdEmpleado($request);

        return response()->json(CierreLeyesService::guardar_leyes_cierre_grupo(
            $idGrupo,
            $request->all(),
            $idEmpleado,
            $request->input('motivo')
        ));
    }

    public function subir_documentos_analisis(Request $request, int $idAnalisis): JsonResponse
    {
        $request->validate([
            'documentos' => 'required',
            'documentos.*' => 'file',
        ]);

        $archivos = $request->file('documentos') ?? [];
        if (! is_array($archivos)) {
            $archivos = [$archivos];
        }

        return response()->json(CierreLeyesService::subir_documentos_analisis($idAnalisis, $archivos));
    }

    public function eliminar_analisis(int $idAnalisis): JsonResponse
    {
        return response()->json(CierreLeyesService::eliminar_analisis($idAnalisis));
    }

    /**
     * Eliminación física de una muestra externa (con sus ensayos).
     */
    public function eliminar_muestra_externa(int $idMuestraExterna): JsonResponse
    {
        return response()->json(
            CierreLeyesService::eliminar_muestra_externa($idMuestraExterna)
        );
    }

    public function confirmar_lote(Request $request, int $idLote): JsonResponse
    {
        $request->validate([
            'con_valor_comercial' => 'required|boolean',
        ]);

        $idEmpleado = $this->resolveIdEmpleado($request);

        return response()->json(CierreLeyesService::confirmar_lote(
            $idLote,
            (bool) $request->input('con_valor_comercial'),
            $idEmpleado
        ));
    }

    public function actualizar_fecha_muestreo_lote(Request $request, int $idLote): JsonResponse
    {
        $validated = $request->validate([
            'fecha_muestreo' => 'nullable|date',
        ]);

        $idEmpleado = $this->resolveIdEmpleado($request);
        $fechaMuestreo = $validated['fecha_muestreo'] ?? null;

        $resultado = CierreLeyesService::actualizar_fecha_muestreo_lote(
            $idLote,
            $fechaMuestreo !== null ? (string) $fechaMuestreo : null,
            $idEmpleado
        );

        $status = ($resultado['success'] ?? false) === false
            && str_contains((string) ($resultado['message'] ?? ''), 'no encontrado')
            ? 404
            : 200;

        return response()->json($resultado, $status);
    }

    public function get_muestras_externas(): JsonResponse
    {
        return response()->json(CierreLeyesService::get_muestras_externas());
    }

    public function iniciar_muestra_externa(Request $request): JsonResponse
    {
        $data = $request->validate(array_merge([
            'nombre' => 'nullable|string|max:20',
            'codigo_cliente' => 'nullable|string|max:20',
            'id_proveedor' => 'nullable|integer',
            'proveedor_nombre' => 'nullable|string|max:150',
            'fecha' => 'nullable|string',
        ], $this->analisisValidationRules()));

        $idEmpleado = $this->resolveIdEmpleado($request);
        $analisisItems = $this->extractAnalisisItems($request, 'Externo');

        return response()->json(CierreLeyesService::iniciar_muestra_externa(
            $idEmpleado,
            $data,
            $analisisItems
        ));
    }

    public function agregar_analisis_muestra_externa(Request $request, int $idMuestraExterna): JsonResponse
    {
        $request->validate($this->analisisValidationRules());

        $idEmpleado = $this->resolveIdEmpleado($request);
        $analisisItems = $this->extractAnalisisItems($request, 'Externo');

        return response()->json(CierreLeyesService::agregar_analisis_a_muestra_externa(
            $idMuestraExterna,
            $analisisItems,
            $idEmpleado
        ));
    }

    public function asociar_muestra_a_grupo(Request $request, int $idMuestraExterna): JsonResponse
    {
        $request->validate([
            'id_grupo_analisis' => 'required|integer',
        ]);

        $resultado = CierreLeyesService::asociar_muestra_a_grupo(
            $idMuestraExterna,
            (int) $request->input('id_grupo_analisis')
        );

        return response()->json($resultado, $this->http_status_from_service_result($resultado));
    }

    public function asociar_muestras_multiples_a_grupo(Request $request): JsonResponse
    {
        $request->validate([
            'ids_muestra_externa' => 'required|array',
            'ids_muestra_externa.*' => 'integer',
            'id_grupo_analisis' => 'required|integer',
        ]);

        $resultado = CierreLeyesService::asociar_muestras_multiples_a_grupo(
            $request->input('ids_muestra_externa', []),
            (int) $request->input('id_grupo_analisis')
        );

        return response()->json($resultado, $this->http_status_from_service_result($resultado));
    }

    /**
     * Determina el status HTTP de la respuesta de un service según el código
     * semántico puesto en `errors`. Mantiene el contrato de ApiResponse intacto.
     *
     * @param  array{success: bool, message?: string, errors?: mixed}  $result
     */
    private function http_status_from_service_result(array $result): int
    {
        if (($result['success'] ?? false) === true) {
            return 200;
        }

        $errors = $result['errors'] ?? null;
        if (is_array($errors) && isset($errors['codigo']) && $errors['codigo'] === 'PROVEEDOR_MUESTRA_GRUPO_INCONSISTENTE') {
            return 422;
        }

        return 200;
    }

    public function get_muestras_asociadas_por_grupo(Request $request): JsonResponse
    {
        $request->validate([
            'id_grupo_analisis' => 'required|integer',
        ]);

        return response()->json(CierreLeyesService::get_muestras_asociadas_por_grupo(
            (int) $request->input('id_grupo_analisis')
        ));
    }
}
