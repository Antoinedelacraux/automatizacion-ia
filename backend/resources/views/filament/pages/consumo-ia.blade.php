@php
    $usd = fn ($v) => 'USD '.number_format((float) $v, 4, ',', ' ');
    $pct = fn ($v) => $v === null ? '—' : number_format((float) $v, 1, ',', ' ').' %';
    $color = fn ($v) => $v === null ? 'inherit' : ($v >= 100 ? '#dc2626' : ($v >= 80 ? '#d97706' : 'inherit'));
@endphp
<x-filament-panels::page>
    <p class="text-sm text-gray-600 dark:text-gray-400">
        Modo de la IA: <strong>{{ $ia['modo'] === 'live' ? 'real (con costo)' : 'simulado (sin costo)' }}</strong>
        · Uso de la IA: <strong>{{ $ia['activa'] ? 'activo' : 'apagado' }}</strong>.
        Al llegar a un tope no se llama a la API (RN-9.5) y el mensaje se atiende con el formato estándar.
    </p>

    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(16rem,1fr));gap:1rem">
        @foreach (['dia' => 'Hoy', 'mes' => 'Este mes'] as $clave => $nombre)
            @php($p = $ia[$clave])
            <x-filament::section :heading="$nombre">
                <dl class="text-sm" style="display:grid;grid-template-columns:auto 1fr;gap:.25rem 1rem">
                    <dt>Gasto</dt><dd style="color: {{ $color($p['uso_pct']) }}"><strong>{{ $usd($p['costo_usd']) }}</strong> de {{ $usd($p['tope_usd']) }} ({{ $pct($p['uso_pct']) }})</dd>
                    <dt>Llamadas</dt><dd>{{ $p['llamadas'] }}</dd>
                    <dt>Respuestas válidas</dt><dd>{{ $pct($p['validez_pct']) }}</dd>
                    <dt>Entrada leída de caché</dt><dd>{{ $pct($p['cache_pct']) }}</dd>
                    <dt>Tokens (entrada / salida)</dt><dd>{{ number_format($p['tokens_entrada'], 0, ',', ' ') }} / {{ number_format($p['tokens_salida'], 0, ',', ' ') }}</dd>
                    <dt>Latencia media</dt><dd>{{ $p['latencia_ms'] }} ms</dd>
                </dl>
            </x-filament::section>
        @endforeach
    </div>

    <x-filament::section heading="Últimos 14 días">
        @if ($ia['por_dia'] === [])
            <p class="text-sm text-gray-500">Sin llamadas a la IA en los últimos 14 días.</p>
        @else
            <table class="w-full text-sm">
                <thead><tr class="text-left"><th>Fecha</th><th>Llamadas</th><th>Válidas</th><th>Gasto</th></tr></thead>
                <tbody>
                @foreach ($ia['por_dia'] as $d)
                    <tr><td>{{ $d['fecha'] }}</td><td>{{ $d['llamadas'] }}</td><td>{{ $d['validas'] }}</td><td>{{ $usd($d['costo_usd']) }}</td></tr>
                @endforeach
                </tbody>
            </table>
        @endif
    </x-filament::section>

    <x-filament::section heading="Intenciones">
        <table class="w-full text-sm">
            <thead><tr class="text-left"><th>Código</th><th>Descripción</th><th>Activa</th><th>Usa IA</th></tr></thead>
            <tbody>
            @foreach ($ia['intenciones'] as $i)
                <tr><td><code>{{ $i['codigo'] }}</code></td><td>{{ $i['descripcion'] }}</td><td>{{ $i['activa'] ? 'Sí' : 'No' }}</td><td>{{ $i['usa_ia'] ? 'Sí' : 'Solo parser' }}</td></tr>
            @endforeach
            </tbody>
        </table>
    </x-filament::section>
</x-filament-panels::page>
