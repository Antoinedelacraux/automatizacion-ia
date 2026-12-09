-- =====================================================================================
-- 002_control_camiones.sql — Control de camiones (arquitectura v2, aprobada el 2026-12-09).
-- Aplicada en la BD del proyecto en la fase 3.1. Solo hacia adelante e idempotente: se puede ejecutar varias veces.
-- Extiende la 001 sin modificar ni borrar sus tablas (core.flows, core.outbox, … quedan sin uso).
-- Las reglas de negocio viven en el backend (ADR-007); aquí solo integridad, totales, configuración y permisos.
-- Origen: docs/sql/002_control_camiones.propuesta.sql (se conserva como registro del diseño revisado).
-- =====================================================================================
SET TIME ZONE 'America/Lima';

CREATE SCHEMA IF NOT EXISTS iam;         -- personas, identidades, roles, permisos
CREATE SCHEMA IF NOT EXISTS transporte;  -- catálogos, viajes, lotes, historial, evidencias, operaciones
CREATE SCHEMA IF NOT EXISTS notif;       -- tipos, plantillas, suscripciones, cola de salida
CREATE SCHEMA IF NOT EXISTS ia;          -- intenciones y llamadas a la IA
CREATE SCHEMA IF NOT EXISTS config;      -- parámetros con alcance
CREATE SCHEMA IF NOT EXISTS reporting;   -- vistas de solo lectura (Power BI)
CREATE SCHEMA IF NOT EXISTS panel;       -- tablas propias de Laravel (usuarios del panel, sesiones)

