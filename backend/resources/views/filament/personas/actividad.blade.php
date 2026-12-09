{{-- Actividad de una persona (CA-P09) --}}
@php
    $bloques = [
        'Mensajes recibidos' => [$a['recibidos'], ['fecha' => 'Fecha', 'tipo' => 'Tipo', 'intencion' => 'Intención', 'estado' => 'Estado', 'texto' => 'Texto']],
        'Mensajes enviados' => [$a['enviados'], ['fecha' => 'Fecha', 'tipo' => 'Notificación', 'estado' => 'Estado']],
        'Cambios en viajes' => [$a['viajes'], ['fecha' => 'Fecha', 'codigo' => 'Viaje', 'accion' => 'Acción', 'campo' => 'Campo', 'canal' => 'Canal']],
        'Cambios de configuración' => [$a['cambios'], ['fecha' => 'Fecha', 'accion' => 'Acción', 'entidad' => 'Entidad', 'entidad_id' => 'Id']],
    ];
@endphp
<div class="space-y-6">
@foreach ($bloques as $titulo => [$filas, $columnas])
    <div>
        <h4 class="mb-1 text-sm font-semibold">{{ $titulo }}</h4>
        @if (empty($filas))
            <p class="text-sm text-gray-500">Sin registros.</p>
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead><tr class="text-gray-500">@foreach ($columnas as $c) <th class="py-1 pe-4 text-start">{{ $c }}</th> @endforeach</tr></thead>
                    <tbody>
                    @foreach ($filas as $f)
                        <tr class="border-t border-gray-200 dark:border-white/10">@foreach ($columnas as $k => $c) <td class="py-1 pe-4 align-top">{{ $f[$k] ?? '' }}</td> @endforeach</tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
@endforeach
</div>
