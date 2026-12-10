<?php

namespace App\Dominio\Viajes;

use App\Dominio\Notificaciones\ServicioNotificaciones;
use App\Dominio\Parametros\ServicioParametros;
use App\Dominio\Permisos\EvaluadorPermisos;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Registro de una salida (RN-2). Todo en una transacción (RN-2.7): código, viaje, lotes, historial CREAR,
 * cierre del viaje abierto de la misma placa, confirmación al registrador y una notificación por suscriptor.
 *
 * Devuelve un ResultadoOperacion (contrato C7) con resultado registrado | duplicado | rechazada.
 */
class ServicioRegistro
{
    public function __construct(
        private readonly EvaluadorPermisos $permisos,
        private readonly ServicioParametros $parametros,
        private readonly ServicioNotificaciones $notificaciones,
    ) {}

    /**
     * @param  array  $registro  RegistroViaje normalizado (NormalizadorSalida)
     * @param  array{persona_id:int, identidad_id:?int, mensaje_id:?int, texto:?string, canal:string}  $origen
     */
    public function registrar(array $registro, array $origen, array $advertencias = []): array
    {
        $personaId = $origen['persona_id'];

        // RN-2.1
        if (! $this->permisos->puede($personaId, 'viaje.registrar', $registro['fundo_id'])) {
            return $this->rechazo('SIN_PERMISO', "No tienes permiso para registrar salidas del fundo {$registro['fundo']}.");
        }

        $hash = self::contenidoHash($registro);
        $existente = DB::table('transporte.viajes')->where('contenido_hash', $hash)->first(['id', 'codigo']);
        if ($existente !== null) {
            return $this->duplicado($existente);   // RN-2.3
        }

        try {
            return DB::transaction(fn () => $this->crear($registro, $origen, $advertencias, $hash));
        } catch (UniqueConstraintViolationException $e) {
            // carrera: otro mensaje con el mismo contenido se registró a la vez
            $existente = DB::table('transporte.viajes')->where('contenido_hash', $hash)->first(['id', 'codigo']);
            if ($existente !== null) {
                return $this->duplicado($existente);
            }
            throw $e;
        }
    }

    /** Mismo contenido normalizado = mismo viaje (RN-2.3). No incluye datos del remitente ni del mensaje. */
    public static function contenidoHash(array $r): string
    {
        $lotes = array_map(fn ($l) => [$l['lote'], $l['variedad_id'], $l['jabas'], $l['parihuelas']], $r['lotes']);

        return hash('sha256', json_encode([
            $r['fundo_id'], $r['destino_id'], $r['placa'], $r['licencia'], $r['fecha_salida'],
            $r['ganchos'], $r['cobertores'], $lotes,
        ]));
    }

