-- 005 — Plantillas por defecto de las respuestas al usuario y de las alertas operativas (fase 3.3).
-- Idempotente: solo crea las plantillas que falten; no toca versiones existentes ni las editadas en el panel.
-- Mensajes sin IA (ADR-009); se editan después desde el panel (fase 3.5).

-- Variables de sistema.alerta y operacion.resultado que usan las plantillas
INSERT INTO notif.variables (tipo_codigo, nombre, descripcion, ejemplo, es_lista) VALUES
    ('registro.confirmacion', 'advertencias', 'Advertencias del registro en texto', 'La salida tiene más de 12 h', false)
ON CONFLICT DO NOTHING;

-- Sin tabla temporal: el archivo debe funcionar igual con psql -1 y en docker-entrypoint-initdb.d (autocommit).
WITH datos (tipo, nombre, cuerpo) AS (VALUES
('registro.confirmacion', 'Confirmación de registro (general)', $t$✅ Salida registrada
Código: {{codigo_viaje}}
🚘 {{placa}} · {{fundo}} → {{destino}}
📅 {{fecha_salida}} {{hora_salida}}
📊 Jabas: {{total_jabas}} · Parihuelas: {{total_parihuelas}}{{#advertencias}}
⚠️ {{advertencias}}{{/advertencias}}$t$),
('conversacion.pregunta', 'Pregunta de aclaración (general)', $t$❓ {{pregunta}}{{#opciones}}
{{numero}}. {{texto}}{{/opciones}}$t$),
('operacion.resultado', 'Resultado de una operación (general)', $t${{resultado}}{{#codigo_viaje}}
Código: {{codigo_viaje}}{{/codigo_viaje}}$t$),
('sistema.alerta', 'Alerta operativa (general)', $t$⚠️ {{titulo}}
{{detalle}}$t$)),
nuevas AS (
    INSERT INTO notif.plantillas (tipo_codigo, rol_codigo, canal, nombre)
    SELECT p.tipo, NULL, 'whatsapp', p.nombre FROM datos p
    ON CONFLICT DO NOTHING
    RETURNING id, tipo_codigo
)
INSERT INTO notif.plantilla_versiones (plantilla_id, version, cuerpo, estado, nota)
SELECT n.id, 1, p.cuerpo, 'publicada', 'Plantilla inicial (migración 005)'
FROM nuevas n JOIN datos p ON p.tipo = n.tipo_codigo;

UPDATE notif.plantillas pl
   SET version_publicada_id = pv.id
  FROM notif.plantilla_versiones pv
 WHERE pv.plantilla_id = pl.id AND pv.estado = 'publicada' AND pl.version_publicada_id IS NULL;
