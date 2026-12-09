#!/bin/sh
# Pruebas automatizadas del backend contra un PostgreSQL DESECHABLE (nunca la BD del proyecto):
#   1. levanta PostgreSQL 16.16 en una red temporal y aplica todo db/migrations/
#   2. activa el rol `app` con una contraseña desechable (las pruebas usan el mismo rol que producción)
#   3. ejecuta las migraciones de Laravel (esquema panel) y `php artisan test` con ese rol
# Uso (en WSL, desde la raíz del proyecto):  sh scripts/backend-pruebas.sh [argumentos de php artisan test]
set -u
raiz="$(cd "$(dirname "$0")/.." && pwd)"
red=ap-pruebas-backend
bd=ap-pruebas-bd
limpiar() { docker stop "$bd" >/dev/null 2>&1; docker network rm "$red" >/dev/null 2>&1; }
trap limpiar EXIT
trap 'exit 130' INT TERM
limpiar
docker network create "$red" >/dev/null || exit 1
docker run -d --rm --name "$bd" --network "$red" -e POSTGRES_PASSWORD=desechable -e POSTGRES_DB=prueba \
    -e TZ=America/Lima postgres:16.16-alpine >/dev/null || exit 1
n=0
until docker exec "$bd" pg_isready -U postgres -d prueba >/dev/null 2>&1; do
  n=$((n + 1)); [ "$n" -le 60 ] || { echo "PostgreSQL desechable no arrancó"; exit 1; }; sleep 1
done
sleep 2
for f in "$raiz"/db/migrations/*.sql; do
  docker exec -i "$bd" psql -U postgres -d prueba -v ON_ERROR_STOP=1 -q -1 -c 'SET client_min_messages = warning' \
      -f - < "$f" >/dev/null || { echo "FALLO al aplicar $(basename "$f")"; exit 1; }
done
docker exec "$bd" psql -U postgres -d prueba -q -c "ALTER ROLE app LOGIN PASSWORD 'desechable'" >/dev/null

export APP_RED="$red"
export APP_ENV_ARGS="-e DB_CONNECTION=pgsql -e DB_HOST=$bd -e DB_PORT=5432 -e DB_DATABASE=prueba -e DB_SEARCH_PATH=panel -e DB_USERNAME=app -e DB_PASSWORD=desechable -e APP_ENV=testing -e CACHE_STORE=array"
sh "$raiz/scripts/app.sh" php artisan migrate --force --no-interaction || { echo "FALLO en migraciones de Laravel"; exit 1; }
sh "$raiz/scripts/app.sh" php artisan test "$@"