    private function crear(array $r, array $origen, array $advertencias, string $hash): array
    {
        $personaId = $origen['persona_id'];
        $salida = CarbonImmutable::parse($r['fecha_salida'])->setTimezone('America/Lima');
        $alertas = [];

        [$vehiculoId, $vehiculoNuevo] = $this->vehiculo($r);
        if ($vehiculoNuevo) {
            $alertas[] = ['Vehículo nuevo', "Se creó el vehículo {$r['placa_display']} al registrar una salida de {$r['fundo']}."];
        }
        [$conductorId, $conductorNuevo] = $this->conductor($r);
        if ($conductorNuevo) {
            $alertas[] = ['Conductor nuevo', "Se creó un conductor nuevo al registrar una salida de {$r['fundo']} (placa {$r['placa_display']}); vincula su número en el panel."];
        }

        // RN-2.5: un solo viaje abierto por vehículo
        $cerrado = $this->cerrarViajeAbierto($vehiculoId, $r, $origen);
        if ($cerrado === false) {
            return $this->rechazo('ESTADO_NO_PERMITE', "La placa {$r['placa_display']} tiene un viaje abierto con una salida igual o posterior; revisa la fecha y la hora o pide la corrección a un administrador.");
        }

        $seguimiento = $this->seguimiento((int) $r['fundo_id'], (int) $r['destino_id'], $salida);

        $codigo = $this->codigo($r['fundo_id'], $salida);
        $numeroDia = 1 + DB::table('transporte.viajes')->where('vehiculo_id', $vehiculoId)
            ->whereRaw("(fecha_salida AT TIME ZONE 'America/Lima')::date = ?::date", [$salida->toDateString()])->count();

        $viajeId = (string) DB::table('transporte.viajes')->insertGetId([
            'codigo' => $codigo,
            'fundo_id' => $r['fundo_id'], 'destino_id' => $r['destino_id'], 'ruta_id' => $seguimiento['ruta_id'],
            'vehiculo_id' => $vehiculoId, 'conductor_id' => $conductorId,
            'placa_informada' => $r['placa'], 'conductor_informado' => $r['conductor'],
            'licencia_informada' => $r['licencia'], 'marca_informada' => $r['marca'],
            'fecha_salida' => $r['fecha_salida'], 'numero_viaje_dia' => $numeroDia,
            'estado' => 'EN_TRANSITO',
            'ganchos' => $r['ganchos'], 'cobertores' => $r['cobertores'],
            'proximo_seguimiento_en' => $seguimiento['proximo'],   // RN-2.6
            'canal_origen' => $origen['canal'], 'interpretado_por' => $r['interpretado_por'],
            'contenido_hash' => $hash, 'registrado_por' => $personaId, 'mensaje_origen_id' => $origen['mensaje_id'],
            'advertencias' => json_encode($advertencias, JSON_UNESCAPED_UNICODE),
        ], 'id');

        foreach ($r['lotes'] as $l) {
            DB::table('transporte.viaje_lotes')->insert([
                'viaje_id' => $viajeId, 'orden' => $l['orden'], 'lote_codigo' => $l['lote'],
                'variedad_id' => $l['variedad_id'], 'jabas' => $l['jabas'], 'parihuelas' => $l['parihuelas'],
            ]);
        }

        $viaje = DB::table('transporte.viajes')->where('id', $viajeId)->first();
        DB::table('transporte.viaje_historial')->insert([
            'viaje_id' => $viajeId, 'version' => $viaje->version, 'accion' => 'CREAR',
            'valor_nuevo' => $codigo, 'actor_id' => $personaId, 'canal' => $origen['canal'],
            'mensaje_id' => $origen['mensaje_id'], 'mensaje_texto' => $origen['texto'],
        ]);

        $datos = DatosViaje::de($viajeId) + ['advertencias' => implode(' · ', $advertencias)];
        $encolados = 0;
        if ($origen['mensaje_id'] !== null) {
            $encolados += (int) $this->notificaciones->alActor('registro.confirmacion', $personaId, $origen['identidad_id'],
                "mensaje:{$origen['mensaje_id']}:registro.confirmacion", $datos, $viajeId);
        }
        $encolados += $this->notificaciones->difundir('viaje.salida', $r['fundo_id'], "viaje:{$viajeId}:v{$viaje->version}",
            $datos, $viajeId, $personaId);
        foreach ($alertas as [$titulo, $detalle]) {
            $encolados += $this->notificaciones->difundir('sistema.alerta', null, "viaje:{$viajeId}:alerta:".md5($titulo),
                ['titulo' => $titulo, 'detalle' => $detalle]);
        }

        return [
            'resultado' => 'registrado',
            'operacion_id' => null,
            'viaje' => ['id' => $viajeId, 'codigo' => $codigo, 'version' => (int) $viaje->version],
            'cambios' => [],
            'totales' => ['jabas' => (int) $viaje->total_jabas, 'parihuelas' => (int) $viaje->total_parihuelas],
            'errores' => [],
            'advertencias' => $advertencias,
            'viaje_cerrado' => $cerrado ?: null,
            'mensajes_encolados' => $encolados,
        ];
    }

    /**
     * Ruta y primer control del seguimiento (RN-2.6): salida + tiempo estimado (ruta o parámetro) + tolerancia.
     * También lo usan las correcciones que cambian la hora, el fundo o el destino.
     *
     * @return array{ruta_id: ?int, proximo: string}
     */
    public function seguimiento(int $fundoId, int $destinoId, CarbonImmutable $salida): array
    {
        $ruta = DB::table('transporte.rutas')->where('fundo_id', $fundoId)->where('destino_id', $destinoId)
            ->where('activo', true)->first();
        $estimado = $ruta->tiempo_estimado_min
            ?? (int) $this->parametros->valor('seguimiento.tiempo_estimado_min', $fundoId, $destinoId);
        $tolerancia = (int) $this->parametros->valor('seguimiento.tolerancia_min', $fundoId, $destinoId, $ruta?->id);

        return ['ruta_id' => $ruta === null ? null : (int) $ruta->id,
            'proximo' => $salida->addMinutes((int) $estimado + $tolerancia)->toIso8601String()];
    }

    /**
     * Vehículo por placa normalizada; si no existe se crea (alerta al administrador).
     *
     * @return array{0:int, 1:bool} [id, creado]
     */
    public function vehiculoPorPlaca(string $placa, string $placaDisplay, ?string $marca = null): array
    {
        return $this->vehiculo(['placa' => $placa, 'placa_display' => $placaDisplay, 'marca' => $marca]);
    }

    /** @return array{0:int, 1:bool} [id, creado] */
    public function conductorPorLicencia(string $nombre, string $licencia): array
    {
        return $this->conductor(['conductor' => $nombre, 'licencia' => $licencia]);
    }

