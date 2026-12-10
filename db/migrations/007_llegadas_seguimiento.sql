-- 007 — Llegadas y seguimiento (fase 3.7). Idempotente.
--  1. La versión del viaje (bloqueo optimista) no sube cuando la tarea de seguimiento solo anota recordatorios o
--     la alerta de demora: así una corrección pendiente de «SÍ» no entra en conflicto por un recordatorio.
--  2. Variables del acuse de llegada.
--  3. Plantillas por defecto de llegada, acuse, recordatorio, alerta de demora y cierre automático (sin IA, ADR-009).

CREATE OR REPLACE FUNCTION transporte.incrementar_version() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE
    ignorar     CONSTANT text[] := ARRAY['proximo_seguimiento_en', 'recordatorios_enviados', 'alerta_demora_en',
                                         'version', 'updated_at'];
BEGIN
    -- solo cambian columnas de seguimiento: no es una versión nueva del viaje
    IF (to_jsonb(NEW) - ignorar) = (to_jsonb(OLD) - ignorar)
       AND jsonb_build_array(NEW.proximo_seguimiento_en, NEW.recordatorios_enviados, NEW.alerta_demora_en)
           IS DISTINCT FROM jsonb_build_array(OLD.proximo_seguimiento_en, OLD.recordatorios_enviados, OLD.alerta_demora_en) THEN
        NEW.version := OLD.version;
        RETURN NEW;
    END IF;
    NEW.version    := OLD.version + 1;
    NEW.updated_at := now();
    RETURN NEW;
END $$;

INSERT INTO notif.variables (tipo_codigo, nombre, descripcion, ejemplo, es_lista) VALUES
    ('llegada.acuse', 'fecha_llegada',   'Fecha de llegada',          '28/11/2026', false),
    ('llegada.acuse', 'hora_llegada',    'Hora de llegada',           '10:42',      false),
    ('llegada.acuse', 'tiempo_traslado', 'Tiempo de traslado (h:mm)', '1:43',       false),
    ('llegada.acuse', 'resultado',       'Resultado en palabras',     'Llegada registrada', false)
ON CONFLICT DO NOTHING;

WITH datos (tipo, nombre, cuerpo) AS (VALUES
('viaje.llegada', 'Llegada de camión (general)', $t$🏁 LLEGADA DE CAMIÓN
Código: {{codigo_viaje}}
🚘 {{placa}} · {{fundo}} → {{destino}}
📅 Salida: {{fecha_salida}} {{hora_salida}}
🕒 Llegada: {{fecha_llegada}} {{hora_llegada}}
⏱️ Traslado: {{tiempo_traslado}}
📊 Jabas: {{total_jabas}} · Parihuelas: {{total_parihuelas}}{{#regularizado}}
✏️ Regularizada: {{regularizado}}{{/regularizado}}$t$),
('llegada.acuse', 'Acuse de llegada (general)', $t$✅ {{resultado}}
Viaje {{codigo_viaje}} ({{placa}} → {{destino}})
🕒 Llegada: {{fecha_llegada}} {{hora_llegada}} · ⏱️ {{tiempo_traslado}}$t$),
('viaje.recordatorio', 'Recordatorio de llegada (general)', $t$⏰ Recordatorio {{numero_recordatorio}}
¿Ya llegó el camión {{placa}} a {{destino}}? (viaje {{codigo_viaje}}, salida {{fecha_salida}} {{hora_salida}})
Envía la foto de llegada por este chat.$t$),
('viaje.alerta_demora', 'Alerta por demora (general)', $t$⚠️ DEMORA DE CAMIÓN
Código: {{codigo_viaje}}
🚘 {{placa}} · {{fundo}} → {{destino}}
📅 Salida: {{fecha_salida}} {{hora_salida}}
Sin foto de llegada: {{minutos_demora}} min sobre el tiempo estimado.$t$),
('viaje.cierre_automatico', 'Cierre automático (general)', $t$🔒 VIAJE CERRADO SIN LLEGADA
Código: {{codigo_viaje}}
🚘 {{placa}} · {{fundo}} → {{destino}}
📅 Salida: {{fecha_salida}} {{hora_salida}}
Motivo: {{cierre_motivo}}
Se puede regularizar desde el panel si llega la evidencia.$t$)),
nuevas AS (
    INSERT INTO notif.plantillas (tipo_codigo, rol_codigo, canal, nombre)
    SELECT p.tipo, NULL, 'whatsapp', p.nombre FROM datos p
    ON CONFLICT DO NOTHING
    RETURNING id, tipo_codigo
)
INSERT INTO notif.plantilla_versiones (plantilla_id, version, cuerpo, estado, nota)
SELECT n.id, 1, p.cuerpo, 'publicada', 'Plantilla inicial (migración 007)'
FROM nuevas n JOIN datos p ON p.tipo = n.tipo_codigo;

UPDATE notif.plantillas pl
   SET version_publicada_id = pv.id
  FROM notif.plantilla_versiones pv
 WHERE pv.plantilla_id = pl.id AND pv.estado = 'publicada' AND pl.version_publicada_id IS NULL;
