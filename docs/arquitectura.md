# Arquitectura — Plataforma de Automatización Inteligente

Estado: **borrador Fase 1** · Fecha: 2026-12-08

## 1. Vista general

```
 Fuentes                 n8n (orquestación)                                   Salidas
┌──────────┐   ┌─────────────────────────────────────────────────────────┐
│ Webhook  │──▶│ 1. INGESTA      normaliza · idempotency_key · content_hash│
│ Email    │   │        │  (duplicado → skip + log)                       │
│ Cron/SQL │   │        ▼                                                 │
│ Sheets   │   │ 2. REGLAS       lógica de negocio determinista (SQL/JS)  │
│ API      │   │        ▼                                                 │
└──────────┘   │ 3. IA           ¿existe ai_results(content_hash,version)?│
               │                  sí → reutiliza │ no → 1 llamada Claude │
               │        ▼                                                 │
               │ 4. VALIDACIÓN   JSON Schema · reglas · 1 reintento       │──▶ needs_review
               │        ▼                                                 │
               │ 5. DISTRIBUCIÓN resultado × N destinatarios → outbox     │
               │        ▼        (dedupe_key UNIQUE)                      │
               │ 6. ENVÍO        worker outbox · rate limit · reintentos  │──▶ Evolution API
               │                 WHATSAPP_MODE=dry_run → 'simulated'      │    → WhatsApp
               └─────────────────────────────────────────────────────────┘
                         │ todo se registra
                         ▼
                 PostgreSQL (esquema core: flows, recipients, inbound_events,
                             ai_results, outbox, executions) + esquema n8n
```

## 2. Componentes

| Componente | Rol | Fase |
|---|---|---|
| n8n self-hosted (Docker) | Orquestador; workflows pequeños + sub-workflows core | 2 |
| PostgreSQL 16 | Base de n8n (esquema `n8n`) y datos de negocio (esquema `core`) | 2 |
| Claude API | Solo transformación/extracción/resumen; nunca decide destinatarios | 3 |
| Evolution API | Gateway de WhatsApp (no oficial, basado en WhatsApp Web) | 5 |
| Redis | Solo si se necesita modo cola de n8n o rate limit distribuido | 4+ (opcional) |
| Claude Code + MCP n8n | Desarrollo asistido: buscar/ejecutar/construir workflows | 2 |

## 3. Decisiones de diseño clave

1. **Separación IA / negocio**: la IA recibe datos ya filtrados y devuelve JSON. Quién recibe, cuándo y si se
   envía lo deciden reglas deterministas.
2. **Una llamada a la IA por contenido**: `ai_results` tiene UNIQUE `(flow_id, content_hash, prompt_version)`.
   La distribución a N destinatarios ocurre *después*, sin volver a llamar a la IA. Si un mensaje requiere
   personalización (nombre), se hace con plantilla en n8n, no con la IA.
3. **Anti-alucinación**: prompt con regla de "solo datos provistos" + `missing_fields` + validación JSON Schema
   + validaciones de negocio (p.ej. que cada cifra de la salida exista en la entrada).
4. **Idempotencia de extremo a extremo**: `inbound_events (source, idempotency_key)` y `outbox.dedupe_key`.
5. **Patrón outbox**: el envío está desacoplado del procesamiento; permite reintentos, rate limit, dry_run
   y auditoría sin reprocesar la IA.
6. **Reintentos**: IA → máx. 2 intentos (el 2.º con el error de validación); envío → máx. 3 con backoff
   exponencial; agotados → `failed` + alerta.
7. **Seguridad**: puertos publicados solo en `127.0.0.1`; secretos en `.env` y en credenciales de n8n;
   `N8N_ENCRYPTION_KEY` respaldada; teléfonos tratados como dato personal.

## 4. Modelo de datos
Ver [db/migrations/001_core_schema.sql](../db/migrations/001_core_schema.sql) (borrador).

## 5. Estrategia de costo y tokens
- Infraestructura local (Docker en esta PC): costo de nube $0 durante el desarrollo.
- Modelo por defecto económico (Haiku); escalar solo por evidencia en pruebas.
- Prompt caching del bloque de sistema; entrada recortada a los campos necesarios; `max_tokens` acotado.
- Caché por `content_hash`: los reprocesos y duplicados no consumen tokens.
- Métricas por flujo: tokens de entrada/salida, caché, intentos y latencia en `ai_results`.

## 6. Extensibilidad
Una nueva automatización = fila en `core.flows` + prompt versionado + schema + destinatarios + workflow
"trigger" que llama a los sub-workflows core. Ver la skill `nuevo-flujo`.

## 7. Riesgos
| Riesgo | Mitigación |
|---|---|
| Evolution API usa WhatsApp Web (no oficial): posible bloqueo del número | Número dedicado, opt-in, rate limit bajo, evaluar WhatsApp Cloud API oficial como alternativa |
| Pérdida de `N8N_ENCRYPTION_KEY` | Respaldo fuera del repo |
| PC de escritorio como servidor (apagados, reinicios) | `restart: unless-stopped`; evaluar VPS en fase de producción |
| Inyección de prompt desde datos de entrada | Delimitación `<datos>`, regla explícita, validación de salida |
