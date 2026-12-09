#!/bin/sh
# Activa el inicio de sesión de los roles app y bi_reader con las contraseñas de .env.
# Lo ejecuta el USUARIO (Claude no lee .env). No imprime contraseñas ni las pone en la línea de comandos ni en logs.
# Requisitos en .env (valor sin comillas o entre comillas, mínimo 16 caracteres):
#   APP_DB_PASSWORD=...
#   BI_READER_PASSWORD=...
# Uso (en WSL, desde la raíz del proyecto):  sh scripts/db-activar-usuarios.sh
set -eu
raiz="$(cd "$(dirname "$0")/.." && pwd)"
ctr=automation-platform-postgres-1

# Lee una clave de .env igual que dotenv/docker compose: admite "export ", CRLF, espacios finales y comillas.
leer_env() {
  grep -E "^(export[[:space:]]+)?$1=" "$raiz/.env" | tail -1 | tr -d '\r' \
    | sed -e 's/^export[[:space:]]*//' -e 's/^[^=]*=//' -e 's/[[:space:]]*$//' \
          -e 's/^"\(.*\)"$/\1/' -e "s/^'\(.*\)'\$/\1/"
}
APP_PW="$(leer_env APP_DB_PASSWORD)"
BI_PW="$(leer_env BI_READER_PASSWORD)"
[ "${#APP_PW}" -ge 16 ] || { echo "Falta APP_DB_PASSWORD en .env o tiene menos de 16 caracteres"; exit 1; }
[ "${#BI_PW}" -ge 16 ]  || { echo "Falta BI_READER_PASSWORD en .env o tiene menos de 16 caracteres"; exit 1; }
export APP_PW BI_PW

# docker exec -e NOMBRE (sin valor) copia la variable del entorno; psql la lee con \getenv y la cita con :'var'.
# Los SET evitan que el servidor registre la sentencia (con la contraseña) aunque falle. Los errores de psql no se
# muestran porque citarían la línea con la contraseña.
if docker exec -i -e APP_PW -e BI_PW "$ctr" sh -c 'psql -U "$POSTGRES_USER" -d "$POSTGRES_DB" -v ON_ERROR_STOP=1 -q' \
     >/dev/null 2>&1 <<'SQL'
SET log_statement = 'none';
SET log_min_error_statement = 'panic';
SET log_min_duration_statement = -1;
\getenv app_pw APP_PW
\getenv bi_pw BI_PW
ALTER ROLE app LOGIN PASSWORD :'app_pw';
ALTER ROLE bi_reader LOGIN PASSWORD :'bi_pw';
SQL
then
  echo "OK: app y bi_reader pueden iniciar sesión."
else
  echo "FALLO: no se activaron los usuarios. ¿Está aplicada la migración 002 y en marcha el contenedor $ctr?"
  exit 1
fi
