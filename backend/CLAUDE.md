# backend/ — Backend API y panel (Laravel + Filament)

Las reglas obligatorias están en el [CLAUDE.md raíz](../CLAUDE.md) y la documentación en [docs/](../docs/README.md).
Puntos clave para esta carpeta:
- Las reglas de negocio viven en `app/Dominio/`; el panel (Filament) y la API interna (`routes/interno.php`) solo
  las llaman. Esquema del dominio: migraciones SQL en `db/migrations/` (no migraciones de Laravel); las tablas propias
  de Laravel van en el esquema `panel`.
- Sin `.env` en esta carpeta: la configuración llega como variables de entorno del contenedor (`.env` raíz →
  `infra/docker/docker-compose.yml`).
- Comandos en contenedor: `sh scripts/app.sh <comando>`; pruebas: `sh scripts/backend-pruebas.sh` (PostgreSQL
  desechable). No instalar herramientas ni paquetes adicionales sin autorización.
