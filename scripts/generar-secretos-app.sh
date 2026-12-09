#!/bin/sh
# Agrega a .env los secretos del backend que falten, con valores aleatorios. Nunca los imprime ni sobrescribe
# uno existente. Lo ejecuta el USUARIO (Claude no lee ni edita .env).
#   APP_KEY             clave de cifrado de Laravel (base64:...)
#   APP_DB_PASSWORD     contraseña del rol `app` de PostgreSQL
#   BI_READER_PASSWORD  contraseña del rol `bi_reader`
#   INTERNAL_API_TOKEN  token de servicio de la API interna (se copia luego a la credencial de n8n)
# Uso (en WSL, desde la raíz del proyecto):  sh scripts/generar-secretos-app.sh
set -eu
raiz="$(cd "$(dirname "$0")/.." && pwd)"
env="$raiz/.env"
[ -f "$env" ] || { echo "No existe $env"; exit 1; }
umask 077
aleatorio() { head -c "$1" /dev/urandom | base64 | tr -d '\n=+/' ; }
agregar() {
  if grep -qE "^(export[[:space:]]+)?$1=." "$env"; then
    echo "  $1: ya existe, no se cambia"
  else
    # quita una línea vacía previa "CLAVE=" si la hubiera, y agrega la nueva
    sed -i "/^$1=\$/d" "$env"
    [ -z "$(tail -c1 "$env")" ] || printf '\n' >> "$env"
    printf '%s=%s\n' "$1" "$2" >> "$env"
    echo "  $1: generada"
  fi
}
echo "Secretos en .env:"
agregar APP_KEY "base64:$(head -c 32 /dev/urandom | base64 | tr -d '\n')"
agregar APP_DB_PASSWORD "$(aleatorio 32)"
agregar BI_READER_PASSWORD "$(aleatorio 32)"
agregar INTERNAL_API_TOKEN "$(aleatorio 48)"
chmod 600 "$env"
echo "Listo. Siguiente: sh scripts/db-activar-usuarios.sh"
