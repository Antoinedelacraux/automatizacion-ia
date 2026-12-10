<?php

namespace App\Dominio\Operaciones;

use App\Dominio\Auditoria\Auditor;
use App\Dominio\Notificaciones\ServicioNotificaciones;
use App\Dominio\Parametros\ServicioParametros;
use App\Dominio\Permisos\EvaluadorPermisos;
use App\Dominio\Texto\Normalizador;
use App\Dominio\Viajes\DatosViaje;
use App\Dominio\Viajes\NormalizadorSalida;
use App\Dominio\Viajes\ServicioRegistro;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Ejecutor de operaciones sobre un viaje (RN-3, ADR-010, ADR-017): corrige campos y lotes y cancela viajes.
 * Lo usan WhatsApp (correcciones en lenguaje natural) y el panel, con las mismas reglas, historial y notificaciones.
 *
 * Flujo: proponer() valida permisos, estado y ventana; planificar() convierte las operaciones de la Interpretacion en
 * cambios concretos (valores normalizados, antes → después) o devuelve el dato que falta; si hace falta confirmación
 * la operación queda «esperando_confirmacion»; aplicar() la pasa a «aplicada» con una actualización condicional (un
 * «SÍ» doble no aplica dos veces), comprueba la versión del viaje (RN-3.13) y aplica todo o nada.
 */
class ServicioOperaciones
{
    public const CAMPOS_VIAJE = ['placa', 'conductor', 'licencia', 'marca', 'fundo', 'destino', 'fecha_salida',
        'hora_salida', 'ganchos', 'cobertores'];

    public const CAMPOS_LOTE = ['lote', 'variedad', 'jabas', 'parihuelas'];

    public const ETIQUETAS = [
        'placa' => 'Placa', 'conductor' => 'Conductor', 'licencia' => 'Licencia', 'marca' => 'Marca',
        'fundo' => 'Fundo', 'destino' => 'Destino', 'fecha_salida' => 'Fecha de salida', 'hora_salida' => 'Hora de salida',
        'ganchos' => 'Ganchos', 'cobertores' => 'Cobertores', 'lote' => 'Código de lote', 'variedad' => 'Variedad',
        'jabas' => 'Jabas', 'parihuelas' => 'Parihuelas', 'agregar_lote' => 'Lote nuevo', 'eliminar_lote' => 'Eliminar lote',
        'cancelar_viaje' => 'Estado',
    ];

    private const DESTRUCTIVAS = ['eliminar_lote', 'cancelar_viaje'];

    /** Margen para una hora de salida futura (relojes desfasados). */
    private const MARGEN_FUTURO_MIN = 10;

    public function __construct(
        private readonly EvaluadorPermisos $permisos,
        private readonly ServicioParametros $parametros,
        private readonly NormalizadorSalida $normalizador,
        private readonly ServicioRegistro $registro,
        private readonly ServicioNotificaciones $notificaciones,
        private readonly Auditor $auditor,
        private readonly ResolutorViaje $resolutor,
    ) {}

    /**
     * Prepara (y, si no hace falta confirmación, aplica) las operaciones sobre un viaje ya resuelto.
     *
     * @param  list<array>  $ops  operaciones de la Interpretacion (schema v2); admite «lote_id» (elegido en una conversación)
     * @param  array{actor_id:int, identidad_id?:?int, canal:string, mensaje_id?:?int, texto?:?string,
     *               interpretado_por:string, ip?:?string, version_base?:?int}  $origen
     * @return array{resultado:string}&array  resultado: falta | rechazada | confirmar | aplicada | conflicto
     */
    public function proponer(string $viajeId, string $intencion, array $ops, array $origen): array
    {
        return DB::transaction(function () use ($viajeId, $intencion, $ops, $origen) {
            $viaje = DB::table('transporte.viajes')->where('id', $viajeId)->lockForUpdate()->first();
            if ($viaje === null) {
                return ['resultado' => 'rechazada', 'codigo' => 'VIAJE_NO_EXISTE', 'detalle' => 'El viaje no existe.'];
            }
            $panel = $origen['canal'] === 'panel';
            if (isset($origen['version_base']) && (int) $origen['version_base'] !== (int) $viaje->version) {
                return $this->conflicto($viaje);
            }

            $error = $this->impedimento($viaje, $intencion, $ops, (int) $origen['actor_id'], $panel);
            if ($error !== null) {
                return $this->rechazar($viaje, $intencion, $ops, $origen, $error[0], $error[1]);
            }

            $plan = $this->planificar($viaje, $ops, (int) $origen['actor_id'], $panel);
            if (isset($plan['falta'])) {
                return ['resultado' => 'falta'] + $plan['falta'];
            }
            if (isset($plan['error'])) {
                return $this->rechazar($viaje, $intencion, $ops, $origen, $plan['error'][0], $plan['error'][1]);
            }
            if ($plan['cambios'] === []) {
                return $this->rechazar($viaje, $intencion, $ops, $origen, 'SIN_CAMBIOS',
                    "El viaje {$viaje->codigo} ya tiene esos datos; no hay nada que cambiar.");
            }

            $confirmar = ! $panel && ($this->requiereConfirmacion($ops, $origen['interpretado_por'], $plan['aviso'])
                || ($origen['confirmar'] ?? false));   // un valor escrito libremente en una respuesta se confirma
            $operacionId = (string) DB::table('transporte.operaciones')->insertGetId([
                'viaje_id' => $viaje->id, 'intencion' => $intencion,
                'plan' => json_encode(['cambios' => $plan['cambios'], 'texto' => $origen['texto'] ?? null], JSON_UNESCAPED_UNICODE),
                'estado' => $confirmar ? 'esperando_confirmacion' : 'propuesta',
                'version_base' => $viaje->version, 'actor_id' => $origen['actor_id'], 'canal' => $origen['canal'],
                'mensaje_id' => $origen['mensaje_id'] ?? null,
                'interpretado_por' => $origen['interpretado_por'],
            ], 'id');

            if ($confirmar) {
                return ['resultado' => 'confirmar', 'operacion_id' => $operacionId,
                    'datos' => DatosViaje::de($viaje->id) + ['cambios' => self::cambiosParaPlantilla($plan['cambios'])]];
            }

            return $this->aplicar($operacionId, $origen['identidad_id'] ?? null, $origen['ip'] ?? null);
        });
    }

