#!/bin/sh
# Administra la instancia de WhatsApp en Evolution API (fase 3.10, ADR-020). Lo ejecuta el USUARIO (Claude no lee
# .env): las claves se leen de .env y viajan en archivos temporales (0600), nunca en la línea de comandos ni en pantalla.
# Requisitos en .env: EVOLUTION_API_KEY, WA_WEBHOOK_TOKEN; opcional EVOLUTION_INSTANCE (por defecto bot-camiones).
# Uso (en WSL, desde la raíz del proyecto):
#   sh scripts/evolution-instancia.sh crear      crea la instancia (sin grupos, sin historial, rechaza llamadas) y su webhook
#   sh scripts/evolution-instancia.sh webhook    vuelve a configurar el webhook hacia n8n (idempotente)
#   sh scripts/evolution-instancia.sh qr         genera el QR de vinculación en ~/evolution-qr.png (vence en ~40 s)
#   sh scripts/evolution-instancia.sh estado     estado de la conexión (open = vinculado)
#   sh scripts/evolution-instancia.sh reiniciar  reinicia la conexión sin desvincular
set -eu
raiz="$(cd "$(dirname "$0")/.." && pwd)"
webhook_url="http://n8n:5678/webhook/wa/entrada"    # red interna de docker compose

leer_env() {
  grep -E "^(export[[:space:]]+)?$1=" "$raiz/.env" | tail -1 | tr -d '\r' \
    | sed -e 's/^export[[:space:]]*//' -e 's/^[^=]*=//' -e 's/[[:space:]]*$//' \
          -e 's/^"\(.*\)"$/\1/' -e "s/^'\(.*\)'\$/\1/"
}
API_KEY="$(leer_env EVOLUTION_API_KEY)"
WH_TOKEN="$(leer_env WA_WEBHOOK_TOKEN)"
INSTANCIA="$(leer_env EVOLUTION_INSTANCE)"; INSTANCIA="${INSTANCIA:-bot-camiones}"
PUERTO="${EVOLUTION_HOST_PORT:-$(leer_env EVOLUTION_HOST_PORT)}"; PUERTO="${PUERTO:-8081}"   # igual que compose
echo "$PUERTO" | grep -qE '^[0-9]{2,5}$' || { echo "EVOLUTION_HOST_PORT inválido"; exit 1; }
url="http://127.0.0.1:$PUERTO"
[ "${#API_KEY}" -ge 32 ] || { echo "Falta EVOLUTION_API_KEY en .env (32+ caracteres)"; exit 1; }
echo "$INSTANCIA" | grep -qE '^[a-z0-9-]{3,40}$' || { echo "EVOLUTION_INSTANCE inválido (a-z, 0-9, guion)"; exit 1; }
command -v python3 >/dev/null || { echo "Se necesita python3 en WSL"; exit 1; }

umask 077
tmp="$(mktemp -d)"
limpiar() { rm -f "$tmp/h" "$tmp/b" "$tmp/r"; rmdir "$tmp" 2>/dev/null || true; }
trap limpiar EXIT
trap 'limpiar; exit 130' INT TERM HUP   # la clave no queda en /tmp aunque se interrumpa
printf 'apikey: %s\nContent-Type: application/json\n' "$API_KEY" > "$tmp/h"

# llamar MÉTODO RUTA [cuerpo-en-$tmp/b]: deja la respuesta en $tmp/r y devuelve el código HTTP
llamar() {
  if [ "$1" = GET ]; then
    curl -s -o "$tmp/r" -w '%{http_code}' -H @"$tmp/h" "$url$2" || true
  else
    curl -s -o "$tmp/r" -w '%{http_code}' -X "$1" -H @"$tmp/h" --data-binary @"$tmp/b" "$url$2" || true
  fi
}
sin_respuesta() { [ "$1" = 000 ] && { echo "Evolution no responde en $url. ¿Está iniciado? (docker compose ... --profile whatsapp up -d --no-deps evolution)"; exit 1; }; return 0; }

# Cuerpo del webhook: solo messages.upsert, con el token en un header (n8n lo valida, credencial `Webhook Evolution`).
cuerpo_webhook() {
  WH_TOKEN="$WH_TOKEN" WH_URL="$webhook_url" python3 -c '
import json, os
print(json.dumps({"enabled": True, "url": os.environ["WH_URL"], "headers": {"X-Webhook-Token": os.environ["WH_TOKEN"]},
                  "byEvents": False, "base64": False, "events": ["MESSAGES_UPSERT"]}))'
}

