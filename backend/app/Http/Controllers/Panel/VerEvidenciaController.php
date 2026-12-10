<?php

namespace App\Http\Controllers\Panel;

use App\Dominio\Auditoria\Auditor;
use App\Dominio\Llegadas\ServicioLlegadas;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Muestra una foto de evidencia (CA-L08): el archivo vive fuera de la carpeta pública; se sirve solo a usuarios del
 * panel con permiso sobre el fundo del viaje (o, si aún no tiene viaje, con `viaje.regularizar` sobre el viaje que
 * se está regularizando) y cada consulta queda en la auditoría.
 */
class VerEvidenciaController
{
    public function __construct(private readonly ServicioLlegadas $llegadas, private readonly Auditor $auditor) {}

    public function __invoke(Request $request, string $evidencia): Response
    {
        $usuario = $request->user();
        abort_if($usuario === null || ! $usuario->activo || $usuario->persona_id === null, 403);
        abort_unless($usuario->canAccessPanel(Filament::getPanel('panel')), 403);   // M6 (QA 3.7)
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $evidencia) === 1, 404);
        $e = DB::table('transporte.evidencias')->where('id', $evidencia)->first();
        abort_if($e === null, 404);
        $viaje = $request->query('viaje');
        $contexto = is_string($viaje) && preg_match('/^[0-9a-f-]{36}$/i', $viaje) === 1
            ? DB::table('transporte.viajes')->where('id', $viaje)->first() : null;
        abort_unless($this->llegadas->puedeVer((int) $usuario->persona_id, $e, $contexto), 403);
        // ADR-023: la foto se borró por retención; la evidencia (viaje, hora, hash) sigue en el panel
        abort_if($e->archivo_purgado_en !== null, 410, 'La foto se eliminó por la política de retención.');

        $base = realpath((string) config('plataforma.media_root'));
        $ruta = $base === false ? false : realpath($base.'/'.$e->archivo_ruta);
        abort_if($ruta === false || ! str_starts_with($ruta, $base.DIRECTORY_SEPARATOR), 404);

        $this->auditor->registrar('evidencia.ver', 'evidencia', $e->id, null, ['viaje_id' => $e->viaje_id ?? $contexto?->id],
            (int) $usuario->persona_id, 'panel', $request->ip());

        return response()->file($ruta, [
            'Content-Type' => $e->mime, 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",   // B8 (QA 3.7)
            'Content-Disposition' => 'inline; filename="evidencia.'.(ServicioLlegadas::MIMES[$e->mime] ?? 'jpg').'"',
        ]);
    }
}
