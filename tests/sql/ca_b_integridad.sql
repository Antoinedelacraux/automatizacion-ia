-- =====================================================================================
-- Pruebas de integridad de la migración 002 (criterios CA-B02 a CA-B06 de docs/plan-pruebas.md).
-- CA-B01 (aplicar dos veces) lo cubre scripts/db-probar-migraciones.sh.
-- Todo corre dentro de una transacción que termina en ROLLBACK: no deja filas. Sobre la BD del proyecto solo deja
-- huecos en las secuencias (nextval no se revierte) y requiere que no existan los IDs 900001/900002 ni las claves
-- PRUEBA/ZZZ900; preferir el contenedor desechable (scripts/db-probar-migraciones.sh). Datos ficticios (519000000xx).
-- Uso: psql -v ON_ERROR_STOP=1 -f tests/sql/ca_b_integridad.sql
-- =====================================================================================
\set ON_ERROR_STOP 1
BEGIN;
SET LOCAL TIME ZONE 'America/Lima';

-- Utilidades de aserción (temporales, desaparecen con la sesión)
CREATE FUNCTION pg_temp.afirmar(cond boolean, caso text) RETURNS void LANGUAGE plpgsql AS $$
BEGIN
    IF cond IS NOT TRUE THEN RAISE EXCEPTION 'FALLA: %', caso; END IF;
    RAISE NOTICE 'OK  %', caso;
END $$;

CREATE FUNCTION pg_temp.debe_fallar(sentencia text, estado_sql text, caso text) RETURNS void LANGUAGE plpgsql AS $$
BEGIN
    BEGIN
        EXECUTE sentencia;
    EXCEPTION WHEN OTHERS THEN
        IF SQLSTATE = estado_sql THEN RAISE NOTICE 'OK  %', caso; RETURN; END IF;
        RAISE EXCEPTION 'FALLA: % (error inesperado % %)', caso, SQLSTATE, SQLERRM;
    END;
    RAISE EXCEPTION 'FALLA: % (debía rechazarse)', caso;
END $$;

-- ------------------------------------------------------------------ datos ficticios
INSERT INTO iam.personas (id, nombre, es_prueba) VALUES
    (900001, 'Registrador Prueba', true), (900002, 'Conductor Prueba', true);
INSERT INTO iam.identidades (id, persona_id, canal, tipo, identificador) VALUES
    (900001, 900001, 'whatsapp', 'phone', '51900000001'), (900002, 900002, 'whatsapp', 'phone', '51900000002');
INSERT INTO transporte.fundos (id, codigo, nombre, prefijo_viaje) VALUES (900001, 'PRUEBA', 'Fundo Prueba', 'PRB');
INSERT INTO transporte.destinos (id, codigo, nombre) VALUES (900001, 'DESTINO_PRUEBA', 'Destino Prueba');
INSERT INTO transporte.rutas (id, fundo_id, destino_id, tiempo_estimado_min) VALUES (900001, 900001, 900001, 90);
INSERT INTO transporte.variedades (id, codigo, nombre) VALUES (900001, 'VARIEDAD_PRUEBA', 'VARIEDAD PRUEBA');
INSERT INTO transporte.vehiculos (id, placa, placa_display, marca) VALUES
    (900001, 'ZZZ900', 'ZZZ-900', 'PRUEBA'), (900002, 'ZZZ901', 'ZZZ-901', 'PRUEBA');
INSERT INTO transporte.conductores (id, nombre, licencia, persona_id) VALUES (900001, 'Conductor Prueba', 'Z00000001', 900002);
INSERT INTO transporte.viajes (id, codigo, fundo_id, destino_id, ruta_id, vehiculo_id, conductor_id, placa_informada,
    conductor_informado, fecha_salida, cobertores, canal_origen, interpretado_por, contenido_hash, registrado_por)
VALUES ('00000000-0000-0000-0000-000000900001', 'PRB-261128-001', 900001, 900001, 900001, 900001, 900001, 'ZZZ-900',
    'Conductor Prueba', '2026-11-28 08:59', 10, 'whatsapp', 'parser', 'prueba-h1', 900001);

-- ------------------------------------------------------------------ CA-B02 totales
INSERT INTO transporte.viaje_lotes (viaje_id, orden, lote_codigo, variedad_id, jabas, parihuelas) VALUES
    ('00000000-0000-0000-0000-000000900001', 1, 'H5', 900001, 400, 8),
    ('00000000-0000-0000-0000-000000900001', 2, 'H8', 900001, 100, 2);