case "${1:-}" in
  crear)
    [ "${#WH_TOKEN}" -ge 32 ] || { echo "Falta WA_WEBHOOK_TOKEN en .env (32+ caracteres)"; exit 1; }
    WEBHOOK="$(cuerpo_webhook)" INSTANCIA="$INSTANCIA" python3 -c '
import json, os
print(json.dumps({"instanceName": os.environ["INSTANCIA"], "integration": "WHATSAPP-BAILEYS", "qrcode": False,
  "rejectCall": True, "msgCall": "",   # sin aviso: sería un WhatsApp real fuera de la cola y de dry_run (ADR-020)
  "groupsIgnore": True, "alwaysOnline": False, "readMessages": False, "readStatus": False, "syncFullHistory": False,
  "webhook": json.loads(os.environ["WEBHOOK"])}))' > "$tmp/b"
    c="$(llamar POST /instance/create)"
    sin_respuesta "$c"
    case "$c" in
      2*) echo "OK: instancia '$INSTANCIA' creada. Siguiente: sh scripts/evolution-instancia.sh qr" ;;
      403|409) echo "La instancia '$INSTANCIA' ya existe (HTTP $c). Para el webhook: sh scripts/evolution-instancia.sh webhook" ;;
      *) echo "FALLO al crear (HTTP $c)"; exit 1 ;;
    esac ;;
  webhook)
    [ "${#WH_TOKEN}" -ge 32 ] || { echo "Falta WA_WEBHOOK_TOKEN en .env (32+ caracteres)"; exit 1; }
    WEBHOOK="$(cuerpo_webhook)" python3 -c 'import json, os; print(json.dumps({"webhook": json.loads(os.environ["WEBHOOK"])}))' > "$tmp/b"
    c="$(llamar POST "/webhook/set/$INSTANCIA")"
    sin_respuesta "$c"
    case "$c" in 2*) echo "OK: webhook de '$INSTANCIA' → n8n (solo messages.upsert)" ;; *) echo "FALLO (HTTP $c)"; exit 1 ;; esac ;;
  qr)
    c="$(llamar GET "/instance/connect/$INSTANCIA")"
    sin_respuesta "$c"
    case "$c" in 2*) ;; *) echo "FALLO (HTTP $c). ¿Existe la instancia? sh scripts/evolution-instancia.sh crear"; exit 1 ;; esac
    QR="$HOME/evolution-qr.png" python3 -c '
import base64, json, os, sys
r = json.load(open(sys.argv[1]))
b64 = r.get("base64") or ""
if not b64:
    st = (r.get("instance") or {}).get("state")
    print("Ya vinculado (estado: %s)." % st if st else "Sin QR todavía; repita en unos segundos.")
    sys.exit(0)
open(os.environ["QR"], "wb").write(base64.b64decode(b64.split(",", 1)[-1]))
os.chmod(os.environ["QR"], 0o600)
print("QR en %s: ábralo y escanéelo desde WhatsApp > Dispositivos vinculados (vence en ~40 s)." % os.environ["QR"])
print("Desde Windows: \\\\wsl$\\Ubuntu-24.04" + os.environ["QR"].replace("/", "\\"))' "$tmp/r" ;;
  estado)
    c="$(llamar GET "/instance/connectionState/$INSTANCIA")"
    sin_respuesta "$c"
    case "$c" in 2*) ;; *) echo "FALLO (HTTP $c)"; exit 1 ;; esac
    estado="$(python3 -c 'import json, sys; r = json.load(open(sys.argv[1])); print((r.get("instance") or {}).get("state"))' "$tmp/r")"
    echo "Estado de la conexión: $estado"
    if [ "$estado" = open ] && [ -f "$HOME/evolution-qr.png" ]; then rm -f "$HOME/evolution-qr.png"; echo "(QR de vinculación borrado)"; fi ;;
  reiniciar)
    echo '{}' > "$tmp/b"
    c="$(llamar POST "/instance/restart/$INSTANCIA")"
    sin_respuesta "$c"
    case "$c" in 2*) echo "OK: conexión reiniciada" ;; *) echo "FALLO (HTTP $c); si está desconectada use: qr"; exit 1 ;; esac ;;
  *)
    sed -n '5,10p' "$0"; exit 1 ;;
esac
