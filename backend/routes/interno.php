<?php

use App\Http\Controllers\Interno\ErroresController;
use App\Http\Controllers\Interno\EvidenciasController;
use App\Http\Controllers\Interno\MensajesController;
use App\Http\Controllers\Interno\SaludController;
use App\Http\Controllers\Interno\SalidaController;
use App\Http\Controllers\Interno\RecuperacionController;
use App\Http\Controllers\Interno\TareasController;
use Illuminate\Support\Facades\Route;

// API interna para n8n (docs/arquitectura.md §5). Prefijo /interno y middleware de token en bootstrap/app.php.
Route::get('/salud', SaludController::class);
Route::post('/salida/reclamar', [SalidaController::class, 'reclamar']);
Route::post('/salida/{id}/resultado', [SalidaController::class, 'resultado'])->whereNumber('id');
Route::post('/mensajes', [MensajesController::class, 'recibir']);
Route::post('/ia/resultado', [MensajesController::class, 'resultadoIA']);
Route::post('/errores', ErroresController::class);
Route::post('/evidencias', EvidenciasController::class);
Route::post('/tareas/seguimiento', [TareasController::class, 'seguimiento']);
Route::post('/tareas/consolidado', [TareasController::class, 'consolidado']);
Route::post('/tareas/presupuesto', [TareasController::class, 'presupuesto']);
Route::post('/tareas/mantenimiento', [TareasController::class, 'mantenimiento']);
Route::post('/recuperacion/ventana', [RecuperacionController::class, 'ventana']);
Route::post('/recuperacion/faltantes', [RecuperacionController::class, 'faltantes']);
