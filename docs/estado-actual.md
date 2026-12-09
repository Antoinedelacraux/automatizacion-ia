# Estado actual del desarrollo

Actualizado: **2026-12-09**. Mantener este archivo al cerrar cada fase o sesión.

## Fase vigente
**3.0 — Arquitectura v2: aprobada el 2026-12-09** (con los valores por defecto de D-01 a D-18). No hay código de la
Fase 3 implementado. Siguiente: **3.1 — Base de datos**, pendiente de tu autorización.

## Entorno
| Componente | Estado |
|---|---|
| Docker Engine en WSL2 (Ubuntu 24.04, D:) | En uso, WSL siempre activo |
| PostgreSQL 16.16 | `127.0.0.1:5433`; esquemas `core` (migración 001, tablas vacías) y `n8n` |
| n8n 3.5.5 | `127.0.0.1:5678`; MCP activo; solo `ap__hola_mundo` (inactivo) |
| Backend y panel | No creados (fase 3.2) |
| Evolution API | No instalada (fase 3.10, con autorización) |
| Claude API | Sin clave configurada (fase 3.9, con autorización) |
| Modos | `AI_MODE=mock`, `WHATSAPP_MODE=dry_run` |

## Documentación de la arquitectura v2 (aprobada)
Análisis, requerimientos, arquitectura, modelo de datos y DDL validada, reglas de negocio, intenciones, costos,
contratos, notificaciones, panel, workflows, plan por fases, plan de pruebas y ADR 002–012. Índice en
[README.md](README.md).

## Próximo paso
Fase 3.1 (base de datos): pasar `docs/sql/002_control_camiones.propuesta.sql` a `db/migrations/002_*.sql` y aplicarla
en la BD del proyecto (puerto 5433), crear el usuario de BD propio de n8n y correr las pruebas CA-B. Requiere tu
autorización expresa, porque modifica la base de datos existente. Decisiones abiertas: D-11b, D-12 y D-17
([decisiones-pendientes.md](decisiones-pendientes.md)).

## Pendientes conocidos
- `.env.example` conserva la variable obsoleta `N8N_BASIC_AUTH_ACTIVE` (la regla de seguridad impide que Claude lo
  lea o edite; puedes borrarla a mano).
- Las tablas de la migración 001 quedarán sin uso; no se borran sin tu autorización.
- La arquitectura v2 pasó la revisión del agente `qa-seguridad` (25 hallazgos, corregidos en la documentación y en la DDL).
