<?php

use App\Modules\ValidacionDistribucion\Controllers\ValidacionDistribucionController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth.jwt.custom')->group(function () {
    Route::prefix('validacion-distribucion')->controller(ValidacionDistribucionController::class)->group(function () {
        Route::get('/lotes-pendientes', 'get_lotes_pendientes');
        Route::post('/lotes/validar', 'validar_lotes');
        Route::get('/tickets/verificar-disponibilidad', 'verificar_disponibilidad_ticket');

        Route::get('/lotes/{idLote}', 'get_lote_detalle');
        Route::put('/lotes/{idLote}', 'update_lote');
        Route::put('/lotes/{idLote}/ticket-correlativo', 'cambiar_correlativo_ticket_lote');
        Route::get('/lotes/{idLote}/validar', 'get_validar_lote');
        Route::post('/lotes/{idLote}/validar', 'validar_lote');
        Route::get('/lotes/{idLote}/particiones', 'get_particiones');
        Route::post('/lotes/{idLote}/particiones', 'crear_particion');
        Route::get('/lotes/{idLote}/ticket-balanza', 'get_ticket_balanza_lote');
        Route::get('/lotes/{idLote}/evaluacion-validacion', 'get_evaluacion_validacion_lote');

        Route::get('/particiones/{id}', 'get_particion');
        Route::put('/particiones/{id}', 'update_particion');
        Route::put('/particiones/{id}/ticket-correlativo', 'cambiar_correlativo_ticket_particion');
        Route::post('/particiones/{id}/peso-inicial', 'registrar_peso_inicial');
        Route::post('/particiones/{id}/peso-final', 'registrar_peso_final');
        Route::get('/particiones/{id}/ticket-balanza', 'get_ticket_balanza');
        Route::post('/particiones/{id}/validar', 'validar_particion');
    });
});
