<?php

use App\Http\Controllers\Interno\ErroresController;
use App\Http\Controllers\Interno\MensajesController;
use App\Http\Controllers\Interno\SaludController;
use App\Http\Controllers\Interno\SalidaController;
use Illuminate\Support\Facades\Route;

// API interna para n8n (docs/arquitectura.md §5). Prefijo /interno y middleware de token en bootstrap/app.php.
// Los endpoints de evidencias y tareas se agregan en sus fases (3.7).
Route::get('/salud', SaludController::class);
Route::post('/salida/reclamar', [SalidaController::class, 'reclamar']);
Route::post('/salida/{id}/resultado', [SalidaController::class, 'resultado'])->whereNumber('id');
Route::post('/mensajes', [MensajesController::class, 'recibir']);
Route::post('/ia/resultado', [MensajesController::class, 'resultadoIA']);
Route::post('/errores', ErroresController::class);