    /** @return array{0:int, 1:bool} [id, creado] */
    private function vehiculo(array $r): array
    {
        $v = DB::table('transporte.vehiculos')->where('placa', $r['placa'])->lockForUpdate()->first();
        if ($v !== null) {
            if ($v->marca === null && $r['marca'] !== null) {
                DB::table('transporte.vehiculos')->where('id', $v->id)->update(['marca' => $r['marca']]);
            }

            return [(int) $v->id, false];
        }
        // insertOrIgnore: otro mensaje con la misma placa nueva puede llegar a la vez
        $creado = DB::table('transporte.vehiculos')->insertOrIgnore([
            'placa' => $r['placa'], 'placa_display' => $r['placa_display'], 'marca' => $r['marca'],
        ]) > 0;
        $id = DB::table('transporte.vehiculos')->where('placa', $r['placa'])->lockForUpdate()->value('id');

        return [(int) $id, $creado];
    }

    /** RN-2.4: el conductor se vincula por licencia normalizada; si no existe se crea sin número. */
    private function conductor(array $r): array
    {
        $c = DB::table('transporte.conductores')->where('licencia', $r['licencia'])->first();
        if ($c !== null) {
            return [(int) $c->id, false];
        }

        $creado = DB::table('transporte.conductores')->insertOrIgnore(['nombre' => $r['conductor'], 'licencia' => $r['licencia']]) > 0;

        return [(int) DB::table('transporte.conductores')->where('licencia', $r['licencia'])->value('id'), $creado];
    }

    /**
     * RN-2.5 / D-09: el viaje abierto de la misma placa queda CERRADO_AUTOMATICAMENTE sin hora de llegada.
     *
     * @return string|false|null código del viaje cerrado, false si no se permite cerrar, null si no había
     */
    private function cerrarViajeAbierto(int $vehiculoId, array $r, array $origen): string|false|null
    {
        $abierto = DB::table('transporte.viajes')->where('vehiculo_id', $vehiculoId)
            ->whereIn('estado', ['EN_TRANSITO', 'LLEGADA_PENDIENTE'])->lockForUpdate()->first();
        if ($abierto === null) {
            return null;
        }
        // una salida atrasada (hasta 48 h) no cierra un viaje más reciente de la misma placa
        if (CarbonImmutable::parse($abierto->fecha_salida)->greaterThanOrEqualTo(CarbonImmutable::parse($r['fecha_salida']))) {
            return false;
        }
        if (! $this->parametros->valor('viaje.nueva_salida_cierra_anterior', $r['fundo_id'])) {
            return false;
        }

        DB::table('transporte.viajes')->where('id', $abierto->id)->update([
            'estado' => 'CERRADO_AUTOMATICAMENTE', 'cierre_motivo' => 'nueva_salida_misma_placa',
            'cerrado_en' => DB::raw('now()'), 'proximo_seguimiento_en' => null,
        ]);
        DB::table('transporte.viaje_historial')->insert([
            'viaje_id' => $abierto->id, 'version' => $abierto->version + 1, 'accion' => 'CAMBIO_ESTADO',
            'campo' => 'estado', 'valor_anterior' => $abierto->estado, 'valor_nuevo' => 'CERRADO_AUTOMATICAMENTE',
            'actor_id' => null, 'canal' => 'sistema', 'mensaje_id' => $origen['mensaje_id'],
            'mensaje_texto' => 'Cierre por nueva salida de la misma placa',
        ]);

        return $abierto->codigo;
    }

    /** PRC-AAMMDD-NNN con contador por fundo y fecha de salida (Lima), sin colisiones. */
    private function codigo(int $fundoId, CarbonImmutable $salida): string
    {
        $fecha = $salida->toDateString();
        $n = DB::selectOne(
            'INSERT INTO transporte.contadores_viaje (fundo_id, fecha, ultimo) VALUES (?, ?, 1)
             ON CONFLICT (fundo_id, fecha) DO UPDATE SET ultimo = transporte.contadores_viaje.ultimo + 1
             RETURNING ultimo', [$fundoId, $fecha])->ultimo;
        $prefijo = DB::table('transporte.fundos')->where('id', $fundoId)->value('prefijo_viaje');

        return sprintf('%s-%s-%03d', $prefijo, $salida->format('ymd'), $n);
    }

    private function duplicado(object $viaje): array
    {
        return ['resultado' => 'duplicado', 'operacion_id' => null,
            'viaje' => ['id' => $viaje->id, 'codigo' => $viaje->codigo, 'version' => null],
            'cambios' => [], 'totales' => null, 'errores' => [], 'mensajes_encolados' => 0];
    }

    private function rechazo(string $codigo, string $detalle): array
    {
        return ['resultado' => 'rechazada', 'operacion_id' => null, 'viaje' => null, 'cambios' => [], 'totales' => null,
            'errores' => [['codigo' => $codigo, 'detalle' => $detalle]], 'mensajes_encolados' => 0];
    }
}
