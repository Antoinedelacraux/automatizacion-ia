<?php

namespace App\Dominio\Reportes;

use App\Dominio\Parametros\ServicioParametros;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Cifras del monitor (CA-M04, CA-M05 y tarjetas de Inicio). Solo lectura y sin datos personales. Las pantallas del
 * panel deciden quién ve qué; aquí solo se calcula.
 */
class ServicioMonitor
{
    /** Tareas programadas que se muestran en Sistema (ADR-011, ADR-019). */
    public const TAREAS = ['seguimiento' => 'Seguimiento (cada 5 min)', 'consolidado' => 'Consolidado diario',
        'presupuesto' => 'Presupuesto de IA (cada 5 min)', 'mantenimiento' => 'Mantenimiento y retención',
        'recuperacion' => 'Recuperación de WhatsApp (cada 10 min)'];

    public function __construct(private readonly ServicioParametros $parametros) {}

    /** @param list<int> $fundos fundos visibles para el usuario */
    public function inicio(array $fundos): array
    {
        $hoy = CarbonImmutable::now('America/Lima')->startOfDay();
        $v = DB::table('transporte.viajes')->whereIn('fundo_id', $fundos)->selectRaw(
            "count(*) FILTER (WHERE estado = 'EN_TRANSITO') AS en_transito,
             count(*) FILTER (WHERE estado = 'LLEGADA_PENDIENTE') AS pendientes,
             count(*) FILTER (WHERE estado = 'CERRADO_AUTOMATICAMENTE' AND cerrado_en >= ?) AS cerrados_hoy,
             count(*) FILTER (WHERE estado = 'LLEGADA_CONFIRMADA' AND llegada_en >= ?) AS llegadas_hoy",
            [$hoy->toIso8601String(), $hoy->toIso8601String()])->first();

        return ['en_transito' => (int) $v->en_transito, 'pendientes' => (int) $v->pendientes,
            'cerrados_hoy' => (int) $v->cerrados_hoy, 'llegadas_hoy' => (int) $v->llegadas_hoy];
    }

    /** Mensajes de la cola que necesitan atención (fallidos e inciertos). */
    public function colaConProblemas(): int
    {
        return DB::table('notif.mensajes_salida')->whereIn('estado', ['fallido', 'incierto'])->count();
    }

    /** Gasto de IA del mes y su porcentaje del tope (tarjeta de Inicio, sin el resto del detalle). */
    public function gastoMes(): array
    {
        $mes = CarbonImmutable::now('America/Lima')->startOfMonth();
        $costo = round((float) DB::table('ia.llamadas')->where('created_at', '>=', $mes->toIso8601String())->sum('costo_usd'), 4);
        $tope = (float) $this->parametros->valor('ia.presupuesto.mensual_usd');

        return ['costo_usd' => $costo, 'uso_pct' => $tope > 0 ? round(100 * $costo / $tope, 1) : null];
    }

    /** B8 (QA 3.8): oculta secuencias largas de dígitos (teléfonos, JID) en textos libres de errores. */
    public static function enmascarar(string $texto): string
    {
        return (string) preg_replace('/\d{9,}/', '•••', $texto);
    }

