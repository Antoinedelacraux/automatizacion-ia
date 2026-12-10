-- 011 — Confirmación de registros de salida interpretados por la IA (RN-3.12, ADR-022). Idempotente.
-- Nuevo tipo de conversación «confirmar_registro»: el registro queda en espera de «SÍ»/«NO» antes de crear el viaje.
-- Solo se reemplaza la restricción CHECK de core.conversaciones.tipo por otra que admite el valor nuevo (sin tocar datos).

DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM pg_constraint
         WHERE conrelid = 'core.conversaciones'::regclass AND conname = 'conversaciones_tipo_check'
           AND pg_get_constraintdef(oid) LIKE '%confirmar_registro%'
    ) THEN
        ALTER TABLE core.conversaciones DROP CONSTRAINT IF EXISTS conversaciones_tipo_check;
        ALTER TABLE core.conversaciones ADD CONSTRAINT conversaciones_tipo_check
            CHECK (tipo IN ('faltan_datos','elegir_viaje','confirmar_operaciones','elegir_viaje_evidencia','confirmar_registro'));
    END IF;
END $$;
