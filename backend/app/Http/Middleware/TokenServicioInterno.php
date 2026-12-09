<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * API interna (CA-K01): solo por el sitio interno de Apache (puerto no publicado) y con el token de servicio de n8n.
 * Apache ya bloquea /interno en el puerto del panel; esta es la segunda barrera.
 */
class TokenServicioInterno
{
    public function handle(Request $request, Closure $next): Response
    {
        // AP_VHOST la fija Apache (SetEnv) solo en el sitio interno; no depende de nada que envíe el cliente.
        if (config('plataforma.interno.exigir_vhost') && $request->server('AP_VHOST') !== 'interno') {
            return response()->json(['error' => 'no_encontrado'], 404);
        }

        $esperado = (string) config('plataforma.interno.token');
        $recibido = (string) $request->bearerToken();

        // Un token vacío o corto en la configuración no habilita nada.
        if (strlen($esperado) < 32 || $recibido === '' || ! hash_equals($esperado, $recibido)) {
            return response()->json(['error' => 'no_autorizado'], 401);
        }

        return $next($request);
    }
}
