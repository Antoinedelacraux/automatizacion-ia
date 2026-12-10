<?php

namespace App\Dominio\Operaciones;

use App\Dominio\Parametros\ServicioParametros;
use App\Dominio\Texto\Normalizador;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Resolución de la referencia al viaje (RN-3.3), en este orden:
 * código explícito → placa (viajes abiertos; si no hay, cerrados dentro de la ventana de corrección) →
 * «ese viaje» = el último viaje registrado o corregido por la persona en los últimos 30 min →
 * el único viaje abierto registrado por la persona.
 * Devuelve los candidatos; quien llama decide (0 → se informa, 1 → se usa, 2+ → opciones; RN-3.4).
 */
class ResolutorViaje
{
    public const ABIERTOS = ['EN_TRANSITO', 'LLEGADA_PENDIENTE'];

    private const MINUTOS_CONTEXTO = 30;

    public function __construct(private readonly ServicioParametros $parametros) {}

    /**
     * @param  array{tipo:string, valor:?string}|null  $referencia
     * @return list<object> filas de transporte.viajes (más reciente primero)
     */
    public function candidatos(?array $referencia, int $personaId): array
    {
        $tipo = $referencia['tipo'] ?? 'contexto';
        $valor = trim((string) ($referencia['valor'] ?? ''));

        if ($tipo === 'codigo' && $valor !== '') {
            return DB::table('transporte.viajes')->where('codigo', Normalizador::clave($valor))->get()->all();
        }

        if ($tipo === 'placa' && $valor !== '') {
            return $this->porPlaca($valor);
        }

        return $this->porContexto($personaId);
    }

    /** Código con el formato de los viajes (PRC-261128-007). */
    public static function esCodigo(string $texto): bool
    {
        return (bool) preg_match('/^[A-Z]{2,5}-\d{6}-\d{3}$/', Normalizador::clave($texto));
    }

    /** @return list<object> */
    public function porPlaca(string $placa): array
    {
        $p = Normalizador::placa($placa);
        if ($p === '') {
            return [];
        }
        $base = fn () => DB::table('transporte.viajes as v')
            ->join('transporte.vehiculos as ve', 've.id', '=', 'v.vehiculo_id')
            ->where(fn ($q) => $q->where('ve.placa', $p)->orWhere('v.placa_informada', $p))
            ->select('v.*')->orderByDesc('v.fecha_salida');

        $abiertos = $base()->whereIn('v.estado', self::ABIERTOS)->get()->all();
        if ($abiertos !== []) {
            return $abiertos;
        }
        // cerrados (no cancelados) dentro de la ventana de corrección de su fundo
        $maxHoras = (int) $this->parametros->valor('viaje.ventana_correccion_h');
        $desde = CarbonImmutable::now()->subHours(max($maxHoras, 720));   // filtro amplio; el exacto va por fundo

        return array_values(array_filter(
            $base()->whereNotIn('v.estado', [...self::ABIERTOS, 'CANCELADO'])->where('v.fecha_salida', '>=', $desde)->get()->all(),
            fn ($v) => $this->dentroDeVentana($v)));
    }

    /** @return list<object> */
    private function porContexto(int $personaId): array
    {
        // «ese viaje»: lo último que la persona registró o corrigió en los últimos 30 min (reloj de la BD, como created_at)
        $reciente = DB::selectOne(<<<'SQL'
            SELECT viaje_id FROM (
                SELECT id AS viaje_id, created_at AS en, 0 AS prioridad, extract(epoch FROM fecha_salida) AS desempate
                  FROM transporte.viajes
                 WHERE registrado_por = ? AND created_at >= now() - make_interval(mins => ?)
                UNION ALL
                SELECT viaje_id, created_at, 1, id FROM transporte.viaje_historial
                 WHERE actor_id = ? AND accion <> 'CREAR' AND created_at >= now() - make_interval(mins => ?)
            ) t ORDER BY en DESC, prioridad DESC, desempate DESC LIMIT 1
            SQL, [$personaId, self::MINUTOS_CONTEXTO, $personaId, self::MINUTOS_CONTEXTO]);
        if ($reciente !== null) {
            return DB::table('transporte.viajes')->where('id', $reciente->viaje_id)->get()->all();
        }

        // el único viaje abierto que registró; con varios, se ofrecen como opciones
        return DB::table('transporte.viajes')->where('registrado_por', $personaId)->whereIn('estado', self::ABIERTOS)
            ->orderByDesc('fecha_salida')->get()->all();
    }

    /**
     * RN-3.10: la ventana de corrección por WhatsApp (parámetro por fundo) se cuenta desde la salida, pero nunca después
     * del registro: corregir la hora de salida no la reinicia (A3, QA 3.6).
     */
    public function dentroDeVentana(object $viaje): bool
    {
        $horas = (int) $this->parametros->valor('viaje.ventana_correccion_h', (int) $viaje->fundo_id);

        return self::inicioVentana($viaje)->addHours($horas)->greaterThanOrEqualTo(CarbonImmutable::now());
    }

    public static function inicioVentana(object $viaje): CarbonImmutable
    {
        $salida = CarbonImmutable::parse($viaje->fecha_salida);
        $registro = CarbonImmutable::parse($viaje->created_at);

        return $salida->lessThan($registro) ? $salida : $registro;
    }
}