SELECT pg_temp.afirmar((SELECT (total_jabas, total_parihuelas) = (500, 10) FROM transporte.viajes WHERE codigo = 'PRB-261128-001'),
    'CA-B02 totales al insertar lotes (500 jabas, 10 parihuelas)');
UPDATE transporte.viaje_lotes SET jabas = 350 WHERE lote_codigo = 'H5' AND viaje_id = '00000000-0000-0000-0000-000000900001';
SELECT pg_temp.afirmar((SELECT total_jabas = 450 FROM transporte.viajes WHERE codigo = 'PRB-261128-001'),
    'CA-B02 totales al fijar una cantidad (450)');
UPDATE transporte.viaje_lotes SET jabas = jabas + 20 WHERE lote_codigo = 'H8' AND viaje_id = '00000000-0000-0000-0000-000000900001';
SELECT pg_temp.afirmar((SELECT total_jabas = 470 FROM transporte.viajes WHERE codigo = 'PRB-261128-001'),
    'CA-B02 totales al sumar 20 (470)');
UPDATE transporte.viaje_lotes SET eliminado = true WHERE lote_codigo = 'H5' AND viaje_id = '00000000-0000-0000-0000-000000900001';
SELECT pg_temp.afirmar((SELECT (total_jabas, total_parihuelas) = (120, 2) FROM transporte.viajes WHERE codigo = 'PRB-261128-001'),
    'CA-B02 totales al eliminar un lote (120, 2)');
SELECT pg_temp.afirmar((SELECT version > 1 FROM transporte.viajes WHERE codigo = 'PRB-261128-001'),
    'CA-B02 la versión del viaje sube con cada cambio');

-- ------------------------------------------------------------------ CA-B03 estados y llegada
SELECT pg_temp.debe_fallar($$UPDATE transporte.viajes SET estado = 'LLEGADA_CONFIRMADA', cierre_motivo = 'llegada'
    WHERE codigo = 'PRB-261128-001'$$, '23514', 'CA-B03 LLEGADA_CONFIRMADA sin hora se rechaza');
SELECT pg_temp.debe_fallar($$UPDATE transporte.viajes SET estado = 'CERRADO_AUTOMATICAMENTE', cierre_motivo = 'tiempo_maximo',
    llegada_en = '2026-11-28 10:00', llegada_fuente = 'foto' WHERE codigo = 'PRB-261128-001'$$, '23514',
    'CA-B03 CERRADO_AUTOMATICAMENTE con hora se rechaza');
SELECT pg_temp.debe_fallar($$UPDATE transporte.viajes SET llegada_en = '2026-11-28 08:00', llegada_fuente = 'foto'
    WHERE codigo = 'PRB-261128-001'$$, '23514', 'CA-B03 llegada anterior a la salida se rechaza');
SELECT pg_temp.debe_fallar($$UPDATE transporte.viajes SET estado = 'CANCELADO' WHERE codigo = 'PRB-261128-001'$$,
    '23514', 'CA-B03 estado final sin motivo de cierre se rechaza');
SELECT pg_temp.debe_fallar($$INSERT INTO transporte.viajes (codigo, fundo_id, destino_id, vehiculo_id, conductor_id,
    placa_informada, conductor_informado, fecha_salida, canal_origen, interpretado_por, contenido_hash, registrado_por)
    VALUES ('PRB-261128-002', 900001, 900001, 900001, 900001, 'ZZZ-900', 'X', '2026-11-28 12:00', 'whatsapp', 'parser',
    'prueba-h2', 900001)$$, '23505', 'CA-B03 un solo viaje abierto por vehículo');
UPDATE transporte.viajes SET estado = 'LLEGADA_CONFIRMADA', cierre_motivo = 'llegada', cerrado_en = now(),
    llegada_en = '2026-11-28 10:42', llegada_fuente = 'foto', llegada_confiable = true
 WHERE codigo = 'PRB-261128-001';
SELECT pg_temp.afirmar((SELECT tiempo_traslado_min = 103 FROM transporte.viajes WHERE codigo = 'PRB-261128-001'),
    'CA-B03 tiempo de traslado calculado (103 min)');

