<x-filament-panels::page>
    <p class="text-sm text-gray-600 dark:text-gray-400">
        Cada parámetro tiene un valor global y puede tener valores específicos por fundo, destino o ruta. Se aplica el más
        específico: <strong>ruta → destino → fundo → global → valor por defecto</strong>. Todo cambio queda auditado.
    </p>
    {{ $this->table }}
</x-filament-panels::page>
