-- 006 — Plantillas por defecto de las operaciones en lenguaje natural (fase 3.6): pedido de confirmación,
-- corrección y cancelación de viaje. Idempotente: solo crea las plantillas que falten; no toca las editadas en el panel.
-- Mensajes sin IA (ADR-009); se editan después desde el panel.

WITH datos (tipo, nombre, cuerpo) AS (VALUES
('operacion.confirmar', 'Pedido de confirmación (general)', $t$✏️ Viaje {{codigo_viaje}} ({{placa}} → {{destino}}){{#cambios}}
{{numero}}. {{campo}}{{#lote}} (lote {{lote}}){{/lote}}: {{antes}} → {{despues}}{{/cambios}}
Responde SÍ para aplicar o NO para descartar.$t$),
('viaje.correccion', 'Corrección de viaje (general)', $t$✏️ CORRECCIÓN DE VIAJE
Código: {{codigo_viaje}}
🚘 {{placa}} · {{fundo}} → {{destino}}
📅 {{fecha_salida}} {{hora_salida}}
{{detalle_cambios}}
📊 Jabas: {{total_jabas}} · Parihuelas: {{total_parihuelas}}
👤 Corregido por: {{corregido_por}}$t$),
('viaje.cancelacion', 'Cancelación de viaje (general)', $t$❌ VIAJE CANCELADO
Código: {{codigo_viaje}}
🚘 {{placa}} · {{fundo}} → {{destino}}
📅 {{fecha_salida}} {{hora_salida}}
Motivo: {{motivo}}
👤 Cancelado por: {{cancelado_por}}$t$)),
nuevas AS (
    INSERT INTO notif.plantillas (tipo_codigo, rol_codigo, canal, nombre)
    SELECT p.tipo, NULL, 'whatsapp', p.nombre FROM datos p
    ON CONFLICT DO NOTHING
    RETURNING id, tipo_codigo
)
INSERT INTO notif.plantilla_versiones (plantilla_id, version, cuerpo, estado, nota)
SELECT n.id, 1, p.cuerpo, 'publicada', 'Plantilla inicial (migración 006)'
FROM nuevas n JOIN datos p ON p.tipo = n.tipo_codigo;

UPDATE notif.plantillas pl
   SET version_publicada_id = pv.id
  FROM notif.plantilla_versiones pv
 WHERE pv.plantilla_id = pl.id AND pv.estado = 'publicada' AND pl.version_publicada_id IS NULL;
