-- 008 — Monitor y reportes (fase 3.8). Idempotente.
--  1. Índices para los filtros del monitor de viajes (CA-M01) y las pantallas de mensajería, IA y sistema.
--  2. Vista reporting.consolidado_diario (una fila por día y fundo) para el consolidado y Power BI (bi_reader).
--  3. Variables y plantilla por defecto del consolidado diario (sin IA, ADR-009). Si ya existe una plantilla general
--     del consolidado (creada en el editor), no se toca: las variables nuevas quedan disponibles para editarla.

-- 1. Índices ----------------------------------------------------------------------------------------------------------
CREATE INDEX IF NOT EXISTS viajes_por_fecha           ON transporte.viajes (fecha_salida DESC);
CREATE INDEX IF NOT EXISTS viajes_por_conductor_fecha ON transporte.viajes (conductor_id, fecha_salida DESC);
CREATE INDEX IF NOT EXISTS viajes_por_destino_fecha   ON transporte.viajes (destino_id, fecha_salida DESC);
CREATE INDEX IF NOT EXISTS mensajes_salida_estado     ON notif.mensajes_salida (estado, created_at DESC);
CREATE INDEX IF NOT EXISTS inbound_por_fecha          ON core.inbound_messages (recibido_en DESC);
CREATE INDEX IF NOT EXISTS tareas_por_tarea_fecha     ON core.tareas_ejecuciones (tarea, iniciada_en DESC);
CREATE INDEX IF NOT EXISTS error_log_por_fecha        ON core.error_log (created_at DESC);

-- 2. Consolidado diario (sin teléfonos ni licencias) ------------------------------------------------------------------
CREATE OR REPLACE VIEW reporting.consolidado_diario AS
SELECT (v.fecha_salida AT TIME ZONE 'America/Lima')::date              AS fecha,
       f.codigo                                                         AS fundo,
       count(*)                                                         AS viajes,
       sum(v.total_jabas)::bigint                                       AS jabas,
       sum(v.total_parihuelas)::bigint                                  AS parihuelas,
       count(*) FILTER (WHERE v.estado = 'LLEGADA_CONFIRMADA')          AS llegadas,
       count(*) FILTER (WHERE v.estado = 'CERRADO_AUTOMATICAMENTE')     AS cerrados_sin_llegada,
       count(*) FILTER (WHERE v.estado IN ('EN_TRANSITO','LLEGADA_PENDIENTE')) AS en_curso,
       round(avg(v.tiempo_traslado_min) FILTER (WHERE v.llegada_en IS NOT NULL))::integer AS traslado_promedio_min
  FROM transporte.viajes v
  JOIN transporte.fundos f ON f.id = v.fundo_id
 WHERE v.estado <> 'CANCELADO'
 GROUP BY 1, 2;

GRANT SELECT ON reporting.consolidado_diario TO app, bi_reader;

-- 3. Consolidado: variables y plantilla -------------------------------------------------------------------------------
INSERT INTO notif.variables (tipo_codigo, nombre, descripcion, ejemplo, es_lista) VALUES
    ('reporte.consolidado', 'total_parihuelas', 'Parihuelas del día',            '296', false),
    ('reporte.consolidado', 'llegadas',         'Viajes con llegada confirmada', '15',  false),
    ('reporte.consolidado', 'sin_llegada',      'Viajes cerrados sin llegada',   '1',   false),
    ('reporte.consolidado', 'en_curso',         'Viajes aún en tránsito',        '2',   false)
ON CONFLICT DO NOTHING;
UPDATE notif.variables SET campos = '{fundo,viajes,jabas,parihuelas,llegadas}'
 WHERE tipo_codigo = 'reporte.consolidado' AND nombre = 'fundos'
   AND campos IS DISTINCT FROM '{fundo,viajes,jabas,parihuelas,llegadas}';

WITH datos (tipo, nombre, cuerpo) AS (VALUES
('reporte.consolidado', 'Consolidado diario (general)', $t$📋 CONSOLIDADO DEL {{fecha}}
🚚 Viajes: {{total_viajes}} · 📊 Jabas: {{total_jabas}} · Parihuelas: {{total_parihuelas}}
🏁 Llegadas: {{llegadas}} · En tránsito: {{en_curso}} · Sin llegada: {{sin_llegada}}
{{#fundos}}
• {{fundo}}: {{viajes}} viajes · {{jabas}} jabas · {{parihuelas}} parihuelas · {{llegadas}} llegadas
{{/fundos}}$t$)),
nuevas AS (
    INSERT INTO notif.plantillas (tipo_codigo, rol_codigo, canal, nombre)
    SELECT p.tipo, NULL, 'whatsapp', p.nombre FROM datos p
    ON CONFLICT DO NOTHING
    RETURNING id, tipo_codigo
)
INSERT INTO notif.plantilla_versiones (plantilla_id, version, cuerpo, estado, nota)
SELECT n.id, 1, p.cuerpo, 'publicada', 'Plantilla inicial (migración 008)'
FROM nuevas n JOIN datos p ON p.tipo = n.tipo_codigo;

UPDATE notif.plantillas pl
   SET version_publicada_id = pv.id
  FROM notif.plantilla_versiones pv
 WHERE pv.plantilla_id = pl.id AND pv.estado = 'publicada' AND pl.version_publicada_id IS NULL
   AND pl.tipo_codigo = 'reporte.consolidado';
