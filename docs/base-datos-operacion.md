# Operación de la base de datos

Cómo probar, respaldar y aplicar migraciones, y cómo activar los usuarios. Todos los comandos se ejecutan **dentro
de WSL**, desde la raíz del proyecto (`wsl -d Ubuntu-24.04`, luego `cd` a la carpeta del proyecto en `/mnt/c/...`).

## 1. Probar las migraciones (sin riesgo)
```sh
sh scripts/db-probar-migraciones.sh
```
Levanta un PostgreSQL desechable, aplica todas las migraciones **dos veces** (CA-B01), ejecuta
[tests/sql/ca_b_integridad.sql](../tests/sql/ca_b_integridad.sql) (CA-B02–B06) y elimina el contenedor. Termina con
`RESULTADO: todo OK` o `RESULTADO: HAY FALLAS`.

Las pruebas de integridad corren en una transacción con `ROLLBACK`: sobre la BD del proyecto no dejan filas, solo
huecos en las secuencias. Aun así, la vía normal es el contenedor desechable.

## 2. Respaldar la BD del proyecto
Antes de cualquier migración. Formato custom de `pg_dump`, fuera del repositorio (contiene datos internos de n8n):
```sh
mkdir -p ~/respaldos/automation-platform && chmod 700 ~/respaldos ~/respaldos/automation-platform
docker exec automation-platform-postgres-1 sh -c 'pg_dump -U "$POSTGRES_USER" -d "$POSTGRES_DB" -Fc' \
  > ~/respaldos/automation-platform/antes-NNN-$(date +%Y%m%d-%H%M%S).dump
chmod 600 ~/respaldos/automation-platform/*.dump
```
Restaurar (solo con autorización; reemplaza el contenido): `pg_restore --clean --if-exists -d ...`.

## 3. Aplicar una migración a la BD del proyecto (requiere autorización)
```sh
RESPALDO_OK=1 sh scripts/db-aplicar-migracion.sh db/migrations/NNN_nombre.sql
```
Una sola transacción: si algo falla, no queda nada a medias. Las migraciones son idempotentes y **siempre** se
ejecutan con el usuario administrador (`POSTGRES_USER`): los privilegios por defecto de `app` y `bi_reader` solo
aplican a lo que crea ese rol. Toda tabla nueva de auditoría o historial debe revocar `UPDATE` y `DELETE` a `app`.

Al crear una BD **nueva**, el contenedor ejecuta automáticamente todo `db/migrations/` (montado en
`/docker-entrypoint-initdb.d`).

## 4. Activar los usuarios `app` y `bi_reader`
La migración 002 los crea **sin inicio de sesión**. Para activarlos:
1. Agrega a `.env` (mínimo 16 caracteres cada una, de preferencia sin comillas; nunca las compartas ni las subas
   al repositorio):
   ```
   APP_DB_PASSWORD=...
   BI_READER_PASSWORD=...
   ```
   Y en `.env.example`, las mismas claves con valor vacío.
2. Ejecuta `sh scripts/db-activar-usuarios.sh`. No imprime las contraseñas ni las pone en la línea de comandos, y
   evita que el servidor las registre en su log aunque falle.

`app` se necesita en la fase 3.2 (backend); `bi_reader`, cuando Power BI lea el esquema `reporting` (decisión D-11).

## 5. Historial de aplicaciones en la BD del proyecto
| Fecha | Migración | Respaldo previo | Pruebas |
|---|---|---|---|
| 2026-12-08 | 001_core_schema | — (BD nueva) | — |
| 2026-12-09 | 002_control_camiones | `~/respaldos/automation-platform/antes-002-20261209-125820.dump` | CA-B01–B06: 26/26 OK |
| 2026-12-09 | 003_ajuste_privilegios | `~/respaldos/automation-platform/antes-003-20261209-130734.dump` | CA-B01–B06 y privilegios: 30/30 OK |
| 2026-12-09 | 004_panel_referencias | `~/respaldos/automation-platform/antes-004-20261209-134934.dump` | Backend: 44/44 OK (BD desechable) |
| 2026-12-09 | 005_plantillas_respuesta | `~/respaldos/automation-platform/antes-005-20261209-141939.dump` | Doble aplicación y CA-B OK; backend 67/67 OK (BD desechable) |
