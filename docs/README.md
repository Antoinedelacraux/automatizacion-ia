# Documentación del proyecto

| Tema | Documento |
|---|---|
| Estado actual y próximo paso | [estado-actual.md](estado-actual.md) |
| Plan por fases | [plan-implementacion.md](plan-implementacion.md) |
| Decisiones pendientes | [decisiones-pendientes.md](decisiones-pendientes.md) |
| Análisis: entorno, inconsistencias, riesgos, dependencias, reutilización | [analisis-integral.md](analisis-integral.md) |
| Requerimientos funcionales | [requerimientos/funcionales.md](requerimientos/funcionales.md) |
| Requerimientos no funcionales | [requerimientos/no-funcionales.md](requerimientos/no-funcionales.md) |
| Arquitectura general | [arquitectura.md](arquitectura.md) |
| Modelo de datos · migración | [modelo-datos.md](modelo-datos.md) · [db/migrations/002_control_camiones.sql](../db/migrations/002_control_camiones.sql) (diseño revisado: [sql/002_control_camiones.propuesta.sql](sql/002_control_camiones.propuesta.sql)) |
| Operación de la BD: probar, aplicar, activar usuarios | [base-datos-operacion.md](base-datos-operacion.md) |
| Operación del backend y el panel: puesta en marcha, pruebas, API interna | [backend-operacion.md](backend-operacion.md) |
| Evolution API (WhatsApp): puesta en marcha, vinculación, verificación y operación | [evolution-operacion.md](evolution-operacion.md) |
| Reglas de negocio | [reglas-negocio.md](reglas-negocio.md) |
| Catálogo de intenciones de IA | [ia/intenciones.md](ia/intenciones.md) |
| Modelo de IA, tokens y costos | [ia/modelo-costos.md](ia/modelo-costos.md) |
| Contratos JSON | [contratos-json.md](contratos-json.md) · [schemas/camiones/](../schemas/camiones/) |
| Catálogo de notificaciones | [notificaciones.md](notificaciones.md) |
| Panel de administración | [panel-admin.md](panel-admin.md) |
| Workflows de n8n | [workflows-n8n.md](workflows-n8n.md) |
| Plan de pruebas y criterios de aceptación | [plan-pruebas.md](plan-pruebas.md) |
| Registro de decisiones (ADR) | [adr/](adr/) |
| Entorno: diagnóstico, Docker en WSL2, MCP de n8n | [diagnostico-fase1.md](diagnostico-fase1.md) · [guia-instalacion-docker-wsl.md](guia-instalacion-docker-wsl.md) · [mcp-n8n-evaluacion.md](mcp-n8n-evaluacion.md) |

## ADR
| # | Decisión | Estado |
|---|---|---|
| 001 | [Docker Engine en WSL2](adr/001-docker-engine-en-wsl2.md) | Aceptada |
| 002 | [Procesamiento híbrido: parser primero, IA de respaldo](adr/002-procesamiento-hibrido.md) | Propuesta |
| 003 | [Claude Haiku 5.5](adr/003-modelo-ia-haiku.md) | Propuesta |
| 004 | [Cola de salida en PostgreSQL](adr/004-cola-outbox-postgres.md) | Propuesta |
| 005 | [Identidad, permisos y suscripciones](adr/005-identidad-multicanal-y-permisos.md) | Propuesta |
| 006 | [Reglas en SQL y parser en n8n](adr/006-logica-en-sql-y-parser-js.md) | Reemplazada por 007 |
| 007 | [Backend API y panel (Laravel + Filament)](adr/007-backend-api-y-panel.md) | Propuesta |
| 008 | [Evidencias fotográficas](adr/008-evidencias-fotograficas.md) | Propuesta |
| 009 | [Motor de plantillas](adr/009-motor-de-plantillas.md) | Propuesta |
| 010 | [Plan de operaciones de la IA](adr/010-plan-de-operaciones-ia.md) | Propuesta |
| 011 | [Estados y seguimiento](adr/011-estados-y-seguimiento.md) | Propuesta |
| 012 | [Parámetros con alcance](adr/012-parametros-con-alcance.md) | Propuesta |
| 013 | [Entorno del backend](adr/013-entorno-del-backend.md) | Aceptada |
| 014 | [Entrada de mensajes, IA simulada y webhook](adr/014-entrada-y-ia-simulada.md) | Aceptada |
| 015 | [Panel de administración sobre los servicios del dominio](adr/015-panel-de-administracion.md) | Aceptada |
| 016 | [Editor de plantillas en el panel](adr/016-editor-de-plantillas.md) | Aceptada |
| 017 | [Ejecutor de operaciones, conversaciones y correcciones desde el panel](adr/017-ejecutor-de-operaciones.md) | Aceptada |
| 018 | [Llegadas con fotos, seguimiento programado y regularización](adr/018-llegadas-y-seguimiento.md) | Aceptada |
| 019 | [Monitor, mensajería y consolidado diario](adr/019-monitor-y-reportes.md) | Aceptada |
| 020 | [Evolution API real: versión, instancia, webhook y recuperación](adr/020-evolution-api-real.md) | Aceptada |
| 021 | [Tareas de mantenimiento y de presupuesto de la IA](adr/021-mantenimiento-y-presupuesto.md) | Aceptada |
| 022 | [Confirmación de los registros de salida interpretados por la IA](adr/022-confirmar-registro-ia.md) | Aceptada |
| 023 | [Retención de las fotos de llegada](adr/023-retencion-fotos.md) | Aceptada |
