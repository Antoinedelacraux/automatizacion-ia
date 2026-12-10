<?php

namespace App\Dominio\Reportes;

use App\Dominio\Notificaciones\ServicioNotificaciones;
use App\Dominio\Parametros\ServicioParametros;
use App\Dominio\Permisos\EvaluadorPermisos;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Consolidado diario (CA-M06, ADR-019). n8n llama la tarea cada 5 min junto con el seguimiento; el backend decide:
 * solo a partir de `consolidado.hora` (hora de Lima) y una sola vez por día (ejecución «ok» con esa fecha, candado y
 * clave de idempotencia `consolidado:<fecha>:<fundo o todos>` por persona, RN-8.4). Las cifras salen de la vista
 * reporting.consolidado_diario. Cada suscriptor recibe solo los fundos sobre los que tiene el permiso:
 * suscripción a todos → un mensaje con sus fundos; suscripción a fundos concretos → un mensaje por fundo.
 */
class ServicioConsolidado
{
    private const CANDADO = 731_002;

    private const TIPO = 'reporte.consolidado';

    public function __construct(
        private readonly ServicioParametros $parametros,
        private readonly ServicioNotificaciones $notificaciones,
        private readonly EvaluadorPermisos $permisos,
    ) {}

    /** @return array{estado:string, motivo?:string, resumen?:array} */
    public function ejecutar(): array
    {
        if (! (bool) $this->parametros->valor('automatizacion.consolidado.activa')) {
            return ['estado' => 'omitida', 'motivo' => 'automatizacion_desactivada'];
        }
        $ahora = CarbonImmutable::now('America/Lima');
        [$h, $m] = array_map('intval', explode(':', (string) $this->parametros->valor('consolidado.hora')) + [1 => 0]);
        if ($ahora->lessThan($ahora->setTime($h, $m))) {
            return ['estado' => 'omitida', 'motivo' => 'antes_de_la_hora'];
        }
        $fecha = $ahora->toDateString();
        if ($this->enviado($fecha)) {
            return ['estado' => 'omitida', 'motivo' => 'ya_enviado'];
        }
        if (! DB::selectOne('SELECT pg_try_advisory_lock(?) AS ok', [self::CANDADO])->ok) {
            return ['estado' => 'omitida', 'motivo' => 'otra_ejecucion_en_curso'];
        }
        $ejecucion = null;
        try {
            if ($this->enviado($fecha)) {   // otra ejecución terminó mientras esperábamos el candado
                return ['estado' => 'omitida', 'motivo' => 'ya_enviado'];
            }
            $ejecucion = (int) DB::table('core.tareas_ejecuciones')->insertGetId(['tarea' => 'consolidado', 'estado' => 'en_curso']);
            $resumen = ['fecha' => $fecha] + $this->enviar($fecha);
            DB::table('core.tareas_ejecuciones')->where('id', $ejecucion)->update([
                'estado' => 'ok', 'terminada_en' => DB::raw('clock_timestamp()'), 'resumen' => json_encode($resumen)]);

            return ['estado' => 'ok', 'resumen' => $resumen];
        } catch (\Throwable $e) {
            if ($ejecucion !== null) {
                DB::table('core.tareas_ejecuciones')->where('id', $ejecucion)->update([
                    'estado' => 'error', 'terminada_en' => DB::raw('clock_timestamp()'),
                    'resumen' => json_encode(['fecha' => $fecha, 'error' => $e::class])]);   // sin el mensaje: puede llevar datos
            }
            throw $e;
        } finally {
            DB::select('SELECT pg_advisory_unlock(?)', [self::CANDADO]);
        }
    }

