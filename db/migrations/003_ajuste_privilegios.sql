-- =====================================================================================
-- 003_ajuste_privilegios.sql — Mínimo privilegio para los roles creados en la 002 (revisión qa-seguridad, fase 3.1).
-- Solo restringe permisos; no crea ni borra datos. Idempotente.
-- CONVENCIÓN: todas las migraciones se ejecutan con el usuario administrador (POSTGRES_USER); los privilegios por
-- defecto (ALTER DEFAULT PRIVILEGES) solo aplican a los objetos que crea ese rol.
-- CONVENCIÓN: toda tabla nueva de auditoría o historial debe revocar UPDATE y DELETE a `app` en su migración
-- (tests/sql/ca_b_integridad.sql lo verifica para los nombres *audit* e *historial*).
-- =====================================================================================

-- 1. Acceso a la BD solo para roles explícitos (los superusuarios, como n8n hoy, no se ven afectados)
DO $$
BEGIN
    EXECUTE format('REVOKE CONNECT, TEMPORARY ON DATABASE %I FROM PUBLIC', current_database());
    EXECUTE format('GRANT CONNECT ON DATABASE %I TO app, bi_reader', current_database());
    EXECUTE format('GRANT TEMPORARY ON DATABASE %I TO app', current_database());
END $$;
REVOKE ALL ON SCHEMA public FROM PUBLIC;

-- 2. Las tablas de la fase 2 (migración 001) no son del backend v2: sin acceso para app
REVOKE ALL ON core.flows, core.recipients, core.inbound_events, core.ai_results, core.outbox, core.executions FROM app;
DO $$
DECLARE s record;
BEGIN
    -- secuencias que pertenecen a las tablas de la 001
    FOR s IN SELECT sc.relname FROM pg_class sc
               JOIN pg_depend d ON d.objid = sc.oid AND d.classid = 'pg_class'::regclass AND d.deptype IN ('a','i')
               JOIN pg_class t  ON t.oid = d.refobjid
               JOIN pg_namespace n ON n.oid = t.relnamespace
              WHERE sc.relkind = 'S' AND n.nspname = 'core'
                AND t.relname IN ('flows','recipients','inbound_events','ai_results','outbox','executions')
    LOOP
        EXECUTE format('REVOKE ALL ON SEQUENCE core.%I FROM app', s.relname);
    END LOOP;
END $$;

-- 3. Baja lógica: sin DELETE físico salvo donde hay un caso de uso (configuración editable y purgas de retención)
REVOKE DELETE ON ALL TABLES IN SCHEMA core, iam, transporte, notif, ia, config FROM app;
GRANT DELETE ON
    iam.rol_permisos, iam.persona_roles, iam.persona_permisos,      -- matriz y asignaciones editables
    notif.suscripciones, notif.suscripciones_rol,                    -- preferencias de notificación
    config.parametros,                                               -- volver al valor heredado
    core.conversaciones,                                             -- conversaciones vencidas
    notif.mensajes_salida, ia.llamadas, core.error_log, core.tareas_ejecuciones   -- retención
  TO app;
ALTER DEFAULT PRIVILEGES IN SCHEMA core, iam, transporte, notif, ia, config REVOKE DELETE ON TABLES FROM app;

-- 4. Reafirmar la auditoría de solo inserción (por si un GRANT posterior la amplió)
REVOKE UPDATE, DELETE, TRUNCATE ON core.audit_log, transporte.viaje_historial FROM app;
