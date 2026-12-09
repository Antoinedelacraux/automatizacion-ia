# ADR-007 — Backend API centralizado y panel con Laravel + Filament

Fecha: 2026-12-09 · Estado: **Aceptada** (2026-12-09, fase 3.0)

## Contexto
- El panel y los workflows deben aplicar las mismas reglas de negocio sin duplicarlas.
- El panel necesita: autenticación, muchas pantallas de administración (personas, permisos, catálogos, parámetros,
  suscripciones), un editor de plantillas con vista previa, un monitor con filtros, y debe ser responsive.
- Entorno: el equipo mantiene 3 proyectos Laravel 11 (PHP 8.3) y una PWA Vue 3 + PrimeVue. Presupuesto de licencias: 0.

## Opciones evaluadas
| Opción | Ventajas | Desventajas | Esfuerzo relativo |
|---|---|---|---|
| **A. Laravel + Filament** (backend y panel en una app) | El equipo ya conoce Laravel; Filament trae tablas con búsqueda y filtros, formularios, relaciones, autenticación, políticas de permisos y diseño responsive; un solo contenedor; pruebas con Pest; licencias MIT | PHP distinto del JS de n8n (no se comparte código, pero tampoco hace falta); pantallas muy personalizadas requieren Livewire | **1×** |
| B. API Node (Fastify/NestJS) + SPA Vue 3 + PrimeVue | Reutiliza el estilo de la PWA existente; mismo lenguaje que n8n | Todas las pantallas, formularios, autenticación y permisos se programan a mano; dos artefactos (API y SPA) | ≈ 2–3× |
| C. Herramienta low-code sobre la BD (NocoDB, Appsmith) | Muy rápido para CRUD | Las reglas no quedan centralizadas; editor de plantillas y auditoría débiles; otra plataforma que operar | 0,5× al inicio, alto después |
| D. Todo en n8n (formularios y webhooks como API) | Nada nuevo que instalar | n8n no es un panel administrativo; lógica en nodos difícil de probar y versionar | No viable |

## Decisión
**Opción A.** Una aplicación Laravel (versión estable vigente, fijada en `composer.lock`) con:
- **Servicios de dominio** (registro, operaciones, resolución de viaje, llegadas, seguimiento, plantillas, cola) como
  única implementación de las reglas.
- **API interna** para n8n (token de servicio, red interna) y **panel Filament** para personas autenticadas; ambos
  llaman a los mismos servicios.
- **Parser determinista** y **verificación de evidencia** en el backend (PHP), con pruebas unitarias.
- **Integridad en PostgreSQL**: claves, `CHECK`, unicidad para idempotencia, versión para bloqueo optimista,
  disparador para totales de lotes.
- Esquema del dominio con migraciones SQL numeradas en `db/migrations/`; las tablas propias de Laravel (usuarios del
  panel, sesiones) en el esquema `panel` con migraciones de Laravel.
- Sin cola ni programador de Laravel: **n8n programa las tareas** y llama a endpoints idempotentes.

## Consecuencias
- Workflows de n8n delgados: reciben, llaman al backend, llaman a Claude o a Evolution y devuelven el resultado.
- Un contenedor más (`app`, puerto 127.0.0.1:8090).
- La PWA existente podría consumir esta API en el futuro (D-11).
- Si se eligiera B, el resto de la arquitectura no cambia: solo el lenguaje del backend y del panel.
