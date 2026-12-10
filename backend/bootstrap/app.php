<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            // API interna para n8n: sin sesión ni CSRF, con token de servicio y solo por el puerto interno.
            Route::prefix('interno')
                ->middleware(['api', \App\Http\Middleware\TokenServicioInterno::class, 'throttle:interno'])
                ->group(base_path('routes/interno.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // En el sitio interno solo existe /interno. El límite de peticiones (throttle:interno) se aplica después del
        // token, para que peticiones sin token no agoten el cupo de n8n (AppServiceProvider).
        $middleware->prepend(\App\Http\Middleware\SoloApiEnSitioInterno::class);
        // Rutas propias fuera de Filament (p. ej. /evidencias/{id}): una sesión invalidada vuelve al login del panel
        $middleware->redirectGuestsTo(fn () => route('filament.panel.auth.login'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('interno/*') || $request->expectsJson(),
        );
    })->create();
