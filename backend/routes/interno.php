<?php

use App\Http\Controllers\Interno\SaludController;
use App\Http\Controllers\Interno\SalidaController;
use Illuminate\Support\Facades\Route;

// API interna para n8n (docs/arquitectura.md §5). Prefijo /interno y middleware de token en bootstrap/app.php.
// Los endpoints de mensajes, IA, evidencias y tareas se agregan en sus fases (3.3, 3.6, 3.7).
Route::get('/salud', SaludController::class);
Route::post('/salida/reclamar', [SalidaController::class, 'reclamar']);
Route::post('/salida/{id}/resultado', [SalidaController::class, 'resultado'])->whereNumber('id');
