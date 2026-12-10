@php
    $hora = fn ($t) => $t === null ? '—' : \Carbon\CarbonImmutable::parse($t)->setTimezone('America/Lima')->format('d/m/Y H:i:s');
    $insignia = fn ($e) => match ($e) { 'ok' => ['#16a34a', 'OK'], 'degradado' => ['#d97706', 'Degradado'],
        'omitida' => ['#6b7280', 'Omitida'], 'en_curso' => ['#2563eb', 'En curso'], null => ['#6b7280', 'Sin ejecuciones'],
        'sin_configurar' => ['#6b7280', 'Sin configurar'], default => ['#dc2626', 'Error'] };
@endphp
<x-filament-panels::page>
    <p class="text-sm text-gray-600 dark:text-gray-400">
        WhatsApp: <strong>{{ $s['modos']['whatsapp'] }}</strong> · IA: <strong>{{ $s['modos']['ia'] }}</strong>.
        Evolution API se instala en la fase 3.10: mientras tanto aparece sin respuesta.
    </p>

    <x-filament::section heading="Servicios">
        <table class="w-full text-sm">
            <tbody>
            @foreach ($s['servicios'] as $sv)
                @php([$c, $t] = $insignia($sv['estado']))
                <tr><td>{{ $sv['nombre'] }}</td><td style="color: {{ $c }}"><strong>{{ $t }}</strong></td><td>{{ $sv['detalle'] }}</td></tr>
            @endforeach
            </tbody>
        </table>
    </x-filament::section>

    <x-filament::section heading="Cola de salida">
        <p class="text-sm">
            Pendientes: <strong>{{ $s['cola']['pendientes'] }}</strong> · Enviando: {{ $s['cola']['enviando'] }}
            · Inciertos: <strong @if ($s['cola']['inciertos'] > 0) style="color:#d97706" @endif>{{ $s['cola']['inciertos'] }}</strong>
            · Fallidos (24 h): <strong @if ($s['cola']['fallidos_24h'] > 0) style="color:#dc2626" @endif>{{ $s['cola']['fallidos_24h'] }}</strong>
            · Pendiente más antiguo: {{ $hora($s['cola']['mas_antiguo']) }}
        </p>
    </x-filament::section>

    <x-filament::section heading="Tareas programadas">
        <table class="w-full text-sm">
            <thead><tr class="text-left"><th>Tarea</th><th>Última ejecución</th><th>Estado</th><th>Última correcta</th><th>Resumen</th></tr></thead>
            <tbody>
            @foreach ($s['tareas'] as $t)
                @php([$c, $txt] = $insignia($t['estado']))
                <tr>
                    <td>{{ $t['nombre'] }}</td><td>{{ $hora($t['iniciada_en']) }}</td>
                    <td style="color: {{ $c }}"><strong>{{ $txt }}</strong></td><td>{{ $hora($t['ultima_ok']) }}</td>
                    <td><code class="text-xs">{{ $t['resumen'] ?? '—' }}</code></td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </x-filament::section>

    <x-filament::section heading="Errores recientes">
        @if ($s['errores'] === [])
            <p class="text-sm text-gray-500">Sin errores registrados.</p>
        @else
            <table class="w-full text-sm">
                <thead><tr class="text-left"><th>Fecha</th><th>Origen</th><th>Error</th></tr></thead>
                <tbody>
                @foreach ($s['errores'] as $e)
                    <tr><td style="white-space:nowrap">{{ $hora($e['created_at']) }}</td><td>{{ $e['origen'] }}@if ($e['detalle']) · {{ $e['detalle'] }}@endif</td><td>{{ $e['error'] }}</td></tr>
                @endforeach
                </tbody>
            </table>
        @endif
    </x-filament::section>
</x-filament-panels::page>
