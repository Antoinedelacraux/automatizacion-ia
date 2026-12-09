<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * En el sitio interno de Apache (AP_VHOST=interno, puerto 8080) solo existe /interno: el panel, Livewire y el
 * resto de rutas responden 404 aunque se pida /index.php/... (complementa el bloqueo de Apache).
 */
class SoloApiEnSitioInterno
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->server('AP_VHOST') === 'interno' && ! $request->is('interno', 'interno/*')) {
            return response()->json(['error' => 'no_encontrado'], 404);
        }

        return $next($request);
    }
}
