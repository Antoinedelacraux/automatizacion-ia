# Plan de implementación por fases

Cada fase termina con entregables verificables y requiere **aprobación explícita** para pasar a la siguiente.

| Fase | Objetivo | Entregables | Costo | Requiere autorización |
|---|---|---|---|---|
| **1. Diagnóstico y base** ✅ | Inspección, estructura, reglas, arquitectura | CLAUDE.md, agentes, skills, docs, borradores SQL/compose | $0 | — |
| **2. Infraestructura local** | Docker + Postgres + n8n + MCP | Contenedores en 127.0.0.1, migración 001 aplicada, MCP conectado, workflow "hola mundo" | $0 (local) | Instalar Docker/WSL (admin, reinicio) |
| **3. Requerimientos y núcleo IA** | Definir el primer flujo real; sub-workflows core | Doc de requerimientos, prompt v1, schema, fixtures, sub-workflows ingesta/IA/validación/registro | Tokens de prueba (centavos, acotado) | API key de Claude y presupuesto de pruebas |
| **4. Distribución y robustez** | Outbox, deduplicación, reintentos, errores | Worker outbox en dry_run, Error Workflow, pruebas de idempotencia | $0 | — |
| **5. WhatsApp** | Evolution API en sandbox | Instancia conectada a un número de prueba; envío a 1 número propio | $0 (número propio) | Número a usar y primer envío real |
| **6. Observabilidad** | Panel y alertas | Consultas/vistas de métricas (tokens, costos, fallos), alerta de errores | $0 | — |
| **7. Producción** | Hosting definitivo y hardening | Decisión PC vs VPS, backups, HTTPS, monitoreo | Según hosting | Contratación |

## Detalle Fase 2 (siguiente)
1. ✅ (2026-12-09) Docker Engine 29.10.1 + Compose 5.8.1 en WSL2 Ubuntu 24.04 (D:). Ver ADR-001.
2. Mover el proyecto a su carpeta definitiva y `git init`.
3. Crear `.env` desde `.env.example` (secretos generados localmente).
4. ✅ (2026-12-09) `docker compose up -d postgres n8n` con n8n 3.5.5 y PostgreSQL 16.16. Esquema `core` (6 tablas)
   y esquema `n8n` (200 tablas) creados; n8n responde en http://localhost:5678 desde Windows.
   ✅ WSL se mantiene activo (`.wslconfig` + tarea `WSL-Ubuntu-KeepAlive`); verificado. Ver ADR-001.
5. ✅ Owner creado, Instance-level MCP activo, token en `N8N_MCP_TOKEN`, `.mcp.json` configurado y conexión verificada.
6. ✅ Prueba de humo: `ap__hola_mundo` inactivo, ejecución de prueba `success`. El registro en `core.executions`
   se pasa a la Fase 3, porque requiere credencial de PostgreSQL en n8n.
7. Pendiente: abrir una sesión nueva de Claude Code para que cargue `.mcp.json`; mover el proyecto a su carpeta
   definitiva y `git init`.

## Criterios de "listo" por fase
- Revisión del agente `qa-seguridad` sin hallazgos críticos.
- Documentación actualizada y decisiones registradas en `docs/adr/`.
- Sin secretos en Git; sin envíos reales; sin costos no aprobados.