-- ------------------------------------------------------------------ CA-B04 parámetros con alcance
DELETE FROM config.parametros WHERE clave = 'seguimiento.tolerancia_min';   -- se revierte con el ROLLBACK
INSERT INTO config.parametros (clave, valor) VALUES ('seguimiento.tolerancia_min', '40');
INSERT INTO config.parametros (clave, fundo_id, valor) VALUES ('seguimiento.tolerancia_min', 900001, '50');
INSERT INTO config.parametros (clave, ruta_id, valor) VALUES ('seguimiento.tolerancia_min', 900001, '60');
SELECT pg_temp.afirmar(config.valor('seguimiento.tolerancia_min', 900001, 900001, 900001) = '60', 'CA-B04 gana la ruta');
SELECT pg_temp.afirmar(config.valor('seguimiento.tolerancia_min', 900001, 900001, NULL) = '50', 'CA-B04 luego el fundo');
SELECT pg_temp.afirmar(config.valor('seguimiento.tolerancia_min', NULL, NULL, NULL) = '40', 'CA-B04 luego el global');
SELECT pg_temp.afirmar(config.valor('seguimiento.recordatorios_max') = '3', 'CA-B04 por último el valor por defecto');

-- ------------------------------------------------------------------ CA-B05 unicidad
INSERT INTO core.inbound_messages (id, canal, instancia, provider_message_id, remitente_tipo, remitente_id, persona_id,
    tipo, texto, enviado_en) VALUES
    (900001, 'whatsapp', 'prueba', 'MSG-PRUEBA-1', 'phone', '51900000001', 900001, 'texto', 'hola', now()),
    (900002, 'whatsapp', 'prueba', 'MSG-PRUEBA-2', 'phone', '51900000002', 900002, 'imagen', NULL, now());
SELECT pg_temp.debe_fallar($$INSERT INTO core.inbound_messages (canal, instancia, provider_message_id, remitente_tipo,
    remitente_id, tipo, enviado_en) VALUES ('whatsapp', 'prueba', 'MSG-PRUEBA-1', 'phone', '51900000001', 'texto', now())$$,
    '23505', 'CA-B05 mensaje entrante repetido');
INSERT INTO transporte.operaciones (viaje_id, intencion, plan, estado, actor_id, canal, mensaje_id, interpretado_por)
VALUES ('00000000-0000-0000-0000-000000900001', 'correccion_viaje', '[]', 'propuesta', 900001, 'whatsapp', 900001, 'parser');
SELECT pg_temp.debe_fallar($$INSERT INTO transporte.operaciones (intencion, plan, estado, actor_id, canal, mensaje_id,
    interpretado_por) VALUES ('correccion_viaje', '[]', 'propuesta', 900001, 'whatsapp', 900001, 'parser')$$,
    '23505', 'CA-B05 dos operaciones del mismo mensaje');
INSERT INTO transporte.evidencias (viaje_id, persona_id, inbound_message_id, archivo_ruta, mime, bytes, sha256,
    recibida_en, estado) VALUES ('00000000-0000-0000-0000-000000900001', 900002, 900002, 'evidencias/prueba.jpg',
    'image/jpeg', 1000, repeat('a', 64), now(), 'asociada');
SELECT pg_temp.debe_fallar($$INSERT INTO transporte.evidencias (persona_id, inbound_message_id, archivo_ruta, mime, bytes,
    sha256, recibida_en, estado) VALUES (900002, 900001, 'evidencias/otra.jpg', 'image/jpeg', 1000, repeat('a', 64),
    now(), 'sin_asignar')$$, '23505', 'CA-B05 la misma foto (SHA-256) dos veces');
INSERT INTO notif.mensajes_salida (tipo_codigo, referencia, persona_id, identidad_id, canal, cuerpo, es_prueba, dedupe_key)
VALUES ('viaje.salida', 'viaje:prueba:v1', 900001, 900001, 'whatsapp', 'prueba', true, 'viaje.salida|viaje:prueba:v1|900001');
SELECT pg_temp.debe_fallar($$INSERT INTO notif.mensajes_salida (tipo_codigo, referencia, persona_id, identidad_id, canal,
    cuerpo, es_prueba, dedupe_key) VALUES ('viaje.salida', 'viaje:prueba:v1', 900001, 900001, 'whatsapp', 'prueba', true,
    'viaje.salida|viaje:prueba:v1|900001')$$, '23505', 'CA-B05 dedupe_key repetida en la cola');