-- ===================================================================== IAM
CREATE TABLE IF NOT EXISTS iam.personas (
    id          bigserial PRIMARY KEY,
    nombre      text NOT NULL,
    activo      boolean NOT NULL DEFAULT true,
    es_prueba   boolean NOT NULL DEFAULT false,    -- únicos destinatarios en WHATSAPP_MODE=allowlist
    notas       text,
    created_at  timestamptz NOT NULL DEFAULT now(),
    updated_at  timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS iam.identidades (
    id            bigserial PRIMARY KEY,
    persona_id    bigint NOT NULL REFERENCES iam.personas(id),
    canal         text   NOT NULL CHECK (canal IN ('whatsapp','telegram')),
    tipo          text   NOT NULL CHECK (tipo IN ('phone','lid','chat_id')),
    identificador text   NOT NULL,                 -- E.164 sin '+', LID o chat_id
    es_destino    boolean NOT NULL DEFAULT true,   -- se usa para enviar
    activo        boolean NOT NULL DEFAULT true,
    created_at    timestamptz NOT NULL DEFAULT now(),
    UNIQUE (canal, tipo, identificador)
);

CREATE TABLE IF NOT EXISTS iam.roles (
    codigo      text PRIMARY KEY,
    nombre      text NOT NULL,
    descripcion text
);

CREATE TABLE IF NOT EXISTS iam.permisos (
    codigo      text PRIMARY KEY,
    modulo      text NOT NULL,                     -- viajes, llegadas, panel, notificaciones
    descripcion text NOT NULL,
    por_fundo   boolean NOT NULL DEFAULT true      -- admite alcance por fundo
);

CREATE TABLE IF NOT EXISTS iam.rol_permisos (
    rol      text NOT NULL REFERENCES iam.roles(codigo),
    permiso  text NOT NULL REFERENCES iam.permisos(codigo),
    PRIMARY KEY (rol, permiso)
);

-- ===================================================================== TRANSPORTE: catálogos
CREATE TABLE IF NOT EXISTS transporte.fundos (
    id      bigserial PRIMARY KEY,
    codigo  text NOT NULL UNIQUE,
    nombre  text NOT NULL,
    alias   text[] NOT NULL DEFAULT '{}',
    prefijo_viaje text NOT NULL UNIQUE,
    activo  boolean NOT NULL DEFAULT true
);

-- Rol con alcance: fundo_id NULL = todos los fundos
CREATE TABLE IF NOT EXISTS iam.persona_roles (
    id            bigserial PRIMARY KEY,
    persona_id    bigint NOT NULL REFERENCES iam.personas(id),
    rol           text   NOT NULL REFERENCES iam.roles(codigo),
    fundo_id      bigint REFERENCES transporte.fundos(id),
    vigente_desde date   NOT NULL DEFAULT current_date,
    vigente_hasta date,
    UNIQUE NULLS NOT DISTINCT (persona_id, rol, fundo_id)
);

-- Excepciones por persona (denegar explícito > permitir explícito > rol)
CREATE TABLE IF NOT EXISTS iam.persona_permisos (
    id          bigserial PRIMARY KEY,
    persona_id  bigint NOT NULL REFERENCES iam.personas(id),
    permiso     text   NOT NULL REFERENCES iam.permisos(codigo),
    fundo_id    bigint REFERENCES transporte.fundos(id),
    efecto      text   NOT NULL CHECK (efecto IN ('permitir','denegar')),
    motivo      text,
    created_at  timestamptz NOT NULL DEFAULT now(),
    UNIQUE NULLS NOT DISTINCT (persona_id, permiso, fundo_id)
);

CREATE TABLE IF NOT EXISTS transporte.destinos (
    id      bigserial PRIMARY KEY,
    codigo  text NOT NULL UNIQUE,
    nombre  text NOT NULL,
    alias   text[] NOT NULL DEFAULT '{}',
    activo  boolean NOT NULL DEFAULT true
);

CREATE TABLE IF NOT EXISTS transporte.rutas (
    id                  bigserial PRIMARY KEY,
    fundo_id            bigint  NOT NULL REFERENCES transporte.fundos(id),
    destino_id          bigint  NOT NULL REFERENCES transporte.destinos(id),
    tiempo_estimado_min integer NOT NULL CHECK (tiempo_estimado_min > 0),
    activo              boolean NOT NULL DEFAULT true,
    UNIQUE (fundo_id, destino_id)
);

CREATE TABLE IF NOT EXISTS transporte.variedades (
    id      bigserial PRIMARY KEY,
    codigo  text NOT NULL UNIQUE,
    nombre  text NOT NULL,
    alias   text[] NOT NULL DEFAULT '{}',
    activo  boolean NOT NULL DEFAULT true
);

CREATE TABLE IF NOT EXISTS transporte.vehiculos (
    id            bigserial PRIMARY KEY,
    placa         text NOT NULL UNIQUE,            -- normalizada: F9J813
    placa_display text NOT NULL,                   -- F9J-813
    marca         text,
    activo        boolean NOT NULL DEFAULT true,
    created_at    timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS transporte.conductores (
    id         bigserial PRIMARY KEY,
    nombre     text NOT NULL,
    licencia   text UNIQUE,                        -- normalizada; clave para vincular el viaje
    persona_id bigint UNIQUE REFERENCES iam.personas(id), -- su número permite asociar las fotos
    activo     boolean NOT NULL DEFAULT true,
    created_at timestamptz NOT NULL DEFAULT now()
);

-- ===================================================================== CORE: mensajes y conversaciones
CREATE TABLE IF NOT EXISTS core.inbound_messages (
    id                  bigserial PRIMARY KEY,
    canal               text NOT NULL,
    instancia           text NOT NULL,
    provider_message_id text NOT NULL,
    remitente_tipo      text NOT NULL,
    remitente_id        text NOT NULL,
    remitente_alt_id    text,
    persona_id          bigint REFERENCES iam.personas(id),
    tipo                text NOT NULL CHECK (tipo IN ('texto','imagen','edicion','otro')),
    texto               text,                      -- texto o leyenda de la imagen
    enviado_en          timestamptz NOT NULL,
    recibido_en         timestamptz NOT NULL DEFAULT now(),
    estado              text NOT NULL DEFAULT 'recibido'
                        CHECK (estado IN ('recibido','ignorado','no_autorizado','procesando','procesado',
                                          'esperando_respuesta','duplicado','error')),
    intencion           text,
    interpretado_por    text CHECK (interpretado_por IN ('parser','ia','ninguno')),
    resultado           jsonb,
    contenido_hash      text,                      -- texto normalizado: dedupe por persona en ventana corta
    payload_crudo       jsonb,                     -- se purga según retencion.mensajes_crudos_dias
    UNIQUE (canal, instancia, provider_message_id)
);
CREATE INDEX IF NOT EXISTS inbound_persona_fecha ON core.inbound_messages (persona_id, recibido_en DESC);
CREATE INDEX IF NOT EXISTS inbound_persona_hash  ON core.inbound_messages (persona_id, contenido_hash, recibido_en DESC);
CREATE INDEX IF NOT EXISTS inbound_atascados     ON core.inbound_messages (recibido_en)
    WHERE estado IN ('recibido','procesando');

CREATE TABLE IF NOT EXISTS core.conversaciones (
    id          bigserial PRIMARY KEY,
    persona_id  bigint NOT NULL REFERENCES iam.personas(id),
    tipo        text NOT NULL CHECK (tipo IN ('faltan_datos','elegir_viaje','confirmar_operaciones',
                                              'elegir_viaje_evidencia')),
    contexto    jsonb NOT NULL,                    -- borrador o plan parcial + opciones ofrecidas (sin historial)
    pregunta    text  NOT NULL,                    -- lo que se preguntó (para la IA, si hace falta)
    mensaje_id  bigint NOT NULL REFERENCES core.inbound_messages(id),
    expira_en   timestamptz NOT NULL,
    estado      text NOT NULL DEFAULT 'abierta' CHECK (estado IN ('abierta','resuelta','expirada','cancelada')),
    created_at  timestamptz NOT NULL DEFAULT now()
);
CREATE UNIQUE INDEX IF NOT EXISTS una_conversacion_abierta
    ON core.conversaciones (persona_id) WHERE estado = 'abierta';

-- ===================================================================== TRANSPORTE: viajes
CREATE TABLE IF NOT EXISTS transporte.viajes (
    id                  uuid PRIMARY KEY DEFAULT gen_random_uuid(),   -- inmutable, independiente de la placa
    codigo              text NOT NULL UNIQUE,                         -- PRC-261128-007
    fundo_id            bigint NOT NULL REFERENCES transporte.fundos(id),
    destino_id          bigint NOT NULL REFERENCES transporte.destinos(id),
    ruta_id             bigint REFERENCES transporte.rutas(id),
    vehiculo_id         bigint NOT NULL REFERENCES transporte.vehiculos(id),
    conductor_id        bigint NOT NULL REFERENCES transporte.conductores(id),
    placa_informada     text NOT NULL,
    conductor_informado text NOT NULL,
    licencia_informada  text,
    marca_informada     text,
    fecha_salida        timestamptz NOT NULL,
    numero_viaje_dia    smallint,                                     -- n.º de viaje del vehículo en el día (D-11)
    estado              text NOT NULL DEFAULT 'EN_TRANSITO'
                        CHECK (estado IN ('EN_TRANSITO','LLEGADA_PENDIENTE','LLEGADA_CONFIRMADA',
                                          'CERRADO_AUTOMATICAMENTE','CANCELADO')),
    ganchos             integer NOT NULL DEFAULT 0 CHECK (ganchos >= 0),
    cobertores          integer NOT NULL DEFAULT 0 CHECK (cobertores >= 0),
    total_jabas         integer NOT NULL DEFAULT 0 CHECK (total_jabas >= 0),       -- disparador
    total_parihuelas    integer NOT NULL DEFAULT 0 CHECK (total_parihuelas >= 0),  -- disparador
    -- llegada: solo con evidencia; nunca inventada
    llegada_en          timestamptz,
    llegada_fuente      text CHECK (llegada_fuente IN ('foto','regularizacion')),
    llegada_confiable   boolean,
    tiempo_traslado_min integer GENERATED ALWAYS AS
                        (CASE WHEN llegada_en IS NOT NULL
                              THEN (extract(epoch FROM (llegada_en - fecha_salida)) / 60)::integer END) STORED,
    -- seguimiento programado (ADR-011)
    proximo_seguimiento_en timestamptz,
    recordatorios_enviados smallint NOT NULL DEFAULT 0,
    alerta_demora_en       timestamptz,
    cerrado_en          timestamptz,
    cierre_motivo       text CHECK (cierre_motivo IN ('llegada','tiempo_maximo','nueva_salida_misma_placa',
                                                      'cancelacion')),
    regularizado        boolean NOT NULL DEFAULT false,
    -- origen
    canal_origen        text NOT NULL CHECK (canal_origen IN ('whatsapp','panel')),
    interpretado_por    text NOT NULL CHECK (interpretado_por IN ('parser','ia','panel')),
    contenido_hash      text NOT NULL UNIQUE,                         -- dedupe de reenvíos
    registrado_por      bigint NOT NULL REFERENCES iam.personas(id),
    mensaje_origen_id   bigint UNIQUE REFERENCES core.inbound_messages(id),
    advertencias        jsonb NOT NULL DEFAULT '[]'::jsonb,
    version             integer NOT NULL DEFAULT 1,                   -- bloqueo optimista
    created_at          timestamptz NOT NULL DEFAULT now(),
    updated_at          timestamptz NOT NULL DEFAULT now(),
    CONSTRAINT llegada_confirmada_con_hora CHECK (estado <> 'LLEGADA_CONFIRMADA' OR llegada_en IS NOT NULL),
    CONSTRAINT cierre_auto_sin_hora        CHECK (estado <> 'CERRADO_AUTOMATICAMENTE' OR llegada_en IS NULL),
    CONSTRAINT llegada_despues_de_salida   CHECK (llegada_en IS NULL OR llegada_en >= fecha_salida),
    CONSTRAINT llegada_con_fuente          CHECK ((llegada_en IS NULL) = (llegada_fuente IS NULL)),
    CONSTRAINT cerrado_con_motivo          CHECK (estado IN ('EN_TRANSITO','LLEGADA_PENDIENTE') OR cierre_motivo IS NOT NULL)
);
-- Un solo viaje abierto por vehículo (evita la carrera de dos salidas simultáneas; RN-2.5 cierra el anterior)
CREATE UNIQUE INDEX IF NOT EXISTS un_viaje_abierto_por_vehiculo ON transporte.viajes (vehiculo_id)
    WHERE estado IN ('EN_TRANSITO','LLEGADA_PENDIENTE');
CREATE INDEX IF NOT EXISTS viajes_seguimiento ON transporte.viajes (proximo_seguimiento_en)
    WHERE estado IN ('EN_TRANSITO','LLEGADA_PENDIENTE');
CREATE INDEX IF NOT EXISTS viajes_activos_conductor ON transporte.viajes (conductor_id)
    WHERE estado IN ('EN_TRANSITO','LLEGADA_PENDIENTE');
CREATE INDEX IF NOT EXISTS viajes_por_vehiculo ON transporte.viajes (vehiculo_id, fecha_salida DESC);
CREATE INDEX IF NOT EXISTS viajes_por_fundo_fecha ON transporte.viajes (fundo_id, fecha_salida DESC);
CREATE INDEX IF NOT EXISTS viajes_por_estado_fecha ON transporte.viajes (estado, fecha_salida DESC);

-- Correlativo del código PRC-AAMMDD-NNN sin colisiones: UPDATE … RETURNING dentro de la transacción
CREATE TABLE IF NOT EXISTS transporte.contadores_viaje (
    fundo_id bigint NOT NULL REFERENCES transporte.fundos(id),
    fecha    date   NOT NULL,
    ultimo   integer NOT NULL DEFAULT 0,
    PRIMARY KEY (fundo_id, fecha)
);

-- Bloqueo optimista garantizado por la BD: toda modificación del viaje incrementa la versión
CREATE OR REPLACE FUNCTION transporte.incrementar_version() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    NEW.version    := OLD.version + 1;
    NEW.updated_at := now();
    RETURN NEW;
END $$;
DROP TRIGGER IF EXISTS viajes_version ON transporte.viajes;
CREATE TRIGGER viajes_version BEFORE UPDATE ON transporte.viajes
    FOR EACH ROW EXECUTE FUNCTION transporte.incrementar_version();   -- toda actualización cuenta como versión nueva

CREATE TABLE IF NOT EXISTS transporte.viaje_lotes (
    id           bigserial PRIMARY KEY,
    viaje_id     uuid NOT NULL REFERENCES transporte.viajes(id),
    orden        smallint NOT NULL,
    lote_codigo  text NOT NULL,
    variedad_id  bigint NOT NULL REFERENCES transporte.variedades(id),
    jabas        integer NOT NULL CHECK (jabas >= 0),
    parihuelas   integer NOT NULL CHECK (parihuelas >= 0),
    eliminado    boolean NOT NULL DEFAULT false,   -- baja lógica: el historial conserva el lote
    created_at   timestamptz NOT NULL DEFAULT now(),
    updated_at   timestamptz NOT NULL DEFAULT now(),
    UNIQUE (viaje_id, orden)
);

-- Totales siempre consistentes, sin importar quién escriba (backend o panel)
CREATE OR REPLACE FUNCTION transporte.recalcular_totales() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE
    v_viaje uuid := COALESCE(NEW.viaje_id, OLD.viaje_id);
BEGIN
    UPDATE transporte.viajes AS v
       SET total_jabas      = s.jabas,
           total_parihuelas = s.parihuelas,
           updated_at       = now()
      FROM (SELECT COALESCE(sum(jabas), 0)      AS jabas,
                   COALESCE(sum(parihuelas), 0) AS parihuelas
              FROM transporte.viaje_lotes
             WHERE viaje_id = v_viaje AND NOT eliminado) AS s
     WHERE v.id = v_viaje;
    RETURN NULL;
END $$;

DROP TRIGGER IF EXISTS viaje_lotes_totales ON transporte.viaje_lotes;
CREATE TRIGGER viaje_lotes_totales
    AFTER INSERT OR UPDATE OF jabas, parihuelas, eliminado OR DELETE ON transporte.viaje_lotes
    FOR EACH ROW EXECUTE FUNCTION transporte.recalcular_totales();

-- Una operación = un pedido (WhatsApp o panel) con una o varias acciones; se aplica todo o nada
CREATE TABLE IF NOT EXISTS transporte.operaciones (
    id               uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    viaje_id         uuid REFERENCES transporte.viajes(id),
    intencion        text NOT NULL,                -- correccion_viaje, cancelar_viaje, regularizar_llegada …
    plan             jsonb NOT NULL,               -- operaciones validadas (contrato OperacionPlan)
    estado           text NOT NULL CHECK (estado IN ('propuesta','esperando_confirmacion','aplicada',
                                                     'rechazada','conflicto','expirada')),
    version_base     integer,                      -- versión del viaje al proponer
    actor_id         bigint NOT NULL REFERENCES iam.personas(id),
    canal            text NOT NULL CHECK (canal IN ('whatsapp','panel','sistema')),
    mensaje_id       bigint REFERENCES core.inbound_messages(id),
    interpretado_por text NOT NULL CHECK (interpretado_por IN ('parser','ia','panel','sistema')),
    resultado        jsonb,
    created_at       timestamptz NOT NULL DEFAULT now(),
    aplicada_en      timestamptz,
    UNIQUE (mensaje_id)                            -- un mensaje no genera dos operaciones
);
CREATE INDEX IF NOT EXISTS operaciones_viaje ON transporte.operaciones (viaje_id);
-- La confirmación se aplica con UPDATE … WHERE estado = 'esperando_confirmacion': un "SÍ" doble no aplica dos veces

-- Historial por campo: quién, cuándo, mensaje original, campo, antes, después, viaje
CREATE TABLE IF NOT EXISTS transporte.viaje_historial (
    id              bigserial PRIMARY KEY,
    viaje_id        uuid NOT NULL REFERENCES transporte.viajes(id),
    version         integer NOT NULL,              -- versión resultante
    operacion_id    uuid REFERENCES transporte.operaciones(id),
    accion          text NOT NULL CHECK (accion IN ('CREAR','EDITAR_CAMPO','EDITAR_LOTE','AGREGAR_LOTE',
                                                    'ELIMINAR_LOTE','CAMBIO_ESTADO','LLEGADA','REGULARIZAR',
                                                    'CANCELAR')),
    lote_id         bigint REFERENCES transporte.viaje_lotes(id),
    lote_codigo     text,
    campo           text,
    valor_anterior  text,
    valor_nuevo     text,
    actor_id        bigint REFERENCES iam.personas(id),  -- NULL = sistema
    canal           text NOT NULL CHECK (canal IN ('whatsapp','panel','sistema')),
    mensaje_id      bigint REFERENCES core.inbound_messages(id),
    mensaje_texto   text,                          -- copia del mensaje original (el crudo se purga)
    created_at      timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS viaje_historial_viaje ON transporte.viaje_historial (viaje_id, created_at);

CREATE TABLE IF NOT EXISTS transporte.evidencias (
    id                 uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    viaje_id           uuid REFERENCES transporte.viajes(id),   -- NULL = falta asignar
    persona_id         bigint NOT NULL REFERENCES iam.personas(id),
    inbound_message_id bigint NOT NULL UNIQUE REFERENCES core.inbound_messages(id),
    archivo_ruta       text NOT NULL,              -- relativa al volumen media
    mime               text NOT NULL CHECK (mime IN ('image/jpeg','image/png','image/webp')),
    bytes              integer NOT NULL CHECK (bytes > 0),
    sha256             text NOT NULL UNIQUE,       -- detecta la misma foto reenviada
    recibida_en        timestamptz NOT NULL,
    estado             text NOT NULL CHECK (estado IN ('asociada','pendiente_eleccion','sin_asignar',
                                                       'tardia','descartada')),
    asociada_por       bigint REFERENCES iam.personas(id),     -- NULL = automática
    asociada_en        timestamptz,
    nota               text,
    created_at         timestamptz NOT NULL DEFAULT now(),
    CONSTRAINT asociada_con_viaje CHECK (estado <> 'asociada' OR viaje_id IS NOT NULL)
);
CREATE INDEX IF NOT EXISTS evidencias_viaje ON transporte.evidencias (viaje_id);
CREATE INDEX IF NOT EXISTS evidencias_pendientes ON transporte.evidencias (estado)
    WHERE estado IN ('pendiente_eleccion','sin_asignar','tardia');

-- ===================================================================== IA
CREATE TABLE IF NOT EXISTS ia.intenciones (
    codigo                text PRIMARY KEY,
    descripcion           text NOT NULL,
    activa                boolean NOT NULL DEFAULT true,
    usa_ia                boolean NOT NULL DEFAULT true,   -- false = solo parser
    permiso_requerido     text REFERENCES iam.permisos(codigo),
    requiere_confirmacion boolean NOT NULL DEFAULT false
);

CREATE TABLE IF NOT EXISTS ia.llamadas (
    id                 bigserial PRIMARY KEY,
    inbound_message_id bigint REFERENCES core.inbound_messages(id),
    proposito          text NOT NULL,              -- interpretar
    modo               text NOT NULL CHECK (modo IN ('mock','live')),
    modelo             text NOT NULL,
    prompt_version     text NOT NULL,
    schema_version     text NOT NULL,
    input_hash         text NOT NULL,
    salida             jsonb,
    valido             boolean NOT NULL,
    errores            jsonb,
    input_tokens       integer NOT NULL DEFAULT 0,
    output_tokens      integer NOT NULL DEFAULT 0,
    cache_read_tokens  integer NOT NULL DEFAULT 0,
    cache_write_tokens integer NOT NULL DEFAULT 0,
    costo_usd          numeric(12,6) NOT NULL DEFAULT 0,
    latencia_ms        integer,
    intento            smallint NOT NULL DEFAULT 1,
    persona_id         bigint REFERENCES iam.personas(id),   -- para el tope de llamadas por persona
    estado             text NOT NULL DEFAULT 'pendiente'
                       CHECK (estado IN ('pendiente','respondida','procesada','error','expirada')),
    respondida_en      timestamptz,                -- un llamada_id solo acepta un resultado
    created_at         timestamptz NOT NULL DEFAULT now()
);
-- Una sola llamada por mensaje e intento (evita pagar dos veces el mismo mensaje)
CREATE UNIQUE INDEX IF NOT EXISTS llamadas_por_mensaje ON ia.llamadas (inbound_message_id, intento);
CREATE UNIQUE INDEX IF NOT EXISTS llamadas_cache
    ON ia.llamadas (proposito, input_hash, prompt_version, schema_version) WHERE valido AND modo = 'live';
CREATE INDEX IF NOT EXISTS llamadas_por_fecha ON ia.llamadas (created_at);

-- ===================================================================== NOTIFICACIONES
CREATE TABLE IF NOT EXISTS notif.tipos (
    codigo             text PRIMARY KEY,
    nombre             text NOT NULL,
    al_actor           boolean NOT NULL,           -- se envía al actor del evento (registrador, conductor)
    admite_suscripcion boolean NOT NULL,           -- otras personas pueden suscribirse
    permiso_requerido  text REFERENCES iam.permisos(codigo),
    prioridad          smallint NOT NULL DEFAULT 5, -- 1 = más urgente
    respeta_horario    boolean NOT NULL DEFAULT false,
    activo             boolean NOT NULL DEFAULT true
);

CREATE TABLE IF NOT EXISTS notif.variables (
    tipo_codigo text NOT NULL REFERENCES notif.tipos(codigo),
    nombre      text NOT NULL,
    descripcion text NOT NULL,
    ejemplo     text,
    es_lista    boolean NOT NULL DEFAULT false,    -- se usa como sección {{#nombre}}…{{/nombre}}
    campos      text[],                            -- campos de cada elemento de una lista o del fragmento
    PRIMARY KEY (tipo_codigo, nombre)
);

CREATE TABLE IF NOT EXISTS notif.plantillas (
    id                   bigserial PRIMARY KEY,
    tipo_codigo          text NOT NULL REFERENCES notif.tipos(codigo),
    rol_codigo           text REFERENCES iam.roles(codigo),   -- NULL = general del tipo
    canal                text NOT NULL DEFAULT 'whatsapp',
    nombre               text NOT NULL,
    version_publicada_id bigint,                              -- FK abajo
    UNIQUE NULLS NOT DISTINCT (tipo_codigo, rol_codigo, canal)
);

CREATE TABLE IF NOT EXISTS notif.plantilla_versiones (
    id             bigserial PRIMARY KEY,
    plantilla_id   bigint  NOT NULL REFERENCES notif.plantillas(id),
    version        integer NOT NULL,
    cuerpo         text    NOT NULL,               -- Mustache
    fragmento_lote text,                           -- plantilla de cada lote para {{detalle_lotes}}
    estado         text    NOT NULL CHECK (estado IN ('borrador','publicada','archivada')),
    nota           text,
    creado_por     bigint REFERENCES iam.personas(id),
    created_at     timestamptz NOT NULL DEFAULT now(),
    UNIQUE (plantilla_id, version)
);
CREATE UNIQUE INDEX IF NOT EXISTS una_version_publicada ON notif.plantilla_versiones (plantilla_id)
    WHERE estado = 'publicada';
ALTER TABLE notif.plantillas DROP CONSTRAINT IF EXISTS plantillas_version_publicada_fk;
ALTER TABLE notif.plantillas ADD CONSTRAINT plantillas_version_publicada_fk
    FOREIGN KEY (version_publicada_id) REFERENCES notif.plantilla_versiones(id);

CREATE TABLE IF NOT EXISTS notif.suscripciones (
    id          bigserial PRIMARY KEY,
    persona_id  bigint NOT NULL REFERENCES iam.personas(id),
    tipo_codigo text   NOT NULL REFERENCES notif.tipos(codigo),
    fundo_id    bigint REFERENCES transporte.fundos(id),       -- NULL = todos sus fundos permitidos
    activa      boolean NOT NULL DEFAULT true,
    updated_at  timestamptz NOT NULL DEFAULT now(),
    UNIQUE NULLS NOT DISTINCT (persona_id, tipo_codigo, fundo_id)
);

-- Valores sugeridos al asignar un rol (no se aplican solos)
CREATE TABLE IF NOT EXISTS notif.suscripciones_rol (
    rol         text NOT NULL REFERENCES iam.roles(codigo),
    tipo_codigo text NOT NULL REFERENCES notif.tipos(codigo),
    PRIMARY KEY (rol, tipo_codigo)
);

-- Cola de salida (outbox v2; reemplaza en uso a core.outbox de la 001)
CREATE TABLE IF NOT EXISTS notif.mensajes_salida (
    id                   bigserial PRIMARY KEY,
    tipo_codigo          text NOT NULL REFERENCES notif.tipos(codigo),
    referencia           text NOT NULL,            -- viaje:<uuid>:v<version> | consolidado:2026-11-28 …
    viaje_id             uuid REFERENCES transporte.viajes(id),
    persona_id           bigint NOT NULL REFERENCES iam.personas(id),
    identidad_id         bigint NOT NULL REFERENCES iam.identidades(id),
    canal                text NOT NULL,
    prioridad            smallint NOT NULL DEFAULT 5,
    plantilla_version_id bigint REFERENCES notif.plantilla_versiones(id),
    cuerpo               text NOT NULL,
    es_prueba            boolean NOT NULL DEFAULT false,
    dedupe_key           text NOT NULL UNIQUE,     -- tipo|referencia|persona (formatos en reglas-negocio RN-8.4)
    -- reintentar = espera otro intento; fallido = final; incierto = reservado y sin resultado (no se reenvía solo)
    estado               text NOT NULL DEFAULT 'pendiente'
                         CHECK (estado IN ('pendiente','enviando','reintentar','enviado','simulado','fallido',
                                           'incierto','cancelado')),
    programado_para      timestamptz NOT NULL DEFAULT now(),   -- horario de envío
    intentos             smallint NOT NULL DEFAULT 0,
    max_intentos         smallint NOT NULL DEFAULT 4,   -- 1 envío + 3 reintentos
    proximo_intento      timestamptz NOT NULL DEFAULT now(),
    bloqueado_hasta      timestamptz,
    provider_message_id  text,
    ultimo_error         text,
    enviado_en           timestamptz,
    created_at           timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS mensajes_salida_cola
    ON notif.mensajes_salida (prioridad, proximo_intento, programado_para) WHERE estado IN ('pendiente','reintentar');
CREATE INDEX IF NOT EXISTS mensajes_salida_enviando
    ON notif.mensajes_salida (bloqueado_hasta) WHERE estado = 'enviando';
CREATE INDEX IF NOT EXISTS mensajes_salida_viaje ON notif.mensajes_salida (viaje_id);
CREATE INDEX IF NOT EXISTS mensajes_salida_persona ON notif.mensajes_salida (persona_id, created_at DESC);

-- ===================================================================== CONFIGURACIÓN (ADR-012)
CREATE TABLE IF NOT EXISTS config.definiciones (
    clave       text PRIMARY KEY,
    grupo       text NOT NULL,                     -- seguimiento, cola, ia, notificaciones …
    tipo        text NOT NULL CHECK (tipo IN ('entero','decimal','booleano','texto','hora','json')),
    unidad      text,                              -- min, h, ms, USD
    minimo      numeric,
    maximo      numeric,
    por_defecto jsonb NOT NULL,
    alcances    text[] NOT NULL DEFAULT '{global}', -- global, fundo, destino, ruta
    descripcion text NOT NULL
);

CREATE TABLE IF NOT EXISTS config.parametros (
    id          bigserial PRIMARY KEY,
    clave       text  NOT NULL REFERENCES config.definiciones(clave),
    fundo_id    bigint REFERENCES transporte.fundos(id),
    destino_id  bigint REFERENCES transporte.destinos(id),
    ruta_id     bigint REFERENCES transporte.rutas(id),
    valor       jsonb NOT NULL,
    updated_by  bigint REFERENCES iam.personas(id),
    updated_at  timestamptz NOT NULL DEFAULT now(),
    CONSTRAINT un_solo_alcance CHECK (num_nonnulls(fundo_id, destino_id, ruta_id) <= 1),
    UNIQUE NULLS NOT DISTINCT (clave, fundo_id, destino_id, ruta_id)
);

-- Resolución: ruta → destino → fundo → global → por defecto
CREATE OR REPLACE FUNCTION config.valor(p_clave text, p_fundo bigint DEFAULT NULL,
                                        p_destino bigint DEFAULT NULL, p_ruta bigint DEFAULT NULL)
RETURNS jsonb LANGUAGE sql STABLE AS $$
    SELECT COALESCE(
        (SELECT valor FROM config.parametros WHERE clave = p_clave AND ruta_id = p_ruta),
        (SELECT valor FROM config.parametros WHERE clave = p_clave AND destino_id = p_destino),
        (SELECT valor FROM config.parametros WHERE clave = p_clave AND fundo_id = p_fundo),
        (SELECT valor FROM config.parametros
          WHERE clave = p_clave AND fundo_id IS NULL AND destino_id IS NULL AND ruta_id IS NULL),
        (SELECT por_defecto FROM config.definiciones WHERE clave = p_clave));
$$;

-- ===================================================================== AUDITORÍA Y OPERACIÓN
CREATE TABLE IF NOT EXISTS core.audit_log (
    id          bigserial PRIMARY KEY,
    actor_id    bigint REFERENCES iam.personas(id),  -- NULL = sistema
    canal       text NOT NULL CHECK (canal IN ('whatsapp','panel','sistema')),
    accion      text NOT NULL,                       -- persona.crear, parametro.cambiar, evidencia.ver …
    entidad     text NOT NULL,
    entidad_id  text NOT NULL,
    antes       jsonb,
    despues     jsonb,
    ip          inet,
    created_at  timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS audit_log_entidad ON core.audit_log (entidad, entidad_id, created_at);

CREATE TABLE IF NOT EXISTS core.error_log (
    id               bigserial PRIMARY KEY,
    origen           text NOT NULL,                  -- workflow n8n o servicio del backend
    detalle_origen   text,
    n8n_execution_id text,
    mensaje_id       bigint,
    error            text NOT NULL,
    detalle          jsonb,
    created_at       timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS core.tareas_ejecuciones (
    id           bigserial PRIMARY KEY,
    tarea        text NOT NULL,                      -- seguimiento, consolidado, presupuesto, mantenimiento
    iniciada_en  timestamptz NOT NULL DEFAULT now(),
    terminada_en timestamptz,
    estado       text NOT NULL CHECK (estado IN ('en_curso','ok','error','omitida')),
    resumen      jsonb
);

-- ===================================================================== DATOS DE CONFIGURACIÓN INICIAL
INSERT INTO iam.roles (codigo, nombre) VALUES
    ('ADMIN','Administrador'), ('REGISTRADOR','Registrador'), ('CONDUCTOR','Conductor'),
    ('JEFE_FUNDO','Jefe de fundo'), ('GERENTE','Gerente')
ON CONFLICT DO NOTHING;

INSERT INTO iam.permisos (codigo, modulo, descripcion, por_fundo) VALUES
    ('viaje.registrar',            'viajes',         'Registrar salidas', true),
    ('viaje.corregir',             'viajes',         'Corregir viajes', true),
    ('viaje.cancelar',             'viajes',         'Cancelar viajes', true),
    ('viaje.ver',                  'viajes',         'Ver viajes en el panel', true),
    ('viaje.regularizar',          'viajes',         'Regularizar viajes cerrados automáticamente', true),
    ('llegada.registrar',          'llegadas',       'Enviar fotos de llegada', true),
    ('evidencia.ver',              'llegadas',       'Ver fotos de evidencia', true),
    ('evidencia.asignar',          'llegadas',       'Asignar evidencias sin viaje', true),
    ('panel.acceso',               'panel',          'Ingresar al panel', false),
    ('panel.personas',             'panel',          'Gestionar personas, números y roles', false),
    ('panel.permisos',             'panel',          'Editar la matriz de permisos', false),
    ('panel.roles.admin',          'panel',          'Asignar el rol ADMIN o permisos que uno no tiene', false),
    ('panel.catalogos',            'panel',          'Gestionar fundos, destinos, rutas y variedades', false),
    ('panel.parametros',           'panel',          'Editar parámetros operativos', false),
    ('panel.plantillas.editar',    'panel',          'Editar plantillas (borradores)', false),
    ('panel.plantillas.publicar',  'panel',          'Publicar o restaurar plantillas', false),
    ('panel.plantillas.prueba',    'panel',          'Enviar mensajes de prueba', false),
    ('panel.monitor',              'panel',          'Ver el monitor de operaciones', true),
    ('panel.cola',                 'panel',          'Reintentar o cancelar mensajes', false),
    ('panel.ia',                   'panel',          'Ver consumo de IA', false),
    ('notif.viaje.salida',         'notificaciones', 'Recibir salidas', true),
    ('notif.viaje.llegada',        'notificaciones', 'Recibir llegadas', true),
    ('notif.viaje.correccion',     'notificaciones', 'Recibir correcciones', true),
    ('notif.viaje.cancelacion',    'notificaciones', 'Recibir cancelaciones', true),
    ('notif.viaje.alerta_demora',  'notificaciones', 'Recibir alertas por demora', true),
    ('notif.viaje.recordatorio',   'notificaciones', 'Recibir copia de recordatorios', true),
    ('notif.viaje.cierre_automatico',    'notificaciones', 'Recibir cierres automáticos', true),
    ('notif.reporte.consolidado',  'notificaciones', 'Recibir el consolidado diario', true),
    ('notif.sistema.alerta',       'notificaciones', 'Recibir alertas operativas', false)
ON CONFLICT DO NOTHING;

INSERT INTO iam.rol_permisos (rol, permiso)
SELECT r.rol, p.codigo FROM (VALUES
    ('ADMIN',       '%'),
    ('REGISTRADOR', 'viaje.registrar'), ('REGISTRADOR', 'viaje.corregir'), ('REGISTRADOR', 'viaje.cancelar'),
    ('CONDUCTOR',   'llegada.registrar'),
    ('JEFE_FUNDO',  'viaje.%'), ('JEFE_FUNDO', 'evidencia.%'), ('JEFE_FUNDO', 'panel.acceso'),
    ('JEFE_FUNDO',  'panel.monitor'), ('JEFE_FUNDO', 'notif.viaje.%'), ('JEFE_FUNDO', 'notif.reporte.%'),
    ('GERENTE',     'viaje.ver'), ('GERENTE', 'evidencia.ver'), ('GERENTE', 'panel.acceso'),
    ('GERENTE',     'panel.monitor'), ('GERENTE', 'panel.ia'), ('GERENTE', 'notif.%')
) AS r(rol, patron)
JOIN iam.permisos p ON p.codigo LIKE r.patron
WHERE NOT (r.rol = 'GERENTE' AND p.codigo = 'notif.sistema.alerta')
ON CONFLICT DO NOTHING;

INSERT INTO notif.tipos (codigo, nombre, al_actor, admite_suscripcion, permiso_requerido, prioridad, respeta_horario) VALUES
    ('viaje.salida',             'Salida de camión',          false, true,  'notif.viaje.salida',        5, false),
    ('viaje.llegada',            'Llegada de camión',         false, true,  'notif.viaje.llegada',       5, false),
    ('viaje.correccion',         'Corrección de viaje',       false, true,  'notif.viaje.correccion',    5, false),
    ('viaje.cancelacion',        'Cancelación de viaje',      false, true,  'notif.viaje.cancelacion',   5, false),
    ('viaje.alerta_demora',      'Alerta por demora',         false, true,  'notif.viaje.alerta_demora', 3, true),
    ('viaje.recordatorio',       'Recordatorio de llegada',   true,  true,  'notif.viaje.recordatorio',  4, true),
    ('viaje.cierre_automatico',  'Cierre automático',         false, true,  'notif.viaje.cierre_automatico',   5, true),
    ('reporte.consolidado',      'Consolidado diario',        false, true,  'notif.reporte.consolidado', 6, true),
    ('sistema.alerta',           'Alerta operativa',          false, true,  'notif.sistema.alerta',      2, false),
    ('registro.confirmacion',    'Confirmación al registrador', true, false, NULL, 1, false),
    ('conversacion.pregunta',    'Pregunta de aclaración',    true,  false, NULL, 1, false),
    ('operacion.confirmar',      'Pedido de confirmación',    true,  false, NULL, 1, false),
    ('operacion.resultado',      'Resultado de una operación', true, false, NULL, 1, false),
    ('llegada.acuse',            'Acuse de llegada al conductor', true, false, NULL, 2, false)
ON CONFLICT DO NOTHING;

-- Variables comunes a los eventos de viaje
INSERT INTO notif.variables (tipo_codigo, nombre, descripcion, ejemplo, es_lista)
SELECT t.codigo, v.nombre, v.descripcion, v.ejemplo, v.es_lista
FROM notif.tipos t
CROSS JOIN (VALUES
    ('codigo_viaje',     'Código del viaje',                'PRC-261128-007', false),
    ('placa',            'Placa',                           'F9J-813',        false),
    ('marca',            'Marca del vehículo',              'JAC',            false),
    ('conductor',        'Nombre del conductor',            'Jaime Lionel Ruiz Qqueso', false),
    ('licencia',         'Licencia del conductor',          'F43099008',      false),
    ('fundo',            'Fundo',                           'PROCOM',         false),
    ('destino',          'Destino',                         'SAFCO',          false),
    ('fecha_salida',     'Fecha de salida (dd/mm/aaaa)',    '28/11/2026',     false),
    ('hora_salida',      'Hora de salida (HH:mm)',          '08:59',          false),
    ('detalle_lotes',    'Lotes con el fragmento de lote',  'Lote: H5 …',     false),
    ('lotes',            'Lista de lotes (lote, variedad, jabas, parihuelas)', NULL, true),
    ('total_jabas',      'Total de jabas',                  '500',            false),
    ('total_parihuelas', 'Total de parihuelas',             '10',             false),
    ('total_ganchos',    'Ganchos',                         '0',              false),
    ('total_cobertores', 'Cobertores',                      '10',             false),
    ('estado_viaje',     'Estado del viaje',                'En tránsito',    false)
) AS v(nombre, descripcion, ejemplo, es_lista)
WHERE t.codigo LIKE 'viaje.%' OR t.codigo IN ('registro.confirmacion','llegada.acuse','operacion.resultado')
ON CONFLICT DO NOTHING;

INSERT INTO notif.variables (tipo_codigo, nombre, descripcion, ejemplo, es_lista) VALUES
    ('viaje.llegada', 'fecha_llegada',   'Fecha de llegada',            '28/11/2026', false),
    ('viaje.llegada', 'hora_llegada',    'Hora de llegada',             '10:42',      false),
    ('viaje.llegada', 'tiempo_traslado', 'Tiempo de traslado (h:mm)',   '1:43',       false),
    ('viaje.llegada', 'cantidad_fotos',  'Fotos recibidas',             '2',          false),
    ('viaje.correccion', 'detalle_cambios', 'Cambios en texto',         'Placa: B67-908 → B67-910', false),
    ('viaje.correccion', 'cambios',      'Lista de cambios (campo, antes, despues)', NULL, true),
    ('viaje.correccion', 'corregido_por', 'Quién corrigió',             'Registrador Prueba', false),
    ('viaje.cancelacion', 'motivo',      'Motivo de la cancelación',    'Camión averiado', false),
    ('viaje.cancelacion', 'cancelado_por', 'Quién canceló',             'Registrador Prueba', false),
    ('viaje.alerta_demora', 'minutos_demora', 'Minutos sobre el tiempo estimado', '45', false),
    ('viaje.recordatorio', 'numero_recordatorio', 'Número de recordatorio', '2',    false),
    ('viaje.cierre_automatico', 'horas_sin_evidencia', 'Horas sin evidencia', '12', false),
    ('reporte.consolidado', 'fecha',     'Fecha del consolidado',       '28/11/2026', false),
    ('reporte.consolidado', 'total_viajes', 'Viajes del día',           '18',         false),
    ('reporte.consolidado', 'total_jabas', 'Jabas del día',             '7 450',      false),
    ('reporte.consolidado', 'fundos',    'Lista por fundo (fundo, viajes, jabas, parihuelas)', NULL, true),
    ('sistema.alerta', 'titulo',         'Título de la alerta',         'Cola detenida', false),
    ('sistema.alerta', 'detalle',        'Detalle',                     '12 mensajes con error', false),
    ('viaje.llegada', 'regularizado',    'Sí si la llegada fue regularizada', 'No',   false),
    ('viaje.cierre_automatico', 'cierre_motivo', 'Motivo del cierre',  'Sin evidencia en 12 h', false)
ON CONFLICT DO NOTHING;

-- Campos de cada elemento de las listas y del fragmento de lote
UPDATE notif.variables SET campos = '{lote,variedad,jabas,parihuelas}' WHERE nombre IN ('lotes','detalle_lotes');
UPDATE notif.variables SET campos = '{campo,lote,antes,despues}'      WHERE nombre = 'cambios';
UPDATE notif.variables SET campos = '{fundo,viajes,jabas,parihuelas}'  WHERE nombre = 'fundos';

-- Variables de los mensajes al actor (confirmaciones, preguntas, resultados)
INSERT INTO notif.variables (tipo_codigo, nombre, descripcion, ejemplo, es_lista, campos)
SELECT t.tipo, v.nombre, v.descripcion, v.ejemplo, v.es_lista, v.campos
FROM (VALUES ('operacion.confirmar'), ('operacion.resultado'), ('conversacion.pregunta')) AS t(tipo)
CROSS JOIN (VALUES
    ('codigo_viaje', 'Código del viaje',             'PRC-261128-007', false, NULL::text[]),
    ('placa',        'Placa',                        'F9J-813',        false, NULL),
    ('destino',      'Destino',                      'SAFCO',          false, NULL),
    ('cambios',      'Lista de cambios',             NULL,             true,  '{numero,campo,lote,antes,despues}'),
    ('opciones',     'Opciones numeradas',           NULL,             true,  '{numero,texto}'),
    ('pregunta',     'Texto de la pregunta',         '¿Cuál es la placa correcta?', false, NULL),
    ('resultado',    'Resultado o error en palabras', 'Cambios aplicados', false, NULL)
) AS v(nombre, descripcion, ejemplo, es_lista, campos)
ON CONFLICT DO NOTHING;

-- Plantilla de salida por defecto: formato acordado
WITH p AS (
    INSERT INTO notif.plantillas (tipo_codigo, rol_codigo, canal, nombre)
    VALUES ('viaje.salida', NULL, 'whatsapp', 'Salida de camión (general)')
    ON CONFLICT DO NOTHING RETURNING id
), v AS (
    INSERT INTO notif.plantilla_versiones (plantilla_id, version, cuerpo, fragmento_lote, estado, nota)
    SELECT id, 1, $tpl$🚛 SALIDA DE CAMIÓN
📅 Fecha: {{fecha_salida}}
🕒 Hora: {{hora_salida}}
🏡 Fundo: {{fundo}}
📍 Destino: {{destino}}
🚘 Placa: {{placa}}
Marca: {{marca}}
👤 Conductor: {{conductor}}
Licencia: {{licencia}}
🍇 Detalle de carga
{{detalle_lotes}}
📊 TOTALES
Jabas: {{total_jabas}}
Parihuelas: {{total_parihuelas}}
Ganchos: {{total_ganchos}}
Cobertores: {{total_cobertores}}$tpl$,
           $frag$Lote: {{lote}}
Variedad: {{variedad}}
Jabas: {{jabas}}
Parihuelas: {{parihuelas}}$frag$,
           'publicada', 'Formato acordado en los requerimientos'
    FROM p RETURNING id
)
SELECT count(*) FROM v;
-- (sentencia aparte: un UPDATE no ve las filas insertadas por un CTE de la misma sentencia)
UPDATE notif.plantillas pl
   SET version_publicada_id = pv.id
  FROM notif.plantilla_versiones pv
 WHERE pv.plantilla_id = pl.id AND pv.estado = 'publicada' AND pl.version_publicada_id IS NULL;

INSERT INTO notif.suscripciones_rol (rol, tipo_codigo) VALUES
    ('JEFE_FUNDO','viaje.salida'), ('JEFE_FUNDO','viaje.llegada'), ('JEFE_FUNDO','viaje.correccion'),
    ('JEFE_FUNDO','viaje.cancelacion'), ('JEFE_FUNDO','viaje.alerta_demora'),
    ('GERENTE','reporte.consolidado'),
    ('ADMIN','sistema.alerta'), ('ADMIN','viaje.cierre_automatico')
ON CONFLICT DO NOTHING;

INSERT INTO ia.intenciones (codigo, descripcion, usa_ia, permiso_requerido, requiere_confirmacion, activa) VALUES
    ('registro_salida',  'Registrar la salida de un camión',              true,  'viaje.registrar', false, true),
    ('correccion_viaje', 'Editar campos, lotes o cantidades de un viaje', true,  'viaje.corregir',  true,  true),
    ('cancelar_viaje',   'Cancelar un viaje',                             true,  'viaje.cancelar',  true,  true),
    ('respuesta',        'Respuesta a una pregunta pendiente',            true,  NULL,              false, true),
    ('confirmacion',     'Sí / No a una confirmación pendiente',          false, NULL,              false, true),
    ('seleccion_opcion', 'Elección de una opción numerada',               false, NULL,              false, true),
    ('consulta_viaje',   'Consulta en lenguaje natural (futuro)',         true,  'viaje.ver',       false, false),
    ('irrelevante',      'Saludo, agradecimiento o mensaje sin operación', true, NULL,              false, true),
    ('desconocida',      'No se pudo determinar',                         true,  NULL,              false, true)
ON CONFLICT DO NOTHING;

INSERT INTO config.definiciones (clave, grupo, tipo, unidad, minimo, maximo, por_defecto, alcances, descripcion) VALUES
    ('seguimiento.tiempo_estimado_min',      'seguimiento', 'entero', 'min', 10, 1440, '180', '{global,fundo,destino}', 'Tiempo de traslado cuando la ruta no lo define'),
    ('seguimiento.tolerancia_min',           'seguimiento', 'entero', 'min', 0, 600, '30', '{global,fundo,destino,ruta}', 'Margen sobre el tiempo estimado antes de pasar a LLEGADA_PENDIENTE'),
    ('seguimiento.recordatorio_intervalo_min','seguimiento', 'entero', 'min', 10, 600, '30', '{global,fundo,destino,ruta}', 'Intervalo entre recordatorios al conductor'),
    ('seguimiento.recordatorios_max',        'seguimiento', 'entero', NULL, 0, 10, '3', '{global,fundo,destino,ruta}', 'Cantidad máxima de recordatorios'),
    ('seguimiento.alerta_tras_min',          'seguimiento', 'entero', 'min', 0, 1440, '60', '{global,fundo,destino,ruta}', 'Minutos en LLEGADA_PENDIENTE antes de alertar a responsables'),
    ('seguimiento.cierre_tras_h',            'seguimiento', 'entero', 'h', 1, 168, '12', '{global,fundo,destino,ruta}', 'Horas desde la salida para el cierre automático'),
    ('seguimiento.evidencia_tardia_h',       'seguimiento', 'entero', 'h', 1, 720, '72', '{global,fundo}', 'Horas tras el cierre en que una foto se trata como evidencia tardía'),
    ('seguimiento.fotos_adicionales_min',    'seguimiento', 'entero', 'min', 0, 120, '15', '{global}', 'Ventana para sumar más fotos a la misma llegada'),
    ('viaje.ventana_correccion_h',           'viajes', 'entero', 'h', 1, 720, '48', '{global,fundo}', 'Horas desde la salida en que se acepta corregir por WhatsApp'),
    ('viaje.nueva_salida_cierra_anterior',   'viajes', 'booleano', NULL, NULL, NULL, 'true', '{global,fundo}', 'Una nueva salida de la misma placa cierra la anterior sin llegada confirmada'),
    ('operaciones.confirmar',                'viajes', 'texto', NULL, NULL, NULL, '"ia_multiple_o_destructiva"', '{global}', 'Cuándo pedir confirmación: siempre | ia_multiple_o_destructiva | solo_destructiva'),
    ('conversacion.ttl_min',                 'conversacion', 'entero', 'min', 5, 240, '30', '{global}', 'Vencimiento de una conversación sin respuesta'),
    ('cola.intervalo_ms',                    'cola', 'entero', 'ms', 1000, 60000, '4000', '{global}', 'Pausa mínima entre envíos'),
    ('cola.jitter_ms',                       'cola', 'entero', 'ms', 0, 30000, '2000', '{global}', 'Variación aleatoria de la pausa'),
    ('cola.lote',                            'cola', 'entero', NULL, 1, 50, '10', '{global}', 'Mensajes por ciclo del despachador'),
    ('cola.max_intentos',                    'cola', 'entero', NULL, 1, 10, '4', '{global}', 'Intentos totales por mensaje (1 envío + reintentos)'),
    ('cola.bloqueo_s',                       'cola', 'entero', 's', 30, 600, '120', '{global}', 'Reserva de un mensaje; vencida sin resultado pasa a incierto'),
    ('cola.backoff_s',                       'cola', 'json', 's', NULL, NULL, '[30, 120, 600]', '{global}', 'Espera antes de cada reintento'),
    ('notificaciones.horario',               'notificaciones', 'json', NULL, NULL, NULL, '{"inicio": "06:00", "fin": "21:00"}', '{global,fundo}', 'Horario para tipos que respetan horario'),
    ('consolidado.hora',                     'notificaciones', 'hora', NULL, NULL, NULL, '"20:00"', '{global}', 'Hora del consolidado diario'),
    ('automatizacion.seguimiento.activa',    'automatizaciones', 'booleano', NULL, NULL, NULL, 'true', '{global,fundo}', 'Seguimiento, recordatorios y cierre automático'),
    ('automatizacion.consolidado.activa',    'automatizaciones', 'booleano', NULL, NULL, NULL, 'false', '{global}', 'Consolidado diario'),
    ('automatizacion.ia.activa',             'automatizaciones', 'booleano', NULL, NULL, NULL, 'true', '{global}', 'Uso de la IA (se apaga al superar el tope)'),
    ('ia.modelo',                            'ia', 'texto', NULL, NULL, NULL, '"claude-haiku-5-5"', '{global}', 'Modelo de interpretación'),
    ('ia.presupuesto.mensual_usd',           'ia', 'decimal', 'USD', 0, 20, '20', '{global}', 'Tope mensual'),
    ('ia.presupuesto.diario_usd',            'ia', 'decimal', 'USD', 0, 5, '1', '{global}', 'Tope diario'),
    ('ia.max_llamadas_persona_dia',          'ia', 'entero', NULL, 0, 500, '30', '{global}', 'Llamadas a la IA por persona y día'),
    ('ia.reactivar_cada_mes',                'ia', 'booleano', NULL, NULL, NULL, 'true', '{global}', 'Reactivar la IA el día 1 si se apagó por el tope mensual'),
    ('ia.max_lotes_texto_libre',             'ia', 'entero', NULL, 1, 50, '12', '{global}', 'Con más lotes en texto libre se pide el formato estándar en vez de usar IA'),
    ('inbound.dedupe_ventana_min',           'mensajes', 'entero', 'min', 0, 120, '10', '{global}', 'Mismo texto de la misma persona en esta ventana = duplicado'),
    ('inbound.atascado_min',                 'mensajes', 'entero', 'min', 2, 120, '10', '{global}', 'Minutos para considerar atascado un mensaje en proceso'),
    ('llegada.desfase_max_min',              'seguimiento', 'entero', 'min', 1, 240, '10', '{global}', 'Diferencia máxima entre envío y recepción para que la hora de llegada sea confiable'),
    ('ia.alertas_pct',                       'ia', 'json', '%', NULL, NULL, '[50, 80, 100]', '{global}', 'Umbrales de alerta del gasto mensual'),
    ('ia.precios',                           'ia', 'json', 'USD/MTok', NULL, NULL, '{"claude-haiku-5-5": {"in": 0.10, "out": 0.50}, "claude-sonnet-5-5": {"in": 2.00, "out": 10.00}}', '{global}', 'Precios para calcular el costo'),
    ('retencion.mensajes_crudos_dias',       'retencion', 'entero', 'días', 7, 365, '90', '{global}', 'Días que se conserva el payload crudo'),
    ('retencion.fotos_meses',                'retencion', 'entero', 'meses', 1, 120, '12', '{global}', 'Meses que se conservan las fotos'),
    ('retencion.cola_dias',                  'retencion', 'entero', 'días', 30, 730, '180', '{global}', 'Días que se conservan los mensajes enviados'),
    ('retencion.ia_llamadas_meses',          'retencion', 'entero', 'meses', 1, 60, '12', '{global}', 'Meses que se conserva el registro de llamadas a la IA')
ON CONFLICT DO NOTHING;

-- ===================================================================== REPORTING (sin teléfonos)
CREATE OR REPLACE VIEW reporting.viajes AS
SELECT v.id, v.codigo, f.codigo AS fundo, d.codigo AS destino, ve.placa_display AS placa, ve.marca,
       c.nombre AS conductor, v.fecha_salida, v.numero_viaje_dia, v.estado,
       v.total_jabas, v.total_parihuelas, v.ganchos, v.cobertores,
       v.llegada_en, v.llegada_fuente, v.llegada_confiable, v.tiempo_traslado_min, v.regularizado,
       v.interpretado_por, v.version
  FROM transporte.viajes v
  JOIN transporte.fundos f      ON f.id = v.fundo_id
  JOIN transporte.destinos d    ON d.id = v.destino_id
  JOIN transporte.vehiculos ve  ON ve.id = v.vehiculo_id
  JOIN transporte.conductores c ON c.id = v.conductor_id;

-- Una fila por lote: misma forma que el Excel y la PWA actuales
CREATE OR REPLACE VIEW reporting.viaje_lotes AS
SELECT rv.codigo, (rv.fecha_salida AT TIME ZONE 'America/Lima')::date AS fecha, rv.fundo, l.lote_codigo AS lote,
       va.nombre AS variedad, l.jabas, l.parihuelas, rv.placa, rv.conductor, rv.marca,
       rv.destino, rv.fecha_salida AS salida, rv.llegada_en AS llegada, rv.estado,
       rv.ganchos, rv.cobertores, rv.numero_viaje_dia
  FROM reporting.viajes rv
  JOIN transporte.viaje_lotes l ON l.viaje_id = rv.id AND NOT l.eliminado
  JOIN transporte.variedades va ON va.id = l.variedad_id;

-- ===================================================================== ROLES DE ACCESO
-- Se crean sin LOGIN. scripts/db-activar-usuarios.sh les asigna LOGIN y contraseña tomada de .env.
--   app       : backend y panel (Laravel). Lee y escribe el negocio; no toca el esquema n8n.
--   bi_reader : Power BI. Solo lee el esquema reporting (sin teléfonos ni licencias).
DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'app') THEN
        CREATE ROLE app NOLOGIN;
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'bi_reader') THEN
        CREATE ROLE bi_reader NOLOGIN;
    END IF;
    EXECUTE format('GRANT CONNECT ON DATABASE %I TO app, bi_reader', current_database());
END $$;

GRANT USAGE ON SCHEMA core, iam, transporte, notif, ia, config, reporting, panel TO app;
GRANT CREATE ON SCHEMA panel TO app;   -- Laravel crea aquí sus tablas (usuarios del panel, sesiones, jobs)
GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA core, iam, transporte, notif, ia, config TO app;
GRANT SELECT ON ALL TABLES IN SCHEMA reporting TO app;
GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA core, iam, transporte, notif, ia, config TO app;
GRANT EXECUTE ON ALL FUNCTIONS IN SCHEMA transporte, config TO app;
-- Auditoría de solo inserción: el backend no puede alterar ni borrar el historial
REVOKE UPDATE, DELETE ON core.audit_log, transporte.viaje_historial FROM app;

GRANT USAGE ON SCHEMA reporting TO bi_reader;
GRANT SELECT ON ALL TABLES IN SCHEMA reporting TO bi_reader;

-- Objetos que creen migraciones futuras (con el usuario administrador) heredan los mismos permisos
ALTER DEFAULT PRIVILEGES IN SCHEMA core, iam, transporte, notif, ia, config
    GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO app;
ALTER DEFAULT PRIVILEGES IN SCHEMA core, iam, transporte, notif, ia, config
    GRANT USAGE, SELECT ON SEQUENCES TO app;
ALTER DEFAULT PRIVILEGES IN SCHEMA reporting GRANT SELECT ON TABLES TO app, bi_reader;
