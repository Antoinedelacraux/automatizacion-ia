<?php

// Configuración propia de la plataforma. Los valores operativos editables viven en config.parametros (panel);
// aquí solo lo que viene del entorno del contenedor (.env raíz → docker-compose).
return [
    'interno' => [
        // Token de servicio que n8n envía como "Authorization: Bearer ...". Vacío o corto = todo se rechaza.
        'token' => env('INTERNAL_API_TOKEN', ''),
        // El sitio interno de Apache (puerto 8080, no publicado) marca sus peticiones con SetEnv AP_VHOST=interno;
        // el cliente no puede falsificarla (a diferencia de SERVER_PORT, que sale del encabezado Host).
        // Solo se desactiva en desarrollo con `php artisan serve` (sin Apache).
        'exigir_vhost' => (bool) env('INTERNAL_API_REQUIRE_VHOST', true),
    ],

    // Modos de seguridad (CLAUDE.md §2). n8n además aplica el más restrictivo entre el suyo y este (RN-8.7).
    'whatsapp_mode' => env('WHATSAPP_MODE', 'dry_run'),   // dry_run | allowlist | live
    'ai_mode' => env('AI_MODE', 'mock'),                  // mock | live

    'media_root' => env('MEDIA_ROOT', storage_path('app/media')),
    'media_max_mb' => (int) env('MEDIA_MAX_MB', 10),   // tamaño máximo de una foto de evidencia (ADR-008)

    // URLs de salud que consulta la pantalla Sistema (red interna de Docker; sin credenciales). Evolution llega en 3.10.
    'salud' => [
        'n8n' => env('N8N_HEALTH_URL', 'http://n8n:5678/healthz'),
        'evolution' => env('EVOLUTION_HEALTH_URL', 'http://evolution:8080/'),
    ],

    // Prompts, schemas y respuestas simuladas de la IA (carpetas prompts/ y schemas/ del repositorio, solo lectura)
    'recursos_ia' => env('RECURSOS_IA_ROOT', '/var/www/recursos'),
];
