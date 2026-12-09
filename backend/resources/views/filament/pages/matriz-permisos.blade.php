<x-filament-panels::page>
    <p class="text-sm text-gray-600 dark:text-gray-400">
        Cada casilla concede el permiso a todas las personas con ese rol (en el alcance de fundo de su asignación). Los
        cambios valen de inmediato para el bot y el panel y quedan auditados.
        @unless ($this->puedeEditar())
            <strong>Solo lectura:</strong> editar la matriz requiere «panel.permisos» y «panel.roles.admin».
        @endunless
    </p>
    {{ $this->table }}
</x-filament-panels::page>
