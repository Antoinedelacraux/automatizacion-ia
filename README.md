# Plataforma de Automatización Inteligente

n8n + Claude API + PostgreSQL + Evolution API (WhatsApp), orquestado con Docker y desarrollado con Claude Code.

**Estado:** Fase 1 completada (diagnóstico y base). Sin infraestructura levantada ni workflows creados.

## Estructura
```
.claude/agents/     Agentes especializados (arquitecto, n8n, IA, BD, WhatsApp, QA)
.claude/skills/     Skills reutilizables (nuevo flujo, prompt, validación, migración, dry-run)
docs/               Arquitectura, diagnóstico, plan, MCP, decisiones, ADR, flujos
infra/docker/       docker-compose (borrador)
db/migrations/      Migraciones SQL (borrador 001)
workflows/core/     Sub-workflows reutilizables (ingesta, IA, validación, distribución)
workflows/flows/    Workflows de cada automatización
prompts/            Prompts versionados por flujo
schemas/            JSON Schemas de salida de la IA
tests/fixtures/     Datos de prueba por flujo
scripts/            Utilidades
```

## Documentos clave
- [CLAUDE.md](CLAUDE.md) — reglas permanentes
- [docs/diagnostico-fase1.md](docs/diagnostico-fase1.md)
- [docs/arquitectura.md](docs/arquitectura.md)
- [docs/mcp-n8n-evaluacion.md](docs/mcp-n8n-evaluacion.md)
- [docs/plan-implementacion.md](docs/plan-implementacion.md)
- [docs/decisiones-pendientes.md](docs/decisiones-pendientes.md)