    /**
     * Aplica una operación propuesta o en espera de confirmación (RN-3.12, RN-3.13): todo o nada.
     *
     * @return array{resultado:string}&array  aplicada | ya_procesada | conflicto
     */
    public function aplicar(string $operacionId, ?int $identidadId = null, ?string $ip = null): array
    {
        return DB::transaction(function () use ($operacionId, $identidadId, $ip) {
            $op = DB::selectOne(
                "UPDATE transporte.operaciones SET estado = 'aplicada', aplicada_en = now()
                  WHERE id = ? AND estado IN ('propuesta', 'esperando_confirmacion') RETURNING *", [$operacionId]);
            if ($op === null) {
                return ['resultado' => 'ya_procesada'];
            }
            $viaje = DB::table('transporte.viajes')->where('id', $op->viaje_id)->lockForUpdate()->first();
            if ((int) $viaje->version !== (int) $op->version_base) {
                DB::table('transporte.operaciones')->where('id', $operacionId)->update([
                    'estado' => 'conflicto', 'aplicada_en' => null,
                    'resultado' => json_encode(['version_actual' => (int) $viaje->version], JSON_UNESCAPED_UNICODE),
                ]);

                return $this->conflicto($viaje, $operacionId);
            }

            $plan = json_decode($op->plan, true);
            // M3 (QA 3.6): entre la propuesta y el «SÍ» pudo vencer la ventana, cambiar el permiso u ocuparse la placa
            $error = $this->impedimento($viaje, $op->intencion, array_map(fn ($c) => ['op' => $c['op']], $plan['cambios']),
                (int) $op->actor_id, $op->canal === 'panel') ?? $this->placaOcupada($viaje, $plan['cambios']);
            if ($error !== null) {
                DB::table('transporte.operaciones')->where('id', $operacionId)->update([
                    'estado' => 'rechazada', 'aplicada_en' => null,
                    'resultado' => json_encode(['codigo' => $error[0], 'detalle' => $error[1]], JSON_UNESCAPED_UNICODE),
                ]);
                $this->auditor->registrar('operacion.rechazada', 'viaje', $viaje->id, null,
                    ['operacion_id' => $operacionId, 'codigo' => $error[0], 'detalle' => $error[1]], (int) $op->actor_id, $op->canal, $ip);

                return ['resultado' => 'rechazada', 'operacion_id' => $operacionId, 'codigo' => $error[0], 'detalle' => $error[1]];
            }
            $historial = $this->ejecutar($viaje, $plan['cambios']);
            $version = (int) DB::table('transporte.viajes')->where('id', $viaje->id)->value('version');
            foreach ($historial as $h) {
                DB::table('transporte.viaje_historial')->insert($h + [
                    'viaje_id' => $viaje->id, 'version' => $version, 'operacion_id' => $operacionId,
                    'actor_id' => $op->actor_id, 'canal' => $op->canal, 'mensaje_id' => $op->mensaje_id,
                    'mensaje_texto' => $plan['texto'] ?? null,
                ]);
            }
            DB::table('transporte.operaciones')->where('id', $operacionId)->update([
                'resultado' => json_encode(['version' => $version, 'cambios' => count($plan['cambios'])], JSON_UNESCAPED_UNICODE),
            ]);
            if ($op->canal === 'panel') {
                $this->auditor->registrar($op->intencion === 'cancelar_viaje' ? 'viaje.cancelar' : 'viaje.corregir',
                    'viaje', $viaje->id, null, ['operacion_id' => $operacionId, 'cambios' => $plan['cambios']],
                    (int) $op->actor_id, 'panel', $ip);
            }

            $encolados = $this->notificar($op, $viaje, $plan['cambios'], $version, $identidadId);

            return ['resultado' => 'aplicada', 'operacion_id' => $operacionId,
                'viaje' => ['id' => $viaje->id, 'codigo' => $viaje->codigo, 'version' => $version],
                'cambios' => $plan['cambios'], 'mensajes_encolados' => $encolados];
        });
    }

    /** «NO» del usuario o una conversación reemplazada: la operación en espera queda rechazada sin cambios. */
    public function descartar(string $operacionId, string $motivo): bool
    {
        return DB::table('transporte.operaciones')->where('id', $operacionId)->where('estado', 'esperando_confirmacion')
            ->update(['estado' => 'rechazada', 'resultado' => json_encode(['motivo' => $motivo])]) > 0;
    }

    /**
     * Antes de reemplazar las conversaciones abiertas de una persona: su confirmación pendiente queda rechazada
     * (M5, QA 3.6), para que ninguna operación quede «esperando_confirmacion» sin conversación.
     */
    public function descartarAbiertas(int $personaId, string $motivo = 'reemplazada_por_otra_conversacion'): void
    {
        DB::update(<<<'SQL'
            UPDATE transporte.operaciones o SET estado = 'rechazada', resultado = jsonb_build_object('motivo', ?::text)
              FROM core.conversaciones c
             WHERE c.persona_id = ? AND c.tipo = 'confirmar_operaciones' AND c.estado = 'abierta'
               AND o.id::text = c.contexto->>'operacion_id' AND o.estado = 'esperando_confirmacion'
            SQL, [$motivo, $personaId]);
    }

    /** Conversaciones de confirmación vencidas (RN-4.2): sus operaciones pasan a «expirada». */
    public function expirarPendientes(int $personaId): void
    {
        DB::update(<<<'SQL'
            UPDATE transporte.operaciones o SET estado = 'expirada'
              FROM core.conversaciones c
             WHERE c.persona_id = ? AND c.tipo = 'confirmar_operaciones' AND c.estado = 'expirada'
               AND o.id::text = c.contexto->>'operacion_id' AND o.estado = 'esperando_confirmacion'
            SQL, [$personaId]);
    }

    /** Texto del resumen de cambios (difusión y respuesta al actor). */
    public static function detalle(array $cambios): string
    {
        return implode("\n", array_map(fn ($c) => '• '.$c['etiqueta'].($c['lote'] !== null && $c['op'] !== 'agregar_lote' ? " (lote {$c['lote']})" : '')
            .': '.($c['antes'] ?? '—').' → '.$c['despues'], $cambios));
    }

    /** @return list<array{numero:int, campo:string, lote:?string, antes:string, despues:string}> */
    public static function cambiosParaPlantilla(array $cambios): array
    {
        $n = 0;

        return array_map(function ($c) use (&$n) {
            return ['numero' => ++$n, 'campo' => $c['etiqueta'],
                'lote' => $c['op'] === 'agregar_lote' ? null : $c['lote'],
                'antes' => $c['antes'] ?? '—', 'despues' => $c['despues']];
        }, $cambios);
    }

    // ------------------------------------------------------------------ validación

    /** @return array{0:string, 1:string}|null [código, detalle] */
    private function impedimento(object $viaje, string $intencion, array $ops, int $actorId, bool $panel): ?array
    {
        $cancelar = $intencion === 'cancelar_viaje';
        $tieneCancelar = in_array('cancelar_viaje', array_column($ops, 'op'), true);
        if ($ops === [] || $cancelar !== $tieneCancelar || ($cancelar && count($ops) > 1)) {
            return ['DATOS_INVALIDOS', $cancelar || $tieneCancelar
                ? 'Envía la cancelación en un mensaje aparte, sin otros cambios.' : 'No encontré qué cambiar en el viaje.'];
        }
        $permiso = $cancelar ? 'viaje.cancelar' : 'viaje.corregir';
        if (! $this->permisos->puede($actorId, $permiso, (int) $viaje->fundo_id)) {
            return ['SIN_PERMISO', 'No tienes permiso para '.($cancelar ? 'cancelar' : 'corregir').' ese viaje.'];
        }
        if ($viaje->estado === 'CANCELADO') {
            return ['ESTADO_NO_PERMITE', "El viaje {$viaje->codigo} está cancelado; no se puede modificar."];
        }
        if ($cancelar && ! in_array($viaje->estado, ResolutorViaje::ABIERTOS, true)) {
            return ['ESTADO_NO_PERMITE', "El viaje {$viaje->codigo} ya está cerrado; solo se cancelan viajes en tránsito o con llegada pendiente."];
        }
        if (! $panel && ! $this->resolutor->dentroDeVentana($viaje)) {
            $h = (int) $this->parametros->valor('viaje.ventana_correccion_h', (int) $viaje->fundo_id);

            return ['FUERA_DE_VENTANA', "El viaje {$viaje->codigo} salió hace más de {$h} h; pide la corrección a un administrador en el panel."];
        }

        return null;
    }

    private function requiereConfirmacion(array $ops, string $interpretadoPor, bool $aviso): bool
    {
        $tipos = array_column($ops, 'op');
        if ($aviso || in_array('ajustar_cantidad_lote', $tipos, true) || in_array('cancelar_viaje', $tipos, true)) {
            return true;   // RN-3.6, RN-3.12 (ajuste no idempotente), RN-3.15
        }
        $destructiva = array_intersect($tipos, self::DESTRUCTIVAS) !== [];

        return match ((string) $this->parametros->valor('operaciones.confirmar')) {
            'siempre' => true,
            'solo_destructiva' => $destructiva,
            default => $interpretadoPor === 'ia' || count($ops) > 1 || $destructiva,   // ia_multiple_o_destructiva
        };
    }

    /**
     * Convierte las operaciones en cambios concretos sobre una copia del viaje (cada operación ve el resultado de
     * las anteriores).
     *
     * @return array{cambios:list<array>, aviso:bool}|array{falta:array}|array{error:array{0:string,1:string}}
     */
    private function planificar(object $viaje, array $ops, int $actorId, bool $panel = false): array
    {
        $salida = CarbonImmutable::parse($viaje->fecha_salida)->setTimezone('America/Lima');
        $estado = [
            'placa' => DB::table('transporte.vehiculos')->where('id', $viaje->vehiculo_id)->value('placa_display'),
            'conductor' => $viaje->conductor_informado, 'licencia' => $viaje->licencia_informada,
            'marca' => $viaje->marca_informada,
            'fundo' => DB::table('transporte.fundos')->where('id', $viaje->fundo_id)->value('codigo'),
            'destino' => DB::table('transporte.destinos')->where('id', $viaje->destino_id)->value('codigo'),
            'salida' => $salida, 'ganchos' => (int) $viaje->ganchos, 'cobertores' => (int) $viaje->cobertores,
        ];
        $lotes = DB::table('transporte.viaje_lotes as l')->join('transporte.variedades as va', 'va.id', '=', 'l.variedad_id')
            ->where('l.viaje_id', $viaje->id)->where('l.eliminado', false)->orderBy('l.orden')
            ->get(['l.id', 'l.lote_codigo as lote', 'l.variedad_id', 'va.nombre as variedad', 'l.jabas', 'l.parihuelas'])
            ->map(fn ($l) => ['id' => (int) $l->id, 'lote' => $l->lote, 'variedad_id' => (int) $l->variedad_id,
                'variedad' => $l->variedad, 'jabas' => (int) $l->jabas, 'parihuelas' => (int) $l->parihuelas])
            ->keyBy(fn ($l) => 'id'.$l['id'])->all();

        $cambios = [];
        $aviso = false;
        $nuevos = 0;
        foreach ($ops as $i => $op) {
            $r = match ($op['op']) {
                'fijar_campo' => $this->fijarCampo($i, $op, $viaje, $estado, $actorId, $panel),
                'fijar_campo_lote' => $this->fijarCampoLote($i, $op, $lotes),
                'ajustar_cantidad_lote' => $this->ajustarLote($i, $op, $lotes),
                'agregar_lote' => $this->agregarLote($i, $op, $lotes, $nuevos),
                'eliminar_lote' => $this->eliminarLote($i, $op, $lotes),
                'cancelar_viaje' => $this->cancelar($i, $op, $viaje),
                default => ['error' => ['DATOS_INVALIDOS', 'Operación desconocida.']],
            };
            if (isset($r['falta']) || isset($r['error'])) {
                return $r;
            }
            $aviso = $aviso || ($r['aviso'] ?? false);
            array_push($cambios, ...$r['cambios']);
        }

        return ['cambios' => $cambios, 'aviso' => $aviso];
    }

    private function falta(int $i, string $campo, string $pregunta, array $opciones = []): array
    {
        return ['falta' => ['indice' => $i, 'campo' => $campo, 'pregunta' => $pregunta, 'opciones' => $opciones]];
    }

    private function cambio(string $op, string $campo, ?string $antes, string $despues, mixed $valor, ?array $lote = null): array
    {
        return ['op' => $op, 'campo' => $campo, 'etiqueta' => self::ETIQUETAS[$campo] ?? $campo,
            'lote_id' => $lote['id'] ?? null, 'lote' => $lote['lote'] ?? null,
            'antes' => $antes, 'despues' => $despues, 'valor' => $valor];
    }

    private function fijarCampo(int $i, array $op, object $viaje, array &$estado, int $actorId, bool $panel = false): array
    {
        $campo = $op['campo'];
        $v = $op['valor_nuevo'] === null ? null : trim((string) $op['valor_nuevo']);
        if (! in_array($campo, self::CAMPOS_VIAJE, true)) {
            return ['error' => ['DATOS_INVALIDOS', 'No sé qué dato del viaje cambiar.']];
        }
        $aviso = false;

        switch ($campo) {
            case 'placa':
                if ($v === null || $v === '') {
                    return $this->falta($i, 'valor_nuevo', '¿Cuál es la placa correcta?');
                }
                if (! Normalizador::placaValida($v)) {
                    return $this->falta($i, 'valor_nuevo', "«{$v}» no es una placa válida. ¿Cuál es la placa correcta?");
                }
                $placa = Normalizador::placa($v);
                if ($placa === Normalizador::placa((string) $estado['placa'])) {
                    return ['cambios' => []];
                }
                $otro = DB::table('transporte.viajes as vi')->join('transporte.vehiculos as ve', 've.id', '=', 'vi.vehiculo_id')
                    ->where('ve.placa', $placa)->whereIn('vi.estado', ResolutorViaje::ABIERTOS)->where('vi.id', '<>', $viaje->id)
                    ->value('vi.codigo');
                if ($otro !== null) {
                    return ['error' => ['ESTADO_NO_PERMITE', 'La placa '.Normalizador::placaDisplay($placa)." ya tiene un viaje abierto ({$otro})."]];
                }
                $aviso = $this->anteriorDistinto($op, fn ($a) => Normalizador::placa($a) !== Normalizador::placa((string) $estado['placa']));
                $antes = $estado['placa'];
                $estado['placa'] = Normalizador::placaDisplay($placa);

                return ['aviso' => $aviso, 'cambios' => [$this->cambio('fijar_campo', 'placa', $this->conAviso($antes, $op, $aviso),
                    $estado['placa'], ['placa' => $placa, 'display' => $estado['placa']])]];

            case 'conductor':
                if ($v === null || $v === '') {
                    return $this->falta($i, 'valor_nuevo', '¿Quién es el nuevo conductor? Envía nombre y licencia.');
                }
                [$nombre, $licencia] = ($op['solo_nombre'] ?? false) ? [$v, null] : self::nombreYLicencia($v);
                if (mb_strlen($nombre) > 120) {
                    return $this->falta($i, 'valor_nuevo', 'El nombre es demasiado largo. ¿Quién es el nuevo conductor?');
                }
                if (mb_strlen($nombre) < 3) {
                    return $this->falta($i, 'valor_nuevo', '¿Cuál es el nombre del nuevo conductor? Envía nombre y licencia.');
                }
                $nombre = Normalizador::nombre($nombre);
                $cambios = [];
                if (Normalizador::clave($nombre) !== Normalizador::clave((string) $estado['conductor'])) {
                    $cambios[] = $this->cambio('fijar_campo', 'conductor', $estado['conductor'], $nombre, $nombre);
                    $estado['conductor'] = $nombre;
                }
                if ($licencia !== null && $licencia !== $estado['licencia']) {
                    $cambios[] = $this->cambio('fijar_campo', 'licencia', $estado['licencia'], $licencia, $licencia);
                    $estado['licencia'] = $licencia;
                }

                return ['cambios' => $cambios];

            case 'licencia':
                $lic = Normalizador::licencia((string) $v);
                if (strlen($lic) < 5) {
                    return $this->falta($i, 'valor_nuevo', '¿Cuál es la licencia correcta?');
                }
                if ($lic === $estado['licencia']) {
                    return ['cambios' => []];
                }
                $antes = $estado['licencia'];
                $estado['licencia'] = $lic;

                return ['cambios' => [$this->cambio('fijar_campo', 'licencia', $antes, $lic, $lic)]];

            case 'marca':
                if ($v === null || $v === '') {
                    return $this->falta($i, 'valor_nuevo', '¿Cuál es la marca correcta?');
                }
                $marca = Normalizador::clave($v);
                if (mb_strlen($marca) > 40) {
                    return $this->falta($i, 'valor_nuevo', 'La marca es demasiado larga. ¿Cuál es la marca correcta?');
                }
                if ($marca === $estado['marca']) {
                    return ['cambios' => []];
                }
                $antes = $estado['marca'];
                $estado['marca'] = $marca;

                return ['cambios' => [$this->cambio('fijar_campo', 'marca', $antes, $marca, $marca)]];

            case 'fundo':
            case 'destino':
                if ($v === null || $v === '') {
                    return $this->falta($i, 'valor_nuevo', "¿Cuál es el {$campo} correcto?");
                }
                $fila = $this->normalizador->buscar($campo === 'fundo' ? 'transporte.fundos' : 'transporte.destinos', $v);
                if ($fila === null) {
                    return $this->falta($i, 'valor_nuevo', "No reconozco el {$campo} «{$v}». ¿Cuál es el {$campo} correcto?");
                }
                if ($fila->codigo === $estado[$campo]) {
                    return ['cambios' => []];
                }
                if ($campo === 'fundo' && ! $this->permisos->puede($actorId, 'viaje.corregir', (int) $fila->id)) {
                    return ['error' => ['SIN_PERMISO', "No tienes permiso para mover viajes al fundo {$fila->codigo} (RN-3.9)."]];
                }
                $antes = $estado[$campo];
                $estado[$campo] = $fila->codigo;

                return ['cambios' => [$this->cambio('fijar_campo', $campo, $antes, $fila->codigo, (int) $fila->id)]];

            case 'fecha_salida':
            case 'hora_salida':
                $nueva = null;
                if ($v !== null && $campo === 'fecha_salida' && ($f = Normalizador::fecha($v)) !== null) {
                    $nueva = CarbonImmutable::parse($f.' '.$estado['salida']->format('H:i'), 'America/Lima');
                } elseif ($v !== null && $campo === 'hora_salida' && ($h = Normalizador::hora($v)) !== null) {
                    $nueva = $estado['salida']->setTimeFromTimeString($h);
                }
                if ($nueva === null) {
                    return $this->falta($i, 'valor_nuevo', $campo === 'fecha_salida'
                        ? '¿Cuál es la fecha de salida correcta? (dd/mm/aaaa)' : '¿Cuál es la hora de salida correcta? (HH:MM)');
                }
                if ($nueva->greaterThan(CarbonImmutable::now()->addMinutes(self::MARGEN_FUTURO_MIN))) {
                    return ['error' => ['FECHA_INVALIDA', 'La salida no puede quedar en el futuro ('.$nueva->format('d/m/Y H:i').').']];
                }
                // A3 (QA 3.6): por WhatsApp la salida no se lleva más atrás que la ventana desde el registro
                $h = (int) $this->parametros->valor('viaje.ventana_correccion_h', (int) $viaje->fundo_id);
                if (! $panel && $nueva->lessThan(ResolutorViaje::inicioVentana($viaje)->subHours($h))) {
                    return ['error' => ['FECHA_INVALIDA', 'Ese cambio de salida es demasiado grande para WhatsApp; pídelo a un administrador en el panel.']];
                }
                if ($viaje->llegada_en !== null && $nueva->greaterThanOrEqualTo(CarbonImmutable::parse($viaje->llegada_en))) {
                    return ['error' => ['FECHA_INVALIDA', 'La salida no puede quedar después de la llegada registrada.']];
                }
                if ($nueva->equalTo($estado['salida'])) {
                    return ['cambios' => []];
                }
                $formato = $campo === 'fecha_salida' ? 'd/m/Y' : 'H:i';
                $antes = $estado['salida']->format($formato);
                $estado['salida'] = $nueva;

                return ['cambios' => [$this->cambio('fijar_campo', $campo, $antes, $nueva->format($formato), $nueva->toIso8601String())]];

            default:   // ganchos, cobertores
                $n = $v === null ? null : Normalizador::entero($v);
                if ($n === null) {
                    return $this->falta($i, 'valor_nuevo', "¿Cuántos {$campo} son?");
                }
                if ($n === $estado[$campo]) {
                    return ['cambios' => []];
                }
                $antes = (string) $estado[$campo];
                $estado[$campo] = $n;

                return ['cambios' => [$this->cambio('fijar_campo', $campo, $antes, (string) $n, $n)]];
        }
    }

    /** Lote de la operación (RN-3.5): por id elegido, por código entre los vigentes o el único lote; si no, se pregunta. */
    private function lote(int $i, array $op, array $lotes): array
    {
        if (($op['lote_id'] ?? null) !== null) {
            $l = $lotes['id'.(int) $op['lote_id']] ?? null;

            return $l === null ? ['error' => ['LOTE_NO_EXISTE', 'Ese lote ya no está en el viaje.']] : ['lote' => $l];
        }
        if ($op['lote'] !== null && trim($op['lote']) !== '') {
            $iguales = array_values(array_filter($lotes, fn ($l) => Normalizador::clave($l['lote']) === Normalizador::clave($op['lote'])));
            if ($iguales === []) {
                $codigos = implode(', ', array_column($lotes, 'lote'));

                return ['error' => ['LOTE_NO_EXISTE', "El viaje no tiene el lote {$op['lote']} (lotes: {$codigos})."]];
            }
            if (count($iguales) === 1) {
                return ['lote' => $iguales[0]];
            }
            $candidatos = $iguales;
        } else {
            if (count($lotes) === 1) {
                return ['lote' => array_values($lotes)[0]];
            }
            $candidatos = array_values($lotes);
        }

        $opciones = [];
        foreach ($candidatos as $n => $l) {
            $opciones[] = ['numero' => $n + 1, 'texto' => "{$l['lote']} · {$l['variedad']} · {$l['jabas']} jabas", 'lote_id' => $l['id'], 'lote' => $l['lote']];
        }

        return $this->falta($i, 'lote', '¿De qué lote? Responde con el número o el código.', $opciones);
    }

    private function fijarCampoLote(int $i, array $op, array &$lotes): array
    {
        if (! in_array($op['campo'], self::CAMPOS_LOTE, true)) {
            return ['error' => ['DATOS_INVALIDOS', 'No sé qué dato del lote cambiar.']];
        }
        $r = $this->lote($i, $op, $lotes);
        if (! isset($r['lote'])) {
            return $r;
        }
        $l = $r['lote'];
        $k = 'id'.$l['id'];
        $campo = $op['campo'];
        $v = $op['valor_nuevo'] === null ? null : trim((string) $op['valor_nuevo']);
        $etiqueta = mb_strtolower(self::ETIQUETAS[$campo]);
        if ($v === null || $v === '') {
            return $this->falta($i, 'valor_nuevo', "¿Cuál es el valor correcto de {$etiqueta} del lote {$l['lote']}?");
        }

        if ($campo === 'jabas' || $campo === 'parihuelas') {
            $n = Normalizador::entero($v);
            if ($n === null) {
                return $this->falta($i, 'valor_nuevo', "¿Cuántas {$campo} tiene el lote {$l['lote']}?");
            }
            if ($n === $l[$campo]) {
                return ['cambios' => []];
            }
            // RN-3.6: el valor anterior mencionado no coincide con la BD → se avisa y se pide confirmación
            $aviso = $this->anteriorDistinto($op, fn ($a) => Normalizador::entero($a) !== $l[$campo]);
            $lotes[$k][$campo] = $n;

            return ['aviso' => $aviso, 'cambios' => [$this->cambio('fijar_campo_lote', $campo,
                $this->conAviso((string) $l[$campo], $op, $aviso), (string) $n, $n, $l)]];
        }
        if ($campo === 'variedad') {
            $var = $this->normalizador->buscar('transporte.variedades', $v, true);
            if ($var === null) {
                return $this->falta($i, 'valor_nuevo', "No reconozco la variedad «{$v}». ¿Cuál es la variedad correcta?");
            }
            if ((int) $var->id === $l['variedad_id']) {
                return ['cambios' => []];
            }
            $lotes[$k]['variedad_id'] = (int) $var->id;
            $lotes[$k]['variedad'] = $var->nombre;

            return ['cambios' => [$this->cambio('fijar_campo_lote', 'variedad', $l['variedad'], $var->nombre, (int) $var->id, $l)]];
        }
        // código del lote
        $codigo = Normalizador::clave($v);
        if (! self::codigoLoteValido($codigo)) {
            return $this->falta($i, 'valor_nuevo', "«{$v}» no parece un código de lote. ¿Cuál es el código correcto?");
        }
        if ($codigo === Normalizador::clave($l['lote'])) {
            return ['cambios' => []];
        }
        $lotes[$k]['lote'] = $codigo;

        return ['cambios' => [$this->cambio('fijar_campo_lote', 'lote', $l['lote'], $codigo, $codigo, $l)]];
    }

    private function ajustarLote(int $i, array $op, array &$lotes): array
    {
        if (! in_array($op['campo'], ['jabas', 'parihuelas'], true)) {
            return ['error' => ['DATOS_INVALIDOS', 'Solo se pueden sumar o quitar jabas o parihuelas.']];
        }
        $r = $this->lote($i, $op, $lotes);
        if (! isset($r['lote'])) {
            return $r;
        }
        $l = $r['lote'];
        $campo = $op['campo'];
        if ($op['delta'] === null || (int) $op['delta'] === 0) {
            return $this->falta($i, 'delta', "¿Cuántas {$campo} sumo al lote {$l['lote']}? (usa - para quitar, p. ej. -2)");
        }
        $nuevo = $l[$campo] + (int) $op['delta'];
        if ($nuevo < 0) {
            return ['error' => ['CANTIDAD_NEGATIVA', "El lote {$l['lote']} tiene {$l[$campo]} {$campo}; no se pueden quitar ".abs((int) $op['delta']).'.']];
        }
        $lotes['id'.$l['id']][$campo] = $nuevo;

        return ['cambios' => [$this->cambio('ajustar_cantidad_lote', $campo, (string) $l[$campo], (string) $nuevo, $nuevo, $l)]];
    }

    private function agregarLote(int $i, array $op, array &$lotes, int &$nuevos): array
    {
        $ln = ($op['lote_nuevo'] ?? null) ?: ['lote' => null, 'variedad' => null, 'jabas' => null, 'parihuelas' => null];
        $faltan = array_keys(array_filter(['lote' => $ln['lote'] ?? null, 'variedad' => $ln['variedad'] ?? null,
            'jabas' => $ln['jabas'] ?? null, 'parihuelas' => $ln['parihuelas'] ?? null], fn ($v) => $v === null || $v === ''));
        if (count($faltan) === 4) {
            return $this->falta($i, 'lote_nuevo', 'Envía el lote nuevo: lote, variedad, jabas y parihuelas (p. ej. «H9 AUTUMN CRISP 50 1»).');
        }
        if (count($faltan) > 1) {
            return $this->falta($i, 'lote_nuevo', 'Para el lote nuevo falta: '.implode(', ', $faltan).'. Envíalo completo: lote, variedad, jabas y parihuelas.');
        }
        if (count($faltan) === 1) {   // CA-N09: solo se pregunta lo que falta
            $f = $faltan[0];
            $pregunta = match ($f) {
                'lote' => '¿Cuál es el código del lote nuevo?',
                'variedad' => "¿Cuál es la variedad del lote {$ln['lote']}?",
                default => "¿Cuántas {$f} tiene el lote {$ln['lote']}?",
            };

            return $this->falta($i, "lote_nuevo.{$f}", $pregunta);
        }
        $var = $this->normalizador->buscar('transporte.variedades', (string) $ln['variedad'], true);
        if ($var === null) {
            return $this->falta($i, 'lote_nuevo.variedad', "No reconozco la variedad «{$ln['variedad']}». ¿Cuál es la variedad del lote {$ln['lote']}?");
        }
        $jabas = is_int($ln['jabas']) ? $ln['jabas'] : Normalizador::entero((string) $ln['jabas']);
        $parihuelas = is_int($ln['parihuelas']) ? $ln['parihuelas'] : Normalizador::entero((string) $ln['parihuelas']);
        if ($jabas === null || $jabas < 0) {
            return $this->falta($i, 'lote_nuevo.jabas', "¿Cuántas jabas tiene el lote {$ln['lote']}?");
        }
        if ($parihuelas === null || $parihuelas < 0) {
            return $this->falta($i, 'lote_nuevo.parihuelas', "¿Cuántas parihuelas tiene el lote {$ln['lote']}?");
        }
        $codigo = Normalizador::clave((string) $ln['lote']);
        if (! self::codigoLoteValido($codigo)) {
            return $this->falta($i, 'lote_nuevo.lote', "«{$ln['lote']}» no parece un código de lote. ¿Cuál es el código del lote nuevo?");
        }
        $nuevo = ['id' => null, 'lote' => $codigo, 'variedad_id' => (int) $var->id, 'variedad' => $var->nombre,
            'jabas' => $jabas, 'parihuelas' => $parihuelas];
        $lotes['nuevo'.(++$nuevos)] = $nuevo;

        return ['cambios' => [$this->cambio('agregar_lote', 'agregar_lote', null,
            "{$codigo} · {$var->nombre} · {$jabas} jabas · {$parihuelas} parihuelas", $nuevo, $nuevo)]];
    }

    private function eliminarLote(int $i, array $op, array &$lotes): array
    {
        $r = $this->lote($i, $op, $lotes);
        if (! isset($r['lote'])) {
            return $r;
        }
        $l = $r['lote'];
        if (count($lotes) <= 1) {
            return ['error' => ['SIN_LOTES', "No se puede eliminar el lote {$l['lote']}: el viaje se quedaría sin lotes."]];
        }
        if ($l['id'] === null) {
            return ['error' => ['DATOS_INVALIDOS', 'No se puede eliminar un lote que se agrega en el mismo mensaje.']];
        }
        unset($lotes['id'.$l['id']]);

        return ['cambios' => [$this->cambio('eliminar_lote', 'eliminar_lote',
            "{$l['lote']} · {$l['variedad']} · {$l['jabas']} jabas · {$l['parihuelas']} parihuelas", 'eliminado', null, $l)]];
    }

    private function cancelar(int $i, array $op, object $viaje): array
    {
        $motivo = trim((string) ($op['motivo'] ?? ''));
        if (mb_strlen($motivo) < 3) {
            return $this->falta($i, 'motivo', "¿Por qué se cancela el viaje {$viaje->codigo}? Envía el motivo.");
        }

        return ['cambios' => [$this->cambio('cancelar_viaje', 'cancelar_viaje', DatosViaje::ESTADOS[$viaje->estado] ?? $viaje->estado,
            'Cancelado ('.mb_substr($motivo, 0, 200).')', mb_substr($motivo, 0, 500))]];
    }

    private function anteriorDistinto(array $op, callable $distinto): bool
    {
        $a = $op['valor_anterior'] ?? null;

        return $a !== null && trim((string) $a) !== '' && $distinto(trim((string) $a));
    }

    private function conAviso(?string $antes, array $op, bool $aviso): ?string
    {
        return $aviso ? "{$antes} (indicaste {$op['valor_anterior']})" : $antes;
    }

    /** Código de lote: sin espacios, hasta 20 caracteres (H5, L-12, 3B). */
    public static function codigoLoteValido(string $codigo): bool
    {
        return (bool) preg_match('/^[A-Z0-9][A-Z0-9\-_.\/]{0,19}$/u', $codigo);
    }

    /** M3: la placa nueva no puede tener ya un viaje abierto (también lo impide un índice único de la BD). */
    private function placaOcupada(object $viaje, array $cambios): ?array
    {
        foreach ($cambios as $c) {
            if ($c['op'] === 'fijar_campo' && $c['campo'] === 'placa' && in_array($viaje->estado, ResolutorViaje::ABIERTOS, true)) {
                $otro = DB::table('transporte.viajes as vi')->join('transporte.vehiculos as ve', 've.id', '=', 'vi.vehiculo_id')
                    ->where('ve.placa', $c['valor']['placa'])->whereIn('vi.estado', ResolutorViaje::ABIERTOS)
                    ->where('vi.id', '<>', $viaje->id)->exists();
                if ($otro) {
                    return ['ESTADO_NO_PERMITE', "La placa {$c['valor']['display']} ya tiene un viaje abierto."];
                }
            }
        }

        return null;
    }

    /** «Juan Pérez Q12345678» / «Juan Pérez, licencia Q12345678» → [nombre, licencia normalizada|null]. */
    public static function nombreYLicencia(string $texto): array
    {
        if (preg_match('/^(.*?)[\s,;]+(?:lic(?:encia)?\.?:?\s*)?([A-Za-z]?\d[\dA-Za-z\-]{4,})\s*$/u', trim($texto), $m)) {
            return [trim($m[1], " ,;"), Normalizador::licencia($m[2])];
        }

        return [trim($texto), null];
    }

    // ------------------------------------------------------------------ ejecución

    /**
     * Aplica los cambios en la BD (dentro de la transacción de aplicar) y devuelve las filas de historial.
     *
     * @return list<array>
     */
    private function ejecutar(object $viaje, array $cambios): array
    {
        $upd = [];
        $historial = [];
        $conductorCambia = false;
        $salidaCambia = false;
        foreach ($cambios as $c) {
            $h = ['lote_id' => $c['lote_id'], 'lote_codigo' => $c['lote'], 'campo' => $c['campo'],
                'valor_anterior' => $c['antes'], 'valor_nuevo' => $c['despues']];
            switch ($c['op']) {
                case 'fijar_campo':
                    $h['accion'] = 'EDITAR_CAMPO';
                    match ($c['campo']) {
                        'placa' => $upd += ['vehiculo_id' => $this->registro->vehiculoPorPlaca($c['valor']['placa'], $c['valor']['display'])[0],
                            'placa_informada' => $c['valor']['placa']],
                        'conductor' => $upd['conductor_informado'] = $c['valor'],
                        'licencia' => $upd['licencia_informada'] = $c['valor'],
                        'marca' => $upd['marca_informada'] = $c['valor'],
                        'fundo' => $upd['fundo_id'] = $c['valor'],
                        'destino' => $upd['destino_id'] = $c['valor'],
                        'fecha_salida', 'hora_salida' => $upd['fecha_salida'] = $c['valor'],
                        'ganchos' => $upd['ganchos'] = $c['valor'],
                        'cobertores' => $upd['cobertores'] = $c['valor'],
                    };
                    $conductorCambia = $conductorCambia || in_array($c['campo'], ['conductor', 'licencia'], true);
                    $salidaCambia = $salidaCambia || in_array($c['campo'], ['fundo', 'destino', 'fecha_salida', 'hora_salida'], true);
                    break;
                case 'fijar_campo_lote':
                case 'ajustar_cantidad_lote':
                    $h['accion'] = 'EDITAR_LOTE';
                    $col = ['lote' => 'lote_codigo', 'variedad' => 'variedad_id', 'jabas' => 'jabas', 'parihuelas' => 'parihuelas'][$c['campo']];
                    DB::table('transporte.viaje_lotes')->where('id', $c['lote_id'])->update([$col => $c['valor'], 'updated_at' => DB::raw('now()')]);
                    break;
                case 'agregar_lote':
                    $h['accion'] = 'AGREGAR_LOTE';
                    $h['campo'] = null;
                    $orden = 1 + (int) DB::table('transporte.viaje_lotes')->where('viaje_id', $viaje->id)->max('orden');
                    $h['lote_id'] = (int) DB::table('transporte.viaje_lotes')->insertGetId([
                        'viaje_id' => $viaje->id, 'orden' => $orden, 'lote_codigo' => $c['valor']['lote'],
                        'variedad_id' => $c['valor']['variedad_id'], 'jabas' => $c['valor']['jabas'],
                        'parihuelas' => $c['valor']['parihuelas'],
                    ]);
                    break;
                case 'eliminar_lote':
                    $h['accion'] = 'ELIMINAR_LOTE';
                    $h['campo'] = null;
                    DB::table('transporte.viaje_lotes')->where('id', $c['lote_id'])->update(['eliminado' => true, 'updated_at' => DB::raw('now()')]);
                    break;
                case 'cancelar_viaje':
                    $h['accion'] = 'CANCELAR';
                    $h['campo'] = 'estado';
                    $h['valor_anterior'] = $viaje->estado;
                    $h['valor_nuevo'] = 'CANCELADO';
                    $upd += ['estado' => 'CANCELADO', 'cierre_motivo' => 'cancelacion', 'cerrado_en' => DB::raw('now()'),
                        'proximo_seguimiento_en' => null];
                    break;
            }
            $historial[] = $h;
        }

        if ($conductorCambia) {
            $nombre = $upd['conductor_informado'] ?? $viaje->conductor_informado;
            $licencia = $upd['licencia_informada'] ?? $viaje->licencia_informada;
            if ($licencia !== null && strlen($licencia) >= 5) {   // RN-2.4: el conductor se vincula por licencia
                $upd['conductor_id'] = $this->registro->conductorPorLicencia($nombre, $licencia)[0];
            }
        }
        if ($salidaCambia && in_array($viaje->estado, ResolutorViaje::ABIERTOS, true) && ! isset($upd['estado'])) {
            // RN-2.6: el seguimiento se recalcula con la nueva salida, fundo o destino
            $s = $this->registro->seguimiento((int) ($upd['fundo_id'] ?? $viaje->fundo_id), (int) ($upd['destino_id'] ?? $viaje->destino_id),
                CarbonImmutable::parse($upd['fecha_salida'] ?? $viaje->fecha_salida)->setTimezone('America/Lima'));
            $upd['ruta_id'] = $s['ruta_id'];
            if ($viaje->estado === 'EN_TRANSITO') {
                $upd['proximo_seguimiento_en'] = $s['proximo'];
            }
        } elseif (isset($upd['fundo_id']) || isset($upd['destino_id'])) {
            $upd['ruta_id'] = DB::table('transporte.rutas')->where('fundo_id', $upd['fundo_id'] ?? $viaje->fundo_id)
                ->where('destino_id', $upd['destino_id'] ?? $viaje->destino_id)->where('activo', true)->value('id');
        }
        // A2 (QA 3.6): siempre se actualiza el viaje para que la versión suba (el disparador de totales no se activa
        // al cambiar solo el código o la variedad de un lote): bloqueo optimista, dedupe y historial por versión
        DB::table('transporte.viajes')->where('id', $viaje->id)->update($upd + ['updated_at' => DB::raw('now()')]);

        return $historial;
    }

    /** RN-3.14: una notificación por suscriptor con todos los cambios; el autor recibe el resultado (si es WhatsApp). */
    private function notificar(object $op, object $viaje, array $cambios, int $version, ?int $identidadId): int
    {
        $datos = DatosViaje::de($viaje->id);
        $actor = (string) DB::table('iam.personas')->where('id', $op->actor_id)->value('nombre');
        $actual = DB::table('transporte.viajes')->where('id', $viaje->id)->first(['fundo_id']);
        $fundos = array_unique([(int) $actual->fundo_id, (int) $viaje->fundo_id]);
        $n = 0;

        if ($op->intencion === 'cancelar_viaje') {
            $motivo = (string) $cambios[0]['valor'];
            foreach ($fundos as $f) {
                $n += $this->notificaciones->difundir('viaje.cancelacion', $f, "viaje:{$viaje->id}:cancelacion",
                    $datos + ['motivo' => $motivo, 'cancelado_por' => $actor], $viaje->id, (int) $op->actor_id);
            }
            $resultado = "❌ Viaje {$viaje->codigo} cancelado.";
        } else {
            $detalle = self::detalle($cambios);
            $lista = array_map(fn ($c) => ['campo' => $c['etiqueta'], 'lote' => $c['lote'], 'antes' => $c['antes'] ?? '—',
                'despues' => $c['despues']], $cambios);
            foreach ($fundos as $f) {
                $n += $this->notificaciones->difundir('viaje.correccion', $f, "viaje:{$viaje->id}:v{$version}",
                    $datos + ['cambios' => $lista, 'detalle_cambios' => $detalle, 'corregido_por' => $actor],
                    $viaje->id, (int) $op->actor_id);
            }
            $resultado = "✅ Cambios aplicados:\n{$detalle}\n📊 Jabas: {$datos['total_jabas']} · Parihuelas: {$datos['total_parihuelas']}";
        }

        if ($op->canal === 'whatsapp') {
            $n += (int) $this->notificaciones->alActor('operacion.resultado', (int) $op->actor_id, $identidadId,
                "operacion:{$op->id}:resultado", ['resultado' => $resultado, 'codigo_viaje' => $viaje->codigo], $viaje->id);
        }

        return $n;
    }

    // ------------------------------------------------------------------ resultados

    private function rechazar(object $viaje, string $intencion, array $ops, array $origen, string $codigo, string $detalle): array
    {
        // CA-N14: el rechazo queda registrado (operación «rechazada» y auditoría)
        $id = (string) DB::table('transporte.operaciones')->insertGetId([
            'viaje_id' => $viaje->id, 'intencion' => $intencion,
            'plan' => json_encode(['operaciones' => $ops, 'texto' => $origen['texto'] ?? null], JSON_UNESCAPED_UNICODE),
            'estado' => 'rechazada', 'version_base' => $viaje->version, 'actor_id' => $origen['actor_id'],
            'canal' => $origen['canal'], 'mensaje_id' => $origen['mensaje_id'] ?? null,
            'interpretado_por' => $origen['interpretado_por'],
            'resultado' => json_encode(['codigo' => $codigo, 'detalle' => $detalle], JSON_UNESCAPED_UNICODE),
        ], 'id');
        $this->auditor->registrar('operacion.rechazada', 'viaje', $viaje->id, null,
            ['operacion_id' => $id, 'codigo' => $codigo, 'detalle' => $detalle, 'operaciones' => $ops],
            (int) $origen['actor_id'], $origen['canal'], $origen['ip'] ?? null);

        return ['resultado' => 'rechazada', 'operacion_id' => $id, 'codigo' => $codigo, 'detalle' => $detalle];
    }

    private function conflicto(object $viaje, ?string $operacionId = null): array
    {
        $d = DatosViaje::de($viaje->id);
        $lotes = implode("\n", array_map(fn ($l) => "• {$l['lote']} · {$l['variedad']} · {$l['jabas']} jabas · {$l['parihuelas']} parihuelas", $d['lotes']));

        return ['resultado' => 'conflicto', 'operacion_id' => $operacionId, 'codigo' => 'CONFLICTO',
            'detalle' => "⚠️ El viaje {$d['codigo_viaje']} cambió mientras tanto; no apliqué nada. Estado actual:\n"
                ."🚘 {$d['placa']} · {$d['fundo']} → {$d['destino']} · {$d['fecha_salida']} {$d['hora_salida']}\n{$lotes}\n"
                .'Si aún hace falta, envía la corrección de nuevo.'];
    }
}
