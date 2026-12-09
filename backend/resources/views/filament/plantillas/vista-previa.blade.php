{{-- Vista previa del mensaje (CA-T02) y validación en vivo (CA-T07). Todo el texto se escapa. --}}
<div class="space-y-3" data-vista-previa>
    <p class="text-xs text-gray-500">
        {{ $r['origen'] }}@if ($r['texto'] !== null) · {{ $r['caracteres'] }} caracteres @endif
    </p>
    @if ($r['errores'] !== [])
        <ul style="color: rgb(220 38 38); padding-inline-start: 1.25rem; list-style: disc;" class="text-sm">
            @foreach ($r['errores'] as $e)
                <li>{{ $e }}</li>
            @endforeach
        </ul>
    @else
        <p style="color: rgb(22 163 74);" class="text-sm">✔ Plantilla válida</p>
    @endif
    @if ($r['texto'] !== null)
        <div style="background: #e7ffdb; color: #111b21; border-radius: .5rem; padding: .75rem; white-space: pre-wrap; overflow-wrap: anywhere;"
             class="text-sm">{{ $r['texto'] }}</div>
    @endif
</div>