    /** CA-M04: gasto y uso de la IA del día y del mes (hora de Lima) frente a los topes. */
    public function consumoIA(): array
    {
        $hoy = CarbonImmutable::now('America/Lima')->startOfDay();
        $mes = $hoy->startOfMonth();
        $periodo = function (CarbonImmutable $desde) {
            $f = DB::table('ia.llamadas')->where('created_at', '>=', $desde->toIso8601String())->selectRaw(
                'count(*) AS llamadas, count(*) FILTER (WHERE valido) AS validas, coalesce(sum(costo_usd), 0) AS costo,
                 coalesce(sum(input_tokens), 0) AS entrada, coalesce(sum(output_tokens), 0) AS salida,
                 coalesce(sum(cache_read_tokens), 0) AS cache_leida, coalesce(avg(latencia_ms), 0) AS latencia')->first();
            $entradaTotal = (int) $f->entrada + (int) $f->cache_leida;

            return ['llamadas' => (int) $f->llamadas, 'costo_usd' => round((float) $f->costo, 4),
                'validez_pct' => $f->llamadas > 0 ? round(100 * $f->validas / $f->llamadas, 1) : null,
                'tokens_entrada' => (int) $f->entrada, 'tokens_salida' => (int) $f->salida,
                'cache_pct' => $entradaTotal > 0 ? round(100 * $f->cache_leida / $entradaTotal, 1) : null,
                'latencia_ms' => (int) round((float) $f->latencia)];
        };
        $dia = $periodo($hoy);
        $mesDatos = $periodo($mes);
        $topeDia = (float) $this->parametros->valor('ia.presupuesto.diario_usd');
        $topeMes = (float) $this->parametros->valor('ia.presupuesto.mensual_usd');

        return [
            'modo' => config('plataforma.ai_mode') === 'live' ? 'live' : 'mock',
            'activa' => (bool) $this->parametros->valor('automatizacion.ia.activa'),
            'dia' => $dia + ['tope_usd' => $topeDia, 'uso_pct' => $topeDia > 0 ? round(100 * $dia['costo_usd'] / $topeDia, 1) : null],
            'mes' => $mesDatos + ['tope_usd' => $topeMes, 'uso_pct' => $topeMes > 0 ? round(100 * $mesDatos['costo_usd'] / $topeMes, 1) : null],
            'por_dia' => DB::table('ia.llamadas')->where('created_at', '>=', $hoy->subDays(13)->toIso8601String())
                ->selectRaw("(created_at AT TIME ZONE 'America/Lima')::date AS fecha, count(*) AS llamadas,
                             count(*) FILTER (WHERE valido) AS validas, coalesce(sum(costo_usd), 0) AS costo")
                ->groupByRaw('1')->orderByDesc('fecha')->get()
                ->map(fn ($r) => ['fecha' => CarbonImmutable::parse($r->fecha)->format('d/m/Y'), 'llamadas' => (int) $r->llamadas,
                    'validas' => (int) $r->validas, 'costo_usd' => round((float) $r->costo, 4)])->all(),
            'intenciones' => DB::table('ia.intenciones')->orderBy('codigo')
                ->get(['codigo', 'descripcion', 'activa', 'usa_ia'])->map(fn ($r) => (array) $r)->all(),
        ];
    }

    /** CA-M05: servicios, cola, última ejecución de cada tarea y errores recientes. */
    public function sistema(): array
    {
        try {
            DB::selectOne('SELECT 1');
            $bd = 'ok';
        } catch (\Throwable) {
            $bd = 'error';
        }
        $ultimas = [];
        foreach (self::TAREAS as $tarea => $nombre) {
            $t = DB::table('core.tareas_ejecuciones')->where('tarea', $tarea)->orderByDesc('iniciada_en')->first();
            $ok = DB::table('core.tareas_ejecuciones')->where('tarea', $tarea)->where('estado', 'ok')->max('iniciada_en');
            $ultimas[] = ['tarea' => $tarea, 'nombre' => $nombre, 'estado' => $t?->estado,
                'iniciada_en' => $t?->iniciada_en, 'ultima_ok' => $ok,
                'resumen' => $t?->resumen ? self::enmascarar((string) $t->resumen) : null];
        }
        $programador = $this->programadorActivo();
        $cola = DB::table('notif.mensajes_salida')->selectRaw(
            "count(*) FILTER (WHERE estado IN ('pendiente','reintentar')) AS pendientes,
             count(*) FILTER (WHERE estado = 'enviando') AS enviando,
             count(*) FILTER (WHERE estado = 'incierto') AS inciertos,
             count(*) FILTER (WHERE estado = 'fallido' AND created_at >= now() - interval '24 hours') AS fallidos_24h,
             min(programado_para) FILTER (WHERE estado IN ('pendiente','reintentar')) AS mas_antiguo")->first();

        return [
            'modos' => ['whatsapp' => (string) config('plataforma.whatsapp_mode'), 'ia' => (string) config('plataforma.ai_mode')],
            'servicios' => [
                ['nombre' => 'PostgreSQL', 'estado' => $bd, 'detalle' => $bd === 'ok' ? 'Conectado' : 'Sin conexión'],
                $this->sondear('n8n', (string) config('plataforma.salud.n8n'), $programador),
                $this->sondear('Evolution API', (string) config('plataforma.salud.evolution'), null),
            ],
            'cola' => ['pendientes' => (int) $cola->pendientes, 'enviando' => (int) $cola->enviando,
                'inciertos' => (int) $cola->inciertos, 'fallidos_24h' => (int) $cola->fallidos_24h,
                'mas_antiguo' => $cola->mas_antiguo],
            'tareas' => $ultimas,
            'errores' => DB::table('core.error_log')->orderByDesc('created_at')->limit(20)
                ->get(['created_at', 'origen', 'detalle_origen', 'error'])
                ->map(fn ($e) => ['created_at' => $e->created_at, 'origen' => $e->origen, 'detalle' => $e->detalle_origen,
                    'error' => self::enmascarar(mb_substr((string) $e->error, 0, 200))])->all(),
        ];
    }

    /** n8n llama al seguimiento cada 5 min: sin ejecuciones en 15 min (reloj de la BD), el programador no corre. */
    public function programadorActivo(): bool
    {
        return DB::table('core.tareas_ejecuciones')->where('tarea', 'seguimiento')
            ->where('iniciada_en', '>', DB::raw("now() - interval '15 minutes'"))->exists();
    }

    /** Sondeo HTTP corto (2 s) a la URL de salud de un servicio de la red interna de Docker. */
    private function sondear(string $nombre, string $url, ?bool $programador): array
    {
        if ($url === '') {
            return ['nombre' => $nombre, 'estado' => 'sin_configurar', 'detalle' => 'Sin URL de salud'];
        }
        try {
            $r = Http::connectTimeout(1)->timeout(2)->withoutRedirecting()->get($url);
            $estado = $r->successful() ? 'ok' : 'error';
            $detalle = $r->successful() ? 'Responde' : "HTTP {$r->status()}";
        } catch (\Throwable) {
            $estado = 'error';
            $detalle = 'No responde';
        }
        if ($programador === false) {
            $estado = $estado === 'ok' ? 'degradado' : $estado;
            $detalle .= ' · sin tareas programadas en 15 min';
        }

        return ['nombre' => $nombre, 'estado' => $estado, 'detalle' => $detalle];
    }
}
