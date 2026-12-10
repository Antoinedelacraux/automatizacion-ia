<?php

use App\Http\Controllers\Panel\VerEvidenciaController;
use Illuminate\Support\Facades\Route;

// El panel Filament ocupa la raíz (app/Providers/Filament/AdminPanelProvider.php).
// Fotos de evidencia (CA-L08): sesión del panel (invalidada como la del panel al cambiar la contraseña); el acceso al
// panel, el permiso y la auditoría los aplica el controlador.
Route::get('/evidencias/{evidencia}', VerEvidenciaController::class)
    ->middleware(['web', \Illuminate\Session\Middleware\AuthenticateSession::class])->name('evidencia.ver');
