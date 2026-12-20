<?php

use App\Modules\RecepcionUnidades\Controllers\RecepcionUnidadesController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth.jwt.custom')->group(function () {
    Route::prefix('recepcion-unidades')->controller(RecepcionUnidadesController::class)->group(function () {
        Route::get('/', 'get_recepciones');
        Route::get('/{id}', 'get_recepcion');
        Route::get('/{id}/ticket-ingreso', 'get_ticket_ingreso');
        Route::get('/{id}/tickets-ingreso', 'get_tickets_ingreso');
        Route::get('/{id}/guias', 'get_guias');
        Route::post('/', 'crear_recepcion');
        Route::put('/{id}/salida', 'registrar_salida');

        // Guías unificadas (`guia`): momento 'Entrada' y/o 'Salida'.
        Route::get('/{id}/guias-recepcion', 'get_guias_recepcion');
        Route::put('/{id}/guias-recepcion', 'set_guias_recepcion');

        // Guías de SALIDA en tabla unificada `guia` (momento = 'Salida').
        Route::put('/{id}/guias-salida', 'set_guias_salida');

        // Proveedores de la carga (tabla puente `proveedor_recepcion`).
        Route::get('/{id}/proveedores', 'get_proveedores');
        Route::put('/{id}/proveedores', 'set_proveedores');

        // Clientes de la carga (tabla puente `cliente_recepcion`).
        Route::get('/{id}/clientes', 'get_clientes');
        Route::put('/{id}/clientes', 'set_clientes');

        // Edición de campos puntuales (bloqueados si vinieron de una programación)
        Route::put('/{id}/campos', 'actualizar_campos');

        // Lotes de la recepción de unidad
        Route::get('/{id}/lotes', 'get_lotes');
        Route::post('/{id}/lotes', 'crear_lote');
        Route::delete('/lotes/{lote}', 'eliminar_lote');
    });
});
