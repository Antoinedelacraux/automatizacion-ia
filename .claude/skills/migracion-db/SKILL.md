---
name: migracion-db
description: Crea una migración PostgreSQL nueva y segura (numerada, idempotente, sin operaciones destructivas).
---
1. Tomar el siguiente número en db/migrations/ (NNN_descripcion.sql).
2. Usar CREATE ... IF NOT EXISTS; nunca DROP ni TRUNCATE sin confirmación explícita del usuario.
3. Toda tabla lleva id y created_at timestamptz default now(); las claves de idempotencia llevan índice UNIQUE.
4. Si cambia el esquema, actualizar el modelo de datos en docs/arquitectura.md.
5. Probar solo contra el PostgreSQL del proyecto (puerto host 5433), nunca contra bases existentes.
