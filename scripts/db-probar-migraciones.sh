#!/bin/sh
# Prueba las migraciones en un PostgreSQL DESECHABLE (nunca en la BD del proyecto).
# Aplica todas las de db/migrations/ dos veces (CA-B01) y luego tests/sql/ca_b_integridad.sql.
# Uso (en WSL, desde la raíz del proyecto):  sh scripts/db-probar-migraciones.sh
set -u
raiz="$(cd "$(dirname "$0")/.." && pwd)"
ctr=ap-prueba-migraciones
docker run -d --rm --name "$ctr" -e POSTGRES_PASSWORD=desechable -e POSTGRES_DB=prueba \
    postgres:16.16-alpine >/dev/null || exit 1
trap 'docker stop "$ctr" >/dev/null 2>&1 && echo "contenedor desechable eliminado"' EXIT
trap 'exit 130' INT TERM   # en dash, Ctrl-C no ejecuta la trampa EXIT por sí solo
n=0
until docker exec "$ctr" pg_isready -U postgres -d prueba >/dev/null 2>&1; do
  n=$((n + 1)); [ "$n" -le 60 ] || { echo "PostgreSQL desechable no arrancó en 60 s"; exit 1; }
  sleep 1
done
sleep 2
rc=0
for vuelta in 1 2; do
  for f in "$raiz"/db/migrations/*.sql; do
    printf '== vuelta %s: %s ... ' "$vuelta" "$(basename "$f")"
    if docker exec -i "$ctr" psql -U postgres -d prueba -v ON_ERROR_STOP=1 -q -1 \
         -c 'SET client_min_messages = warning' -f - < "$f" >/dev/null; then echo OK; else echo FALLO; rc=1; fi
  done
done
echo "== pruebas de integridad"
salida="$(docker exec -i "$ctr" psql -U postgres -d prueba -v ON_ERROR_STOP=1 -q -o /dev/null -f - \
    < "$raiz/tests/sql/ca_b_integridad.sql" 2>&1)" || rc=1
printf '%s\n' "$salida" | sed 's/^psql:<stdin>:[0-9]*: //; s/^NOTICE: *//'
[ "$rc" -eq 0 ] && echo "RESULTADO: todo OK" || echo "RESULTADO: HAY FALLAS"
exit $rc
