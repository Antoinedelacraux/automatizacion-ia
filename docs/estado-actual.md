# Estado actual del desarrollo

Actualizado: **2026-12-09**. Mantener este archivo al cerrar cada fase o sesión.

## Fase vigente
**3.1 — Base de datos: completa (2026-12-09).** La 3.0 (arquitectura v2) se aprobó el mismo día con los valores
por defecto de D-01 a D-18. Siguiente: **3.2 — Backend base**, pendiente de tu autorización.

## Entorno
| Componente | Estado |
|---|---|
| Docker Engine en WSL2 (Ubuntu 24.04, D:) | En uso, WSL siempre activo |
| PostgreSQL 16.16 | `127.0.0.1:5433`; migraciones 001, 002 y 003 aplicadas (esquemas `core`, `iam`, `transporte`, `notif`, `ia`, `config`, `reporting`, `panel`, más `n8n`); catálogos y parámetros sembrados, sin viajes. Roles `app` y `bi_reader` creados sin inicio de sesión |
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
Fase 3.2 (backend base): contenedor `app` con Laravel + Filament en `127.0.0.1:8090`, acceso al panel, API interna
con token, servicios de identidad, permisos, parámetros, plantillas y cola, con pruebas automatizadas. Requiere tu
autorización: crea un contenedor nuevo y descarga dependencias de Composer. Antes, agrega `APP_DB_PASSWORD` y
`BI_READER_PASSWORD` a `.env` y ejecuta `scripts/db-activar-usuarios.sh` ([operación de la BD](base-datos-operacion.md)).
Decisiones abiertas: D-11b, D-12, D-17 y D-19 ([decisiones-pendientes.md](decisiones-pendientes.md)).

## Pendientes conocidos
- `.env.example` conserva la variable obsoleta `N8N_BASIC_AUTH_ACTIVE` (la regla de seguridad impide que Claude lo
  lea o edite; puedes borrarla a mano).
- Las tablas de la migración 001 quedan sin uso; no se borran sin tu autorización.
- n8n sigue conectándose con el usuario administrador de la BD; el cambio a `n8n_app` está preparado y probado
  ([propuesta](sql/usuario_n8n.propuesta.sql)), pendiente de tu autorización (D-19).
- Respaldos previos a la 002 y la 003 en `~/respaldos/automation-platform/` (WSL); historial en
  [base-datos-operacion.md](base-datos-operacion.md).
- La fase 3.1 pasó la revisión de `qa-seguridad` (12 hallazgos, ninguno crítico; corregidos con la migración 003,
  los scripts y las pruebas).
- La arquitectura v2 pasó la revisión del agente `qa-seguridad` (25 hallazgos, corregidos en la documentación y en la DDL).
