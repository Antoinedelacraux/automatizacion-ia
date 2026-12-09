-- =====================================================================================
-- PROPUESTA (no aplicada): usuario de BD propio para n8n, limitado a su esquema `n8n`.
-- Hallazgo 14 de qa-seguridad: hoy n8n se conecta con el usuario administrador y podría leer todo el negocio.
-- Con la arquitectura v2 n8n no necesita las tablas de negocio: habla con el backend por la API interna.
--
-- Por qué no se aplicó en la fase 3.1: requiere cambiar la configuración del contenedor de n8n
-- (DB_POSTGRESDB_USER/PASSWORD en infra/docker/docker-compose.yml y una contraseña nueva en .env) y
-- reiniciarlo. Es un cambio sobre un servicio existente: necesita tu autorización expresa.
--
-- Pasos cuando se autorice:
--   1. Respaldo (scripts de respaldo, como antes de la 002).
--   2. Agregar N8N_DB_PASSWORD (≥ 16 caracteres) a .env  ← lo hace el usuario.
--   3. Ejecutar este archivo con el usuario administrador, pasando la contraseña como variable de psql
--      leída del entorno (\getenv), igual que scripts/db-activar-usuarios.sh.
--   4. En docker-compose: DB_POSTGRESDB_USER: n8n_app y DB_POSTGRESDB_PASSWORD: ${N8N_DB_PASSWORD};
--      `docker compose up -d n8n` y comprobar /healthz, el login y el MCP.
--   5. Reversión: volver a las dos variables anteriores y reiniciar n8n (el rol puede quedar).
-- =====================================================================================
\set ON_ERROR_STOP 1
-- Evita que el servidor registre la sentencia con la contraseña aunque falle
SET log_statement = 'none';
SET log_min_error_statement = 'panic';
SET log_min_duration_statement = -1;
\getenv n8n_pw N8N_DB_PASSWORD
SELECT length(:'n8n_pw') >= 16 AS pw_ok \gset
\if :pw_ok
\else
    \echo 'N8N_DB_PASSWORD falta o tiene menos de 16 caracteres'
    \quit
\endif
DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'n8n_app') THEN
        CREATE ROLE n8n_app LOGIN;
    END IF;
    EXECUTE format('GRANT CONNECT ON DATABASE %I TO n8n_app', current_database());
END $$;
ALTER ROLE n8n_app PASSWORD :'n8n_pw';
ALTER ROLE n8n_app SET search_path = n8n;

-- n8n ejecuta sus propias migraciones al actualizarse: necesita ser dueño de su esquema y sus objetos.
ALTER SCHEMA n8n OWNER TO n8n_app;
DO $$
DECLARE r record;
BEGIN
    FOR r IN SELECT c.relname, c.relkind FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
              WHERE n.nspname = 'n8n' AND c.relkind IN ('r','p','v','m','S')
                -- las secuencias de columnas serial/identity cambian de dueño junto con su tabla
                AND NOT (c.relkind = 'S' AND EXISTS (SELECT 1 FROM pg_depend d
                          WHERE d.classid = 'pg_class'::regclass AND d.objid = c.oid AND d.deptype IN ('a','i')))
    LOOP
        EXECUTE format('ALTER %s n8n.%I OWNER TO n8n_app',
                       CASE r.relkind WHEN 'S' THEN 'SEQUENCE' WHEN 'v' THEN 'VIEW'
                                      WHEN 'm' THEN 'MATERIALIZED VIEW' ELSE 'TABLE' END, r.relname);
    END LOOP;
END $$;
-- Funciones y tipos del esquema n8n (si los hubiera) también pasan a n8n_app
DO $$
DECLARE r record;
BEGIN
    FOR r IN SELECT p.oid::regprocedure AS firma FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
              WHERE n.nspname = 'n8n'
    LOOP
        EXECUTE format('ALTER ROUTINE %s OWNER TO n8n_app', r.firma);
    END LOOP;
    FOR r IN SELECT t.typname FROM pg_type t JOIN pg_namespace n ON n.oid = t.typnamespace
              WHERE n.nspname = 'n8n' AND t.typtype IN ('e','d') -- enum y dominio (los compuestos siguen a su tabla)
    LOOP
        EXECUTE format('ALTER TYPE n8n.%I OWNER TO n8n_app', r.typname);
    END LOOP;
END $$;
-- Sin acceso al negocio: ningún GRANT a n8n_app fuera de su esquema; la 003 ya quitó CONNECT y TEMP a PUBLIC.
