# Estado actual del desarrollo

Actualizado: **2026-12-09**. Mantener este archivo al cerrar cada fase o sesión.

## Fase vigente
**3.2 — Backend base: completa (2026-12-09).** 3.0 (arquitectura v2) y 3.1 (base de datos) se completaron el mismo
día. Siguiente: **3.3**, pendiente de tu autorización.

## Entorno
| Componente | Estado |
|---|---|
| Docker Engine en WSL2 (Ubuntu 24.04, D:) | En uso, WSL siempre activo |
| PostgreSQL 16.16 | `127.0.0.1:5433`; migraciones 001 a 004 aplicadas (esquemas `core`, `iam`, `transporte`, `notif`, `ia`, `config`, `reporting`, `panel`, más `n8n`); catálogos y parámetros sembrados, sin viajes. Roles `app` y `bi_reader` creados sin inicio de sesión |
| n8n 3.5.5 | `127.0.0.1:5678`; MCP activo; solo `ap__hola_mundo` (inactivo) |
| Backend y panel | Laravel 13 + Filament 5 (PHP 8.3) en `backend/`; imagen `automation-platform-app:dev` construida; 44 pruebas OK (165 aserciones) y prueba de humo de Apache 11/11. El servicio `app` no está en marcha: falta tu puesta en marcha ([backend-operacion.md](backend-operacion.md)) |
| Evolution API | No instalada (fase 3.10, con autorización) |
| Claude API | Sin clave configurada (fase 3.9, con autorización) |
| Modos | `AI_MODE=mock`, `WHATSAPP_MODE=dry_run` |

## Documentación de la arquitectura v2 (aprobada)
Análisis, requerimientos, arquitectura, modelo de datos y DDL validada, reglas de negocio, intenciones, costos,
contratos, notificaciones, panel, workflows, plan por fases, plan de pruebas y ADR 002–012. Índice en
[README.md](README.md).

## Próximo paso
1. Tú: puesta en marcha del panel (secretos en `.env`, activar usuarios de la BD, levantar `app`, crear tu usuario)
   según [backend-operacion.md](backend-operacion.md) §1.
2. Fase 3.3 según [plan-implementacion.md](plan-implementacion.md), con tu autorización.
Decisiones abiertas: D-11b, D-12, D-17 y D-19 ([decisiones-pendientes.md](decisiones-pendientes.md)).

## Pendientes conocidos
- `.env.example` conserva la variable obsoleta `N8N_BASIC_AUTH_ACTIVE` (la regla de seguridad impide que Claude lo
  lea o edite; puedes borrarla a mano).
- Las tablas de la migración 001 quedan sin uso; no se borran sin tu autorización.
- n8n sigue conectándose con el usuario administrador de la BD; el cambio a `n8n_app` está preparado y probado
  ([propuesta](sql/usuario_n8n.propuesta.sql)), pendiente de tu autorización (D-19).
- La fase 3.2 pasó la revisión de `qa-seguridad`: ningún hallazgo crítico y todos los altos y medios corregidos
  (allowlist y destinatarios desactivados en la propia reserva, resultado ligado al intento, código montado en solo
  lectura, entre otros). Bajos aceptados: imagen con etiquetas sin fijar y con composer/git, y una condición de
  carrera mínima del primer ADMIN en `panel:crear-usuario`.
- `backend/CLAUDE.md` del esqueleto de Laravel pedía ejecutar un instalador externo (`curl … | iex`) e instalar
  `laravel/boost`; no se siguió y se reemplazó por un puntero a las reglas del proyecto.
- Las pruebas muestran un aviso por prueba: `phpdotenv` intenta leer `backend/.env`, que no existe a propósito. Es
  inofensivo y no cambia el resultado.
- Respaldos previos a la 002, 003 y 004 en `~/respaldos/automation-platform/` (WSL); historial en
  [base-datos-operacion.md](base-datos-operacion.md).
- La fase 3.1 pasó la revisión de `qa-seguridad` (12 hallazgos, ninguno crítico; corregidos con la migración 003,
  los scripts y las pruebas).
- La arquitectura v2 pasó la revisión del agente `qa-seguridad` (25 hallazgos, corregidos en la documentación y en la DDL).