    /**
     * Cifras de un día por fundo (también para el panel).
     *
     * @param  list<string>|null  $fundos  códigos de fundo; null = todos
     */
    public function cifras(string $fecha, ?array $fundos = null, ?\Illuminate\Support\Collection $delDia = null): array
    {
        // B2 (QA 3.8): en la tarea las filas del día se leen una sola vez y aquí solo se filtran
        $filas = ($delDia ?? $this->filasDelDia($fecha))
            ->when($fundos !== null, fn ($c) => $c->whereIn('fundo', $fundos))->sortBy('fundo')->values();
        $suma = fn (string $c) => (int) $filas->sum($c);

        return [
            'fecha' => CarbonImmutable::parse($fecha)->format('d/m/Y'),
            'total_viajes' => $this->numero($suma('viajes')),
            'total_jabas' => $this->numero($suma('jabas')),
            'total_parihuelas' => $this->numero($suma('parihuelas')),
            'llegadas' => $this->numero($suma('llegadas')),
            'sin_llegada' => $this->numero($suma('cerrados_sin_llegada')),
            'en_curso' => $this->numero($suma('en_curso')),
            'fundos' => $filas->map(fn ($f) => ['fundo' => $f->fundo, 'viajes' => $this->numero((int) $f->viajes),
                'jabas' => $this->numero((int) $f->jabas), 'parihuelas' => $this->numero((int) $f->parihuelas),
                'llegadas' => $this->numero((int) $f->llegadas)])->values()->all(),
        ];
    }

    private function filasDelDia(string $fecha): \Illuminate\Support\Collection
    {
        return DB::table('reporting.consolidado_diario')->where('fecha', $fecha)->get();
    }

    private function enviado(string $fecha): bool
    {
        return DB::table('core.tareas_ejecuciones')->where('tarea', 'consolidado')->where('estado', 'ok')
            ->whereRaw("resumen->>'fecha' = ?", [$fecha])->exists();
    }

    /** @return array{destinatarios:int, mensajes:int, fallidos:int} */
    private function enviar(string $fecha): array
    {
        $delDia = $this->filasDelDia($fecha);
        $permiso = DB::table('notif.tipos')->where('codigo', self::TIPO)->value('permiso_requerido');
        $codigos = DB::table('transporte.fundos')->pluck('codigo', 'id')->all();
        $suscripciones = DB::table('notif.suscripciones as s')->join('iam.personas as p', 'p.id', '=', 's.persona_id')
            ->where('s.tipo_codigo', self::TIPO)->where('s.activa', true)->where('p.activo', true)
            ->get(['s.persona_id', 's.fundo_id'])->groupBy('persona_id');

        $destinatarios = 0;
        $mensajes = 0;
        $fallidos = 0;
        foreach ($suscripciones as $personaId => $subs) {
            $personaId = (int) $personaId;
            $puede = fn (int $f) => $permiso === null || $this->permisos->puede($personaId, $permiso, $f);
            $envios = [];
            if ($subs->contains(fn ($s) => $s->fundo_id === null)) {
                $suyos = array_values(array_filter(array_keys($codigos), $puede));
                if ($suyos !== []) {
                    $envios["consolidado:{$fecha}:todos"] = array_map(fn ($f) => $codigos[$f], $suyos);
                }
            } else {
                foreach ($subs as $s) {
                    if (isset($codigos[$s->fundo_id]) && $puede((int) $s->fundo_id)) {
                        $envios["consolidado:{$fecha}:{$codigos[$s->fundo_id]}"] = [$codigos[$s->fundo_id]];
                    }
                }
            }
            $alguno = false;
            foreach ($envios as $referencia => $fundos) {
                // M4 (QA 3.8): un destinatario con problemas (p. ej. su plantilla) no deja sin consolidado al resto
                try {
                    if ($this->notificaciones->alActor(self::TIPO, $personaId, null, $referencia, $this->cifras($fecha, $fundos, $delDia))) {
                        $mensajes++;
                        $alguno = true;
                    }
                } catch (\Throwable $e) {
                    $fallidos++;
                    DB::table('core.error_log')->insert(['origen' => 'backend', 'detalle_origen' => 'consolidado',
                        'error' => mb_substr("persona {$personaId}, {$referencia}: ".$e::class, 0, 300)]);
                }
            }
            $destinatarios += $alguno ? 1 : 0;
        }

        return ['destinatarios' => $destinatarios, 'mensajes' => $mensajes, 'fallidos' => $fallidos];
    }

    private function numero(int $n): string
    {
        return number_format($n, 0, ',', ' ');
    }
}
