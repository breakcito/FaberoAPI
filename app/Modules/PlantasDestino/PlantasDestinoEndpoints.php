<?php

use App\Modules\PlantasDestino\Controllers\PlantasDestinoController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth.jwt.custom')->group(function () {
    Route::prefix('plantas-destino')->controller(PlantasDestinoController::class)->group(function () {
        // CRUD de Plantas
        Route::get('/', 'get_plantas');
        Route::post('/', 'crear_planta');
        Route::put('/{id}', 'editar_planta');
        Route::get('/{id}', 'get_planta');
        Route::patch('/{id}/estado', 'cambiar_estado_planta');

        // Puntos de llegada
        Route::get('/{id}/puntos-llegada', 'get_puntos_llegada');
        Route::post('/puntos-llegada', 'crear_punto_llegada');
        Route::put('/puntos-llegada/{id}', 'editar_punto_llegada');
        Route::patch('/puntos-llegada/{id}/estado', 'cambiar_estado_punto_llegada');
    });
});
