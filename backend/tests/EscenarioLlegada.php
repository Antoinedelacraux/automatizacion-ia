<?php

namespace Tests;

use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/**
 * Llegadas y seguimiento (fase 3.7) sobre el escenario de salida: el conductor ficticio de la licencia F43099008
 * tiene número vinculado; las fotos son PNG mínimos generados en la prueba y se guardan en una carpeta temporal.
 */
trait EscenarioLlegada
{
    use EscenarioSalida;

    protected int $conductor;

    protected string $numeroConductor;

    protected string $carpetaMedia;

    /** PNG de 1×1 px; los bytes extra tras IEND cambian el SHA-256 sin dejar de ser PNG. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    protected function prepararLlegadas(): void
    {
        $this->prepararEscenario();
        $this->carpetaMedia = sys_get_temp_dir().'/ap-media-'.bin2hex(random_bytes(4));
        config(['plataforma.media_root' => $this->carpetaMedia]);
        $this->conductor = $this->crearPersona(['nombre' => 'Conductor Prueba']);
        $this->asignarRol($this->conductor, 'CONDUCTOR', $this->fundo);
        $this->numeroConductor = $this->numeroDe($this->crearIdentidad($this->conductor));
    }

    protected function limpiarMedia(): void
    {
        if (isset($this->carpetaMedia) && is_dir($this->carpetaMedia)) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->carpetaMedia, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $f) {
                $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
            }
            rmdir($this->carpetaMedia);
        }
    }

    /** Registra la salida del ejemplo (u otra placa/hora) y vincula su conductor al número de prueba. */
    protected function salida(string $placa = 'F9J-813', string $hora = '08:59'): object
    {
        $texto = str_replace(['F9J-813', 'HORA: 08:59'], [$placa, "HORA: {$hora}"], self::MENSAJE_EJEMPLO);
        $this->enviar($texto)->assertJson(['motivo' => 'registrado']);
        DB::table('transporte.conductores')->where('licencia', 'F43099008')->update(['persona_id' => $this->conductor]);

        return $this->viajePorPlaca(str_replace('-', '', $placa));
    }

    protected function png(): string
    {
        return base64_decode(self::PNG).random_bytes(8);
    }

    /** Mensaje con imagen (C2) como lo envía n8n. */
    protected function imagen(string $enviadoEn, ?string $numero = null): TestResponse
    {
        return $this->withServerVariables(['AP_VHOST' => 'interno'])->postJson('/interno/mensajes', [
            'canal' => 'whatsapp', 'instancia' => 'bot-prueba', 'provider_message_id' => 'IMG'.bin2hex(random_bytes(6)),
            'remitente' => ['tipo' => 'phone', 'id' => $numero ?? $this->numeroConductor, 'alt_id' => null],
            'tipo' => 'imagen', 'texto' => null, 'media' => ['mime' => 'image/png', 'bytes' => 100],
            'enviado_en' => CarbonImmutable::parse($enviadoEn, 'America/Lima')->toIso8601String(),
            'payload_crudo' => ['event' => 'messages.upsert'],
        ], ['Authorization' => "Bearer {$this->token}"]);
    }

    /** Sube la evidencia (C8) como lo hace el sub-workflow ap__medio_descargar. */
    protected function subir(int $inboundId, ?string $contenido = null, string $mime = 'image/png'): TestResponse
    {
        return $this->withServerVariables(['AP_VHOST' => 'interno'])->post('/interno/evidencias', [
            'inbound_message_id' => $inboundId, 'mime' => $mime,
            'archivo' => UploadedFile::fake()->createWithContent('foto.png', $contenido ?? $this->png()),
        ], ['Authorization' => "Bearer {$this->token}", 'Accept' => 'application/json']);
    }

    /** Foto completa: mensaje + descarga + subida. Hora del reloj = hora de envío salvo que se indique otra. */
    protected function foto(string $enviadoEn, ?string $contenido = null): TestResponse
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse($enviadoEn, 'America/Lima'));
        \Illuminate\Support\Carbon::setTestNow(CarbonImmutable::now());
        $m = $this->imagen($enviadoEn)->assertJson(['accion' => 'descargar_medio']);

        return $this->subir((int) $m['inbound_message_id'], $contenido);
    }

    protected function reloj(string $momento): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse($momento, 'America/Lima'));
        \Illuminate\Support\Carbon::setTestNow(CarbonImmutable::now());
    }

    protected function tarea(): TestResponse
    {
        return $this->withServerVariables(['AP_VHOST' => 'interno'])->postJson('/interno/tareas/seguimiento',
            ['ejecutada_en' => CarbonImmutable::now()->toIso8601String()], ['Authorization' => "Bearer {$this->token}"]);
    }

    protected function suscribir(int $persona, array $tipos): void
    {
        foreach ($tipos as $t) {
            DB::table('notif.suscripciones')->insert(['persona_id' => $persona, 'tipo_codigo' => $t, 'fundo_id' => null]);
        }
    }
}
