<?php

namespace App\Modules\Login;

use Illuminate\Support\Facades\Route;

Route::prefix('login')->controller(LoginController::class)->group(function () {
    Route::post('/', 'login');
    // Portal de clientes: solo cuentas de tipo `Cliente`.
    Route::post('/clientes', 'login_cliente');
});
