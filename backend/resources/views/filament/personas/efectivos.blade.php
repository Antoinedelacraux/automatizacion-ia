{{-- Permisos efectivos de una persona (roles + excepciones), calculados con EvaluadorPermisos --}}
@if (empty($filas))
    <p class="text-sm text-gray-500">Sin permisos.</p>
@else
    <div class="overflow-x-auto">
        <table class="w-full text-sm">
            <thead><tr class="text-start text-gray-500"><th class="py-1 pe-4 text-start">Permiso</th><th class="py-1 pe-4 text-start">Descripción</th><th class="py-1 text-start">Alcance</th></tr></thead>
            <tbody>
            @foreach ($filas as $f)
                <tr class="border-t border-gray-200 dark:border-white/10"><td class="py-1 pe-4 font-mono">{{ $f['permiso'] }}</td><td class="py-1 pe-4">{{ $f['descripcion'] }}</td><td class="py-1">{{ $f['alcance'] }}</td></tr>
            @endforeach
            </tbody>
        </table>
    </div>
@endif
