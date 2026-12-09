#!/bin/sh
# Prueba de humo de la imagen del backend con Apache, sin tocar los contenedores del proyecto:
# levanta una instancia desechable (sin BD, datos ficticios) y comprueba la separación panel / API interna.
set -eu
raiz="$(cd "$(dirname "$0")/.." && pwd)"
c=ap-humo-app
docker rm -f "$c" >/dev/null 2>&1 || true
trap 'docker rm -f "$c" >/dev/null 2>&1 || true' EXIT
trap 'exit 130' INT TERM
docker build -q -t automation-platform-app:dev "$raiz/infra/docker/app" >/dev/null
docker run -d --name "$c" \
  -e APP_KEY=base64:cHJ1ZWJhcy1zb2xvLW5vLXVzYXItcHJvZHVjY2lvbiE= -e APP_ENV=production -e APP_DEBUG=false \
  -e DB_CONNECTION=pgsql -e DB_HOST=127.0.0.1 -e DB_PORT=1 -e SESSION_DRIVER=array -e CACHE_STORE=array \
  -e LOG_CHANNEL=stderr -e INTERNAL_API_TOKEN=token-de-humo-0123456789abcdef0123456789abcdef \
  -v "$raiz/backend:/var/www/html:ro" -v "$raiz/backend/storage:/var/www/html/storage" \
  -v "$raiz/backend/bootstrap/cache:/var/www/html/bootstrap/cache" -v automation-platform_app_vendor:/var/www/html/vendor:ro \
  automation-platform-app:dev >/dev/null
i=0; until docker exec "$c" sh -c 'curl -s -o /dev/null http://127.0.0.1/' 2>/dev/null; do i=$((i+1)); [ $i -lt 30 ] || { echo "Apache no arrancó"; exit 1; }; sleep 1; done

fallas=0
probar() { # descripción, código esperado, url, [encabezados extra]
  cod=$(docker exec "$c" curl -s -o /dev/null -w '%{http_code}' ${4:+-H "$4"} ${5:+-H "$5"} "$3")
  if [ "$cod" = "$2" ]; then echo "OK    $1 ($cod)"; else echo "FALLA $1: esperado $2, obtenido $cod"; fallas=$((fallas+1)); fi
}
T="Authorization: Bearer token-de-humo-0123456789abcdef0123456789abcdef"
probar "panel: /interno bloqueado por Apache"            403 http://127.0.0.1/interno/salud "$T"
probar "panel: /index.php/interno no pasa el middleware" 404 http://127.0.0.1/index.php/interno/salud "$T"
probar "panel: Host falso con :8080 no engaña"            403 http://127.0.0.1/interno/salud "$T" "Host: localhost:8080"
probar "panel: login responde"                           200 http://127.0.0.1/login
probar "interno: sin token"                              401 http://127.0.0.1:8080/interno/salud
probar "interno: con token (sin BD -> 503)"              503 http://127.0.0.1:8080/interno/salud "$T"
probar "interno: el panel no se sirve por 8080"          403 http://127.0.0.1:8080/login
probar "interno: /index.php/login tampoco"              404 http://127.0.0.1:8080/index.php/login
probar "interno: archivos públicos no se sirven"         403 http://127.0.0.1:8080/robots.txt
cab=$(docker exec "$c" curl -sI http://127.0.0.1/login | tr -d '\r')
echo "$cab" | grep -qi '^x-powered-by' && { echo "FALLA X-Powered-By expuesto"; fallas=$((fallas+1)); } || echo "OK    sin X-Powered-By"
echo "$cab" | grep -qi '^x-frame-options: SAMEORIGIN' && echo "OK    X-Frame-Options" || { echo "FALLA falta X-Frame-Options"; fallas=$((fallas+1)); }
[ "$fallas" -eq 0 ] && echo "RESULTADO: todo OK" || { echo "RESULTADO: $fallas fallas"; docker logs "$c" 2>&1 | tail -20; exit 1; }
