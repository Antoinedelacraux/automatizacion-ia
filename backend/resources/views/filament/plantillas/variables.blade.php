{{-- Botones que insertan una variable o un emoji en la posición del cursor del campo indicado (CA-T01). --}}
<div class="space-y-3"
     x-data="{
        insertar(id, texto) {
            const a = document.getElementById(id);
            if (! a) return;
            const i = a.selectionStart ?? a.value.length, f = a.selectionEnd ?? i;
            a.value = a.value.slice(0, i) + texto + a.value.slice(f);
            a.focus();
            a.selectionStart = a.selectionEnd = i + texto.length;
            a.dispatchEvent(new Event('input', { bubbles: true }));
        }
     }">
    @foreach ($grupos as $g)
        @if ($g['items'] !== [])
            <div>
                <p class="mb-1 text-sm font-medium text-gray-700 dark:text-gray-300">{{ $g['titulo'] }}</p>
                <div style="display: flex; flex-wrap: wrap; gap: .375rem;">
                    @foreach ($g['items'] as $v)
                        <button type="button" title="{{ $v['descripcion'] }}"
                                x-on:click="insertar(@js($g['destino']), @js($v['insertar']))"
                                style="border: 1px solid rgb(209 213 219); border-radius: 9999px; padding: .125rem .625rem; font-size: .75rem; line-height: 1.25rem;"
                                class="hover:bg-gray-100 dark:hover:bg-white/10">{{ $v['nombre'] }}</button>
                    @endforeach
                </div>
            </div>
        @endif
    @endforeach
</div>
