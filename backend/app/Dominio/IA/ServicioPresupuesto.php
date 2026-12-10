<?php

namespace App\Dominio\IA;

use App\Dominio\Notificaciones\ServicioNotificaciones;
use App\Dominio\Parametros\ServicioParametros;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Tarea de presupuesto de la IA (RN-9.5, ADR-021). n8n la llama cada 5 min; es idempotente:
 * - avisa (sistema.alerta) una sola vez por mes y umbral de ia.alertas_pct (50, 80, 100 % del tope mensual) y una
 *   vez por día si se alcanzó el tope diario (este no apaga nada: ServicioIA::impedimento ya deja de llamar);
 * - al 100 % del tope mensual apaga automatizacion.ia.activa (auditado como «sistema»);
 * - en un mes nuevo, con ia.reactivar_cada_mes, la vuelve a encender solo si la apagó esta tarea y nadie la tocó después.
 * Sin interruptor propio: es una protección de costos. Una corrida a la vez (candado consultivo).
 */
class ServicioPresupuesto
{
    private const CANDADO = 731_003;

    private const CLAVE_IA = 'automatizacion.ia.activa';

    public function __construct(
        private readonly ServicioParametros $parametros,
        private readonly ServicioNotificaciones $notificaciones,
    ) {}

    /** @return array{estado:string, motivo?:string, resumen?:array<string,mixed>} */
    public function ejecutar(): array
    {
        if (! DB::selectOne('SELECT pg_try_advisory_lock(?) AS ok', [self::CANDADO])->ok) {
            return ['estado' => 'omitida', 'motivo' => 'otra_ejecucion_en_curso'];
        }
        $ejecucion = null;
        try {
            $ejecucion = (int) DB::table('core.tareas_ejecuciones')->insertGetId(['tarea' => 'presupuesto', 'estado' => 'en_curso']);
            $resumen = $this->revisar();
            DB::table('core.tareas_ejecuciones')->where('id', $ejecucion)->update([
                'estado' => 'ok', 'terminada_en' => DB::raw('clock_timestamp()'), 'resumen' => json_encode($resumen)]);

            return ['estado' => 'ok', 'resumen' => $resumen];
        } catch (\Throwable $e) {
            if ($ejecucion !== null) {
                DB::table('core.tareas_ejecuciones')->where('id', $ejecucion)->update([
                    'estado' => 'error', 'terminada_en' => DB::raw('clock_timestamp()'),
                    'resumen' => json_encode(['error' => $e::class])]);
            }
            throw $e;
        } finally {
            DB::select('SELECT pg_advisory_unlock(?)', [self::CANDADO]);
        }
    }

