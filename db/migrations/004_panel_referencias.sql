-- =====================================================================================
-- 004_panel_referencias.sql — Fase 3.2. Permite que las tablas propias del panel (esquema panel, creadas por
-- Laravel con el rol `app`) referencien a las personas del dominio con una clave foránea.
-- Solo concede REFERENCES sobre iam.personas; no crea ni borra datos. Idempotente.
-- =====================================================================================
GRANT REFERENCES ON iam.personas TO app;
