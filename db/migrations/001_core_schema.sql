-- 001_core_schema.sql — BORRADOR (Fase 1). No ejecutar hasta la Fase 2.
-- Esquema núcleo: ingesta idempotente, caché de IA, outbox deduplicado y auditoría.

CREATE SCHEMA IF NOT EXISTS n8n;   -- datos internos de n8n (DB_POSTGRESDB_SCHEMA)
CREATE SCHEMA IF NOT EXISTS core;  -- datos de negocio de la plataforma

-- Definición de cada automatización (configuración, no lógica de IA)
CREATE TABLE IF NOT EXISTS core.flows (
    id              bigserial PRIMARY KEY,
    code            text NOT NULL UNIQUE,              -- p.ej. 'reporte_diario'
    description     text,
    prompt_version  text NOT NULL,                     -- p.ej. 'v1'
    ai_model        text NOT NULL,
    enabled         boolean NOT NULL DEFAULT false,
    config          jsonb NOT NULL DEFAULT '{}'::jsonb,
    created_at      timestamptz NOT NULL DEFAULT now()
);

-- Destinatarios por flujo (lógica de negocio fuera de la IA)
CREATE TABLE IF NOT EXISTS core.recipients (
    id          bigserial PRIMARY KEY,
    flow_id     bigint NOT NULL REFERENCES core.flows(id),
    name        text NOT NULL,
    phone_e164  text NOT NULL,                         -- dato sensible: restringir acceso
    opt_in      boolean NOT NULL DEFAULT false,
    active      boolean NOT NULL DEFAULT true,
    created_at  timestamptz NOT NULL DEFAULT now(),
    UNIQUE (flow_id, phone_e164)
);

-- Eventos entrantes: idempotencia por fuente
CREATE TABLE IF NOT EXISTS core.inbound_events (
    id               bigserial PRIMARY KEY,
    flow_id          bigint NOT NULL REFERENCES core.flows(id),
    source           text NOT NULL,                    -- webhook | email | db | sheet | cron ...
    idempotency_key  text NOT NULL,
    payload          jsonb NOT NULL,
    content_hash     text NOT NULL,                    -- hash del payload normalizado
    status           text NOT NULL DEFAULT 'received', -- received|processing|done|needs_review|failed
    created_at       timestamptz NOT NULL DEFAULT now(),
    UNIQUE (source, idempotency_key)
);

-- Resultados de IA: una sola llamada por contenido (caché)
CREATE TABLE IF NOT EXISTS core.ai_results (
    id                bigserial PRIMARY KEY,
    flow_id           bigint NOT NULL REFERENCES core.flows(id),
    content_hash      text NOT NULL,
    prompt_version    text NOT NULL,
    model             text NOT NULL,
    output            jsonb,
    valid             boolean NOT NULL DEFAULT false,
    validation_errors jsonb,
    input_tokens      integer,
    output_tokens     integer,
    cache_read_tokens integer,
    latency_ms        integer,
    attempts          smallint NOT NULL DEFAULT 1,
    created_at        timestamptz NOT NULL DEFAULT now(),
    UNIQUE (flow_id, content_hash, prompt_version)
);

-- Outbox: un registro por destinatario, deduplicado
CREATE TABLE IF NOT EXISTS core.outbox (
    id              bigserial PRIMARY KEY,
    ai_result_id    bigint REFERENCES core.ai_results(id),
    recipient_id    bigint NOT NULL REFERENCES core.recipients(id),
    channel         text NOT NULL DEFAULT 'whatsapp',
    dedupe_key      text NOT NULL UNIQUE,              -- hash(recipient + content_hash + ventana)
    body            text NOT NULL,
    status          text NOT NULL DEFAULT 'pending',   -- pending|simulated|sent|delivered|failed
    attempts        smallint NOT NULL DEFAULT 0,
    next_attempt_at timestamptz NOT NULL DEFAULT now(),
    provider_ref    text,
    last_error      text,
    created_at      timestamptz NOT NULL DEFAULT now(),
    sent_at         timestamptz
);
CREATE INDEX IF NOT EXISTS outbox_pending_idx ON core.outbox (status, next_attempt_at)
    WHERE status IN ('pending', 'failed');

-- Auditoría de ejecuciones
CREATE TABLE IF NOT EXISTS core.executions (
    id               bigserial PRIMARY KEY,
    flow_id          bigint REFERENCES core.flows(id),
    inbound_event_id bigint REFERENCES core.inbound_events(id),
    n8n_execution_id text,
    stage            text NOT NULL,                    -- ingest|ai|validate|distribute
    status           text NOT NULL,                    -- ok|error|skipped_duplicate
    detail           jsonb,
    created_at       timestamptz NOT NULL DEFAULT now()
);
