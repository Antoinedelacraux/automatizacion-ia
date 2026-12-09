#!/bin/sh
# Aplica UNA migración a la BD del proyecto, en una sola transacción (si algo falla, no queda nada a medias).
# Requiere autorización del usuario (CLAUDE.md §2) y un respaldo previo (docs/base-datos-operacion.md §2).
# Uso (en WSL, desde la raíz del proyecto):
#   RESPALDO_OK=1 sh scripts/db-aplicar-migracion.sh db/migrations/NNN_nombre.sql
set -eu
f="${1:?Uso: RESPALDO_OK=1 sh scripts/db-aplicar-migracion.sh <archivo.sql>}"
ctr=automation-platform-postgres-1
[ -f "$f" ] || { echo "No existe $f"; exit 1; }
[ "${RESPALDO_OK:-}" = "1" ] || { echo "Haz antes un respaldo y confírmalo con RESPALDO_OK=1"; exit 1; }
echo "Aplicando $(basename "$f") en la BD del proyecto..."
# -1 con -c y -f usa una sola transacción (psql 16 del contenedor; con psql < 15 no sería así)
if docker exec -i "$ctr" sh -c 'psql -U "$POSTGRES_USER" -d "$POSTGRES_DB" -v ON_ERROR_STOP=1 -q -1 \
     -c "SET client_min_messages = warning" -f -' < "$f" >/dev/null; then
  echo "OK: $(basename "$f") aplicada."
else
  echo "FALLO: no se aplicó nada (transacción revertida)."
  exit 1
fi
