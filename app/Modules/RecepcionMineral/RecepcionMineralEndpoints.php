<?php

use App\Modules\RecepcionMineral\Controllers\RecepcionMineralController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth.jwt.custom')->group(function () {
    Route::prefix('recepcion-mineral')->controller(RecepcionMineralController::class)->group(function () {
        Route::get('/', 'get_recepciones_mineral');
        Route::get('/resumen', 'get_resumen_balanza');
        Route::get('/resumen/filtros', 'get_resumen_filtros');
        Route::get('/lotes-padre-particionados', 'get_lotes_padre_particionados');
        Route::get('/lotes/correlativo-preview', 'preview_correlativo_lote');
        Route::get('/despachos-disponibles', 'get_despachos_disponibles');
        Route::put('/{id}/iniciar', 'iniciar_pesaje');
        Route::put('/{id}/tipo-ingreso', 'actualizar_tipo_ingreso');
        Route::post('/{id}/guias/archivos', 'actualizar_archivos_guia');
        Route::put('/{id}/validar', 'validar_campo');
        Route::post('/{id}/lotes', 'crear_lote');
        Route::post('/{id}/despacho/cargas', 'agregar_carga_despacho');
        Route::delete('/lotes/{loteId}', 'eliminar_lote');
        Route::post('/lotes/{loteId}/peso-inicial', 'registrar_peso_inicial');
        Route::post('/lotes/{loteId}/peso-final', 'registrar_peso_final');
        Route::post('/lotes/{loteId}/evidencia-peso', 'guardar_evidencia_peso_lote');
        Route::delete('/lotes/{loteId}/evidencia-peso', 'eliminar_evidencia_peso_lote');
        Route::put('/lotes/{loteId}/informacion', 'actualizar_informacion_lote');
        Route::post('/lotes/{loteId}/actualizar', 'actualizar_lote');
        Route::get('/lotes/{loteId}/ticket-balanza', 'get_ticket_balanza');

        // ─── Particiones desde Balanza ───
        Route::post('/lotes/{idLote}/particiones', 'crear_particion');
        Route::get('/lotes/{idLote}/particiones', 'listar_particiones');
        Route::get('/particiones/{idParticion}', 'get_particion');
        Route::delete('/particiones/{idParticion}', 'eliminar_particion');
        Route::put('/particiones/{idParticion}/campos-no-peso', 'actualizar_campos_no_peso');
        Route::put('/particiones/{idParticion}/actualizar', 'actualizar_particion');
        Route::post('/particiones/{idParticion}/peso-inicial', 'registrar_peso_inicial_particion');
        Route::post('/particiones/{idParticion}/peso-final', 'registrar_peso_final_particion');
        Route::post('/particiones/{idParticion}/evidencia-peso', 'guardar_evidencia_peso_particion');
        Route::delete('/particiones/{idParticion}/evidencia-peso', 'eliminar_evidencia_peso_particion');
        Route::post('/lotes/{idLote}/particion/finalizar', 'finalizar_particion_lote');
        Route::get('/particiones/{idParticion}/ticket-balanza', 'get_ticket_balanza_particion');

        Route::post('/distribuciones-detalles/{idDetalle}/peso-tara', 'registrar_peso_tara_despacho');
        Route::post('/distribuciones-detalles/{idDetalle}/peso-bruto', 'registrar_peso_bruto_despacho');
        Route::get('/distribuciones-detalles/{idDistribucionDetalle}/ticket-balanza', 'get_ticket_balanza_by_distribucion_detalle');
        Route::post('/tickets/enviar-correo', 'enviar_ticket_correo');
        Route::put('/{id}/cerrar', 'cerrar_proceso');
    });
});