    /** @return array<string,mixed> */
    private function revisar(): array
    {
        $ahora = CarbonImmutable::now('America/Lima');
        $hoy = $ahora->startOfDay();
        $mes = $ahora->format('Y-m');
        // con zona explícita: el día y el mes son los de Lima, sea cual sea la zona de la sesión de PostgreSQL
        $gastoDia = (float) DB::table('ia.llamadas')->where('created_at', '>=', $hoy->toIso8601String())->sum('costo_usd');
        $gastoMes = (float) DB::table('ia.llamadas')->where('created_at', '>=', $hoy->startOfMonth()->toIso8601String())->sum('costo_usd');
        $topeDia = (float) $this->parametros->valor('ia.presupuesto.diario_usd');
        $topeMes = (float) $this->parametros->valor('ia.presupuesto.mensual_usd');
        // tope 0 = IA bloqueada (igual que ServicioIA::impedimento): cuenta como tope alcanzado
        $pct = $topeMes > 0 ? round($gastoMes / $topeMes * 100, 1) : 100.0;
        $resumen = ['mes' => $mes, 'gasto_mes_usd' => round($gastoMes, 4), 'gasto_dia_usd' => round($gastoDia, 4),
            'pct_mes' => $pct, 'alertas' => [], 'apagada' => null, 'reactivada' => false];

        $resumen['reactivada'] = $this->reactivarSiCorresponde($mes, $pct);
        $activa = (bool) $this->parametros->valor(self::CLAVE_IA);
        $alTope = $activa ? ' La IA se apaga hasta el próximo mes o hasta que subas el tope mensual.'
            : ' La IA ya estaba apagada; sigue así hasta el próximo mes o hasta que subas el tope mensual.';

        // Umbrales del tope mensual: una alerta por mes y umbral (la referencia evita repetirla en cada corrida)
        $umbrales = array_map('intval', (array) $this->parametros->valor('ia.alertas_pct'));
        sort($umbrales);
        foreach ($umbrales as $u) {
            if ($u > 0 && $pct >= $u) {
                $n = $this->notificaciones->difundir('sistema.alerta', null, "ia:presupuesto:{$mes}:{$u}", [
                    'titulo' => "Gasto de IA al {$u} % del tope mensual",
                    'detalle' => sprintf('Gastado en %s: USD %s de USD %s (%s %%).%s', $mes, $this->usd($gastoMes),
                        $this->usd($topeMes), $pct, $u >= 100 ? $alTope : ''),
                ]);
                if ($n > 0) {
                    $resumen['alertas'][] = "mes:{$u}";
                }
            }
        }
        if ($topeDia > 0 && $gastoDia >= $topeDia) {
            $fecha = $hoy->toDateString();
            if ($this->notificaciones->difundir('sistema.alerta', null, "ia:presupuesto_dia:{$fecha}", [
                'titulo' => 'Tope diario de IA alcanzado',
                'detalle' => sprintf('Gastado hoy: USD %s de USD %s. Hasta mañana los mensajes se interpretan sin IA.',
                    $this->usd($gastoDia), $this->usd($topeDia)),
            ]) > 0) {
                $resumen['alertas'][] = 'dia';
            }
        }

        // RN-9.5: al 100 % del tope mensual se apaga la IA
        if ($pct >= 100 && $activa) {
            $this->parametros->guardar(self::CLAVE_IA, false, [], null, 'sistema');
            $resumen['apagada'] = $mes;
        }

        return $resumen;
    }

    /**
     * Mes nuevo: se reactiva si la última vez la apagó esta tarea (en un mes anterior) y el parámetro no cambió después
     * (si alguien la apagó o encendió a mano desde el panel, se respeta).
     */
    private function reactivarSiCorresponde(string $mes, float $pct): bool
    {
        if ((bool) $this->parametros->valor(self::CLAVE_IA) || ! (bool) $this->parametros->valor('ia.reactivar_cada_mes')
            || $pct >= 100) {
            return false;
        }
        $apagado = DB::table('core.tareas_ejecuciones')->where('tarea', 'presupuesto')->where('estado', 'ok')
            ->whereRaw("resumen->>'apagada' IS NOT NULL")->orderByDesc('id')->first();
        if ($apagado === null || json_decode($apagado->resumen, true)['apagada'] >= $mes) {
            return false;
        }
        $intacta = DB::table('config.parametros as p')->where('p.clave', self::CLAVE_IA)
            ->whereNull('p.fundo_id')->whereNull('p.destino_id')->whereNull('p.ruta_id')->whereNull('p.updated_by')
            ->whereRaw('p.updated_at BETWEEN ?::timestamptz AND ?::timestamptz', [$apagado->iniciada_en, $apagado->terminada_en])
            ->exists();
        if (! $intacta) {
            return false;   // nadie la apagó por tope, o alguien la cambió a mano después
        }
        $this->parametros->guardar(self::CLAVE_IA, true, [], null, 'sistema');
        $this->notificaciones->difundir('sistema.alerta', null, "ia:reactivada:{$mes}", [
            'titulo' => 'IA reactivada',
            'detalle' => "Comenzó {$mes}: la IA, apagada por el tope mensual, vuelve a estar disponible.",
        ]);

        return true;
    }

    private function usd(float $v): string
    {
        return number_format($v, 2, ',', ' ');
    }
}
