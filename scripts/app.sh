#!/bin/sh
# Ejecuta un comando de desarrollo (composer, php artisan, pruebas) en un contenedor efímero con la imagen del
# backend y la carpeta backend/ montada. No toca los contenedores en marcha ni la BD del proyecto.
# Uso (en WSL, desde la raíz del proyecto):
#   sh scripts/app.sh composer install
#   sh scripts/app.sh php artisan --version
set -eu
raiz="$(cd "$(dirname "$0")/.." && pwd)"
imagen=automation-platform-app:dev
docker image inspect "$imagen" >/dev/null 2>&1 || docker build -q -t "$imagen" "$raiz/infra/docker/app" >/dev/null
mkdir -p "$raiz/backend"
# vendor/ vive en un volumen de Docker (descomprimir paquetes sobre /mnt/c es demasiado lento). Es el mismo volumen
# que monta el servicio `app` del compose.
vol=automation-platform_app_vendor
if ! docker volume inspect "$vol" >/dev/null 2>&1; then
  docker volume create "$vol" >/dev/null
  docker run --rm -v "$vol:/v" "$imagen" chown "$(id -u):$(id -g)" /v
fi
exec docker run --rm -i ${APP_RED:+--network "$APP_RED"} \
  -e COMPOSER_HOME=/tmp/composer -e COMPOSER_NO_INTERACTION=1 -e COMPOSER_PROCESS_TIMEOUT=1800 \
  ${APP_ENV_ARGS:-} \
  -u "$(id -u):$(id -g)" \
  -v "$raiz/backend:/var/www/html" -v "$vol:/var/www/html/vendor" -w /var/www/html   -v "$raiz/prompts:/var/www/recursos/prompts:ro" -v "$raiz/schemas:/var/www/recursos/schemas:ro" \
  "$imagen" "$@"
