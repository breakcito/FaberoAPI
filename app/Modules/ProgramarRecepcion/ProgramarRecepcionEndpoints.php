<?php

use App\Modules\ProgramarRecepcion\Controllers\ProgramarRecepcionController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth.jwt.custom')->group(function () {
    Route::prefix('programar-recepcion')->controller(ProgramarRecepcionController::class)->group(function () {
        // Endpoints de apoyo (antes de /{id})
        Route::get('/despachos-activos', 'get_despachos_activos');
        Route::get('/clientes', 'get_clientes');
        Route::get('/proveedores/{id}/puntos-origen', 'get_puntos_origen_proveedor');
        Route::get('/proveedores/{id}/concesiones', 'get_concesiones_proveedor');
        Route::get('/clientes/{id}/puntos-destino', 'get_puntos_destino_cliente');

        Route::get('/', 'get_programaciones');
        Route::get('/{id}', 'get_programacion');
        Route::post('/', 'crear_programacion');
        Route::put('/{id}', 'actualizar_programacion');
        Route::post('/{id}/confirmar', 'confirmar_programacion');
        Route::put('/{id}/observacion-evidencias', 'actualizar_observacion_evidencias');
    });
});
