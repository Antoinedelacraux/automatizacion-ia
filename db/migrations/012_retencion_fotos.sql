-- 012 — Retención de las fotos de llegada (ADR-008, ADR-023, Ley 29733). Idempotente y solo aditiva.
-- La tarea de mantenimiento borra del volumen `media` las fotos con más de `retencion.fotos_meses` y marca la
-- evidencia con la fecha de la purga: la fila se conserva (viaje, hora de llegada, hash) como traza del registro.

ALTER TABLE transporte.evidencias ADD COLUMN IF NOT EXISTS archivo_purgado_en timestamptz;
COMMENT ON COLUMN transporte.evidencias.archivo_purgado_en IS
    'Cuándo se borró el archivo por retención (retencion.fotos_meses); NULL = el archivo sigue en el volumen media';

-- Candidatas a la purga: solo las que aún tienen archivo, por antigüedad
CREATE INDEX IF NOT EXISTS evidencias_por_purgar ON transporte.evidencias (recibida_en)
    WHERE archivo_purgado_en IS NULL;
