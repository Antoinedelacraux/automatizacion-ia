# ADR-013 — Entorno de ejecución del backend (contenedor `app`)

Fecha: 2026-12-09 · Estado: **Aceptada** (2026-12-09, fase 3.2)

## Contexto
La fase 3.2 crea el backend y el panel (ADR-007). Hay que fijar versiones, cómo se separan el panel y la API interna
dentro de un mismo contenedor y cómo se trabaja con Composer en Docker sobre WSL2 con el código en `C:`.

## Decisión
- **Versiones:** PHP 8.3 con Apache (`php:8.3-apache`), Laravel 13, Filament 5, Mustache.php 3, PHPUnit 12.
  Extensiones: `pdo_pgsql`, `pgsql`, `intl`, `zip`, `bcmath`, `opcache`. Zona horaria America/Lima.
- **Dos sitios de Apache en un contenedor:**
  - `:80` (publicado solo en `127.0.0.1:8090`): el panel. `/interno` está denegado.
  - `:8080` (sin publicar, solo red interna de Docker): la API interna para n8n. Solo `/interno`.
- **Doble barrera para la API interna:** Apache marca las peticiones del sitio interno con `SetEnv AP_VHOST interno`
  y el middleware `TokenServicioInterno` exige esa marca y el token de servicio (≥ 32 caracteres, `hash_equals`).
  No se usa `SERVER_PORT`, que con `UseCanonicalName Off` sale del encabezado `Host` que envía el cliente.
- **Configuración:** sin `backend/.env`. Las variables llegan del `.env` raíz por `docker-compose.yml`. Las tablas
  propias de Laravel (usuarios, sesiones, caché) van en el esquema `panel`; el dominio, en las migraciones SQL de
  `db/migrations/`.
- **`vendor/` en un volumen de Docker** (`automation-platform_app_vendor`). Descomprimir paquetes sobre `/mnt/c`
  excedía 5 minutos por paquete; sobre el volumen, la instalación completa tarda unos 30 s. `scripts/app.sh` y el
  servicio `app` montan el mismo volumen.
- **Cola síncrona y sesiones en la BD** (`QUEUE_CONNECTION=sync`, `SESSION_DRIVER=database`). Sin Redis hasta que
  haga falta (fase 4).

## Consecuencias
- Para usar Composer o artisan: `sh scripts/app.sh <comando>`. El IDE en Windows no ve `vendor/`; no afecta la
  ejecución.
- Pruebas: `scripts/backend-pruebas.sh` (PostgreSQL desechable) y `scripts/app-humo.sh` (Apache: separación entre el
  panel y la API interna).
- Borrar el volumen `app_vendor` solo obliga a repetir `composer install`.
