#!/bin/sh
# Crea (o actualiza) el rol `evolution` y su base de datos propia `evolution` en el PostgreSQL del proyecto (ADR-020).
# Evolution guarda ahí su instancia y los mensajes; nunca toca la BD del dominio. Idempotente: si ya existen, solo
# actualiza la contraseña. Lo ejecuta el USUARIO (Claude no lee .env). No imprime la contraseña ni la pone en la línea
# de comandos ni en los logs. Requisito en .env: EVOLUTION_DB_PASSWORD (mínimo 16 caracteres).
# Uso (en WSL, desde la raíz del proyecto):  sh scripts/evolution-preparar-bd.sh
set -eu
raiz="$(cd "$(dirname "$0")/.." && pwd)"
ctr=automation-platform-postgres-1

leer_env() {
  grep -E "^(export[[:space:]]+)?$1=" "$raiz/.env" | tail -1 | tr -d '\r' \
    | sed -e 's/^export[[:space:]]*//' -e 's/^[^=]*=//' -e 's/[[:space:]]*$//' \
          -e 's/^"\(.*\)"$/\1/' -e "s/^'\(.*\)'\$/\1/"
}
EVO_PW="$(leer_env EVOLUTION_DB_PASSWORD)"
[ "${#EVO_PW}" -ge 16 ] || { echo "Falta EVOLUTION_DB_PASSWORD en .env o tiene menos de 16 caracteres"; exit 1; }
export EVO_PW

# CREATE DATABASE no admite transacción: se usa \gexec solo si no existe. Los SET evitan que el servidor registre la
# sentencia con la contraseña aunque falle; los errores de psql no se muestran porque la citarían.
if docker exec -i -e EVO_PW "$ctr" sh -c 'psql -U "$POSTGRES_USER" -d "$POSTGRES_DB" -v ON_ERROR_STOP=1 -q' \
     >/dev/null 2>&1 <<'SQL'
SET log_statement = 'none';
SET log_min_error_statement = 'panic';
SET log_min_duration_statement = -1;
\getenv evo_pw EVO_PW
SELECT 'CREATE ROLE evolution LOGIN' WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'evolution') \gexec
ALTER ROLE evolution LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION PASSWORD :'evo_pw';
SELECT 'CREATE DATABASE evolution OWNER evolution' WHERE NOT EXISTS (SELECT 1 FROM pg_database WHERE datname = 'evolution') \gexec
REVOKE ALL ON DATABASE evolution FROM PUBLIC;
GRANT CONNECT, CREATE, TEMPORARY ON DATABASE evolution TO evolution;
SQL
then
  echo "OK: rol y base de datos 'evolution' listos."
else
  echo "FALLO: no se preparó la BD de Evolution. ¿Está en marcha el contenedor $ctr?"
  exit 1
fi
