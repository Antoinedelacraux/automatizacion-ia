-- 010 — Tareas de mantenimiento y presupuesto de la IA (ADR-021). Idempotente y solo aditiva.
-- La tarea de presupuesto (RN-9.5) no tiene interruptor: es una protección de costos. La de mantenimiento cierra
-- conversaciones vencidas y marca mensajes atascados en cada corrida, y una vez al día (desde mantenimiento.hora)
-- aplica la retención (Ley 29733), incluida la de los mensajes que guarda Evolution.

INSERT INTO config.definiciones (clave, grupo, tipo, unidad, minimo, maximo, por_defecto, alcances, descripcion) VALUES
    ('automatizacion.mantenimiento.activa', 'automatizaciones', 'booleano', NULL, NULL, NULL, 'true', '{global}',
     'Mantenimiento: conversaciones vencidas, mensajes atascados y purgas de retención'),
    ('mantenimiento.hora',          'retencion', 'hora',   NULL,    NULL, NULL, '"03:00"', '{global}',
     'Hora desde la que corren las purgas diarias de retención'),
    ('mantenimiento.atascado_min',  'retencion', 'entero', 'min',   60, 1440, '60',  '{global}',
     'Minutos tras los que un mensaje recibido que no terminó de procesarse pasa a error'),
    ('retencion.registros_dias',    'retencion', 'entero', 'días',  62, 730,  '180', '{global}',
     'Días que se conservan los errores y las ejecuciones de tareas'),
    ('retencion.evolution_dias',    'retencion', 'entero', 'días',  2,  90,   '7',   '{global}',
     'Días que Evolution conserva los mensajes en su BD (la recuperación mira como máximo 24 h)')
ON CONFLICT DO NOTHING;

-- Las alertas mensuales del presupuesto no se repiten gracias al dedupe_key de la cola, y la reactivación busca el
-- apagado en las ejecuciones de tareas: ambas filas deben durar más de un mes (ADR-021). Mínimo de 62 días.
UPDATE config.definiciones SET minimo = 62 WHERE clave = 'retencion.cola_dias' AND minimo < 62;
UPDATE config.parametros SET valor = '62'::jsonb
 WHERE clave = 'retencion.cola_dias' AND jsonb_typeof(valor) = 'number' AND (valor #>> '{}')::numeric < 62;