-- ------------------------------------------------------------------ CA-B06 permisos de lectura y escritura
-- El nombre del conductor y la placa sí llegan a Power BI (decisión D-16); teléfonos, licencias y textos no.
SELECT pg_temp.afirmar(NOT EXISTS (
    SELECT 1 FROM information_schema.columns
     WHERE table_schema = 'reporting'
       AND column_name ~* '(telefono|phone|identificador|licencia|remitente|payload)'),
    'CA-B06 las vistas de reporting no exponen teléfonos, identificadores ni licencias');
SELECT pg_temp.afirmar(has_schema_privilege('bi_reader', 'reporting', 'USAGE')
    AND has_table_privilege('bi_reader', 'reporting.viaje_lotes', 'SELECT')
    AND NOT has_table_privilege('bi_reader', 'reporting.viaje_lotes', 'INSERT'),
    'CA-B06 bi_reader lee reporting y no escribe');
SELECT pg_temp.afirmar(NOT has_schema_privilege('bi_reader', 'transporte', 'USAGE')
    AND NOT has_schema_privilege('bi_reader', 'iam', 'USAGE')
    AND NOT has_schema_privilege('bi_reader', 'core', 'USAGE')
    AND NOT has_schema_privilege('bi_reader', 'n8n', 'USAGE'),
    'CA-B06 bi_reader no accede a transporte, iam, core ni n8n');
SELECT pg_temp.afirmar(NOT has_schema_privilege('app', 'n8n', 'USAGE'), 'app no accede al esquema de n8n');
SELECT pg_temp.afirmar(has_table_privilege('app', 'core.audit_log', 'INSERT')
    AND NOT EXISTS (SELECT 1 FROM pg_tables
                     WHERE (tablename LIKE '%audit%' OR tablename LIKE '%historial%')
                       AND schemaname IN ('core','iam','transporte','notif','ia','config')
                       AND (has_table_privilege('app', format('%I.%I', schemaname, tablename), 'UPDATE')
                            OR has_table_privilege('app', format('%I.%I', schemaname, tablename), 'DELETE'))),
    'app solo inserta en toda tabla de auditoría o historial');
SELECT pg_temp.afirmar(NOT has_table_privilege('app', 'transporte.viajes', 'DELETE')
    AND NOT has_table_privilege('app', 'transporte.viaje_lotes', 'DELETE')
    AND has_table_privilege('app', 'transporte.viaje_lotes', 'UPDATE')
    AND has_table_privilege('app', 'config.parametros', 'DELETE'),
    'app usa baja lógica: sin DELETE en viajes ni lotes; sí en configuración editable');
SELECT pg_temp.afirmar(NOT has_table_privilege('app', 'core.recipients', 'SELECT')
    AND NOT has_table_privilege('app', 'core.outbox', 'INSERT'),
    'app no accede a las tablas de la fase 2 (001)');
SELECT pg_temp.afirmar(NOT has_database_privilege('public', current_database(), 'CONNECT')
    AND has_database_privilege('bi_reader', current_database(), 'CONNECT')
    AND NOT has_database_privilege('bi_reader', current_database(), 'TEMPORARY'),
    'solo roles explícitos se conectan; bi_reader sin tablas temporales');
SELECT pg_temp.afirmar(NOT EXISTS (SELECT 1 FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
                                    WHERE n.nspname = 'reporting' AND c.relkind IN ('r','v','m')
                                      AND NOT has_table_privilege('bi_reader', c.oid, 'SELECT')),
    'CA-B06 bi_reader puede leer toda vista de reporting');
SET LOCAL ROLE bi_reader;
SELECT pg_temp.afirmar((SELECT count(*) = 1 FROM reporting.viaje_lotes WHERE codigo = 'PRB-261128-001'),
    'CA-B06 bi_reader consulta reporting.viaje_lotes (1 lote vigente)');
SELECT pg_temp.debe_fallar($$SELECT 1 FROM transporte.viajes$$, '42501', 'CA-B06 bi_reader no lee transporte.viajes');
RESET ROLE;

ROLLBACK;
\echo 'Pruebas CA-B terminadas sin fallas (ROLLBACK: no quedaron datos).'
