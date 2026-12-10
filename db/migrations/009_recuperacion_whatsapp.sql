-- 009 — Recuperación de mensajes de WhatsApp perdidos (fase 3.10, CA-W05, ADR-020). Idempotente y solo aditiva.
-- Parámetros editables en el panel: ap__wa_recuperar (n8n) pide la ventana al backend, busca en Evolution los
-- mensajes de esa ventana y reinyecta en ap__wa_entrada solo los que el backend no tiene (por provider_message_id).

INSERT INTO config.definiciones (clave, grupo, tipo, unidad, minimo, maximo, por_defecto, alcances, descripcion) VALUES
    ('automatizacion.recuperacion.activa', 'automatizaciones', 'booleano', NULL, NULL, NULL, 'true', '{global}',
     'Recuperar mensajes de WhatsApp que no llegaron por el webhook'),
    ('recuperacion.ventana_min', 'whatsapp', 'entero', 'min', 15, 1440, '180', '{global}',
     'Minutos hacia atrás en que se buscan mensajes no recibidos'),
    ('recuperacion.margen_min', 'whatsapp', 'entero', 'min', 2, 60, '5', '{global}',
     'Minutos recientes que no se revisan (el webhook aún puede estar entregándolos)')
ON CONFLICT DO NOTHING;
