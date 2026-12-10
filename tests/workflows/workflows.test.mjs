// Pruebas de los workflows de n8n sin n8n (fase 3.3): la lógica de los nodos Code se extrae de las fuentes SDK y se
// ejecuta con fixtures ficticios; además se revisa CA-S12 (sin teléfonos, claves ni IDs de negocio en los workflows).
// Uso: node --test tests/workflows/
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import { join, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const raiz = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const fuente = (rel) => readFileSync(join(raiz, rel), 'utf8');

/** Código de un nodo Code: la constante plantilla `const NOMBRE = \`...\`;` evaluada como la vería n8n. */
function codigo(rel, constante) {
  const m = fuente(rel).match(new RegExp('const ' + constante + ' = `([\\s\\S]*?)`;'));
  assert.ok(m, `falta ${constante} en ${rel}`);
  assert.ok(!m[1].includes('${'), 'el código del nodo no interpola nada de la fuente');
  return new Function('return `' + m[1] + '`;')();
}

/** Ejecuta el código de un nodo Code (modo runOnceForAllItems) con los ítems dados. */
function ejecutar(js, items, nodos = {}) {
  const $input = { all: () => items.map((json) => ({ json })), first: () => ({ json: items[0] }) };
  // $('Nodo') devuelve la salida de otro nodo (fixtures por nombre), como en n8n
  const $ = (nombre) => {
    assert.ok(nombre in nodos, `el código pide el nodo ${nombre}`);
    return { all: () => nodos[nombre].map((json) => ({ json })), first: () => ({ json: nodos[nombre][0] }) };
  };
  return new Function('$input', '$', js)($input, $).map((i) => i.json);
}

const fixture = (n) => JSON.parse(fuente(`tests/fixtures/evolution/${n}.json`));
const normalizar = codigo('workflows/flows/ap__wa_entrada.sdk.js', 'NORMALIZAR');

test('texto de Evolution → MensajeEntrante (C2)', () => {
  const [m] = ejecutar(normalizar, [{ body: fixture('texto') }]);   // el webhook de n8n entrega el payload en body
  assert.deepEqual({ ...m, payload_crudo: undefined }, {
    canal: 'whatsapp', instancia: 'bot-prueba', provider_message_id: '3EB0A1B2C3D4E5F6',
    remitente: { tipo: 'phone', id: '51900000001', alt_id: null },
    tipo: 'texto', texto: 'FUNDO PROCOM\nDESTINO SAFCO', media: null,
    enviado_en: '2026-11-28T13:59:00.000Z', payload_crudo: undefined,
  });
  assert.equal(m.payload_crudo.event, 'messages.upsert');
});

test('texto extendido, imagen con leyenda y LID con número alterno', () => {
  const [ext] = ejecutar(normalizar, [fixture('texto_extendido')]);
  assert.equal(ext.texto, 'Hola, buenos días');
  assert.equal(ext.enviado_en, '2026-11-28T13:59:00.000Z', 'timestamp como texto');

  const [img] = ejecutar(normalizar, [fixture('imagen')]);
  assert.equal(img.tipo, 'imagen');
  assert.equal(img.texto, 'llegó F9J-813');
  assert.deepEqual(img.media, { mime: 'image/jpeg', bytes: 123456 });

  const [lid] = ejecutar(normalizar, [fixture('lid')]);
  assert.deepEqual(lid.remitente, { tipo: 'lid', id: '123456789012345', alt_id: '51900000003' });
});

test('se ignoran mensajes propios, grupos, difusiones y otros eventos', () => {
  for (const n of ['propio', 'grupo', 'difusion', 'estado']) {
    assert.deepEqual(ejecutar(normalizar, [fixture(n)]), [], n);
  }
  assert.deepEqual(ejecutar(normalizar, [{ event: 'messages.upsert', data: { key: { remoteJid: 'x@s.whatsapp.net', id: '1' } } }]), []);
});

test('texto largo se recorta al límite del contrato', () => {
  const p = fixture('texto');
  p.data.message.conversation = 'A'.repeat(5000);
  assert.equal(ejecutar(normalizar, [p])[0].texto.length, 4000);
});

test('IA simulada: devuelve la respuesta del pedido y nunca llama a la API', () => {
  const simular = codigo('workflows/flows/ap__ia_interpretar.sdk.js', 'SIMULAR');
  const [ok] = ejecutar(simular, [{ accion: 'interpretar_ia', pedido_ia: { llamada_id: 7, modo: 'mock', respuesta_mock: '{"intencion":"irrelevante"}' } }]);
  assert.deepEqual(ok, { llamada_id: 7, ok: true, contenido: '{"intencion":"irrelevante"}',
    usage: { input_tokens: 0, output_tokens: 0, cache_read_input_tokens: 0, cache_creation_input_tokens: 0 }, latencia_ms: 0, error: null });

  const [live] = ejecutar(simular, [{ pedido_ia: { llamada_id: 8, modo: 'live', respuesta_mock: null } }]);
  assert.equal(live.ok, false);
  assert.equal(live.contenido, null);
  assert.doesNotMatch(simular, /fetch\(|anthropic|x-api-key|\$http|helpers\.request/i);
});

test('despachador dry_run: todo se informa como simulado con su intento', () => {
  const simular = codigo('workflows/flows/ap__cola_despachar.sdk.js', 'SIMULAR');
  const r = ejecutar(simular, [{ modo: 'live', intervalo_ms: 4000, mensajes: [
    { id: 1, destino: '51900000001', cuerpo: 'x', intento: 1, es_prueba: true },
    { id: 2, destino: '51900000002', cuerpo: 'y', intento: 3, es_prueba: false },
    { id: 'malo', intento: 1 },
  ] }]);
  assert.deepEqual(r.map((m) => [m.id, m.estado, m.intento]), [[1, 'simulado', 1], [2, 'simulado', 3]]);
  assert.ok(r.every((m) => m.destino === undefined && m.cuerpo === undefined), 'destino y cuerpo no siguen en el flujo');
  assert.deepEqual(ejecutar(simular, [{ mensajes: [] }]), []);
});

test('medio: solo imágenes permitidas pasan como binario (fase 3.7)', () => {
  const js = codigo('workflows/flows/ap__medio_descargar.sdk.js', 'A_BINARIO');
  const correr = (items) => {
    const $input = { all: () => items.map((json) => ({ json })) };
    const $ = () => ({ item: { json: { inbound_message_id: 7 } } });
    return new Function('$input', '$', js)($input, $);
  };
  const [ok] = correr([{ base64: 'data:image/png;base64,iVBORw0KGgo=', mimetype: 'image/png' }]);
  assert.deepEqual(ok.json, { inbound_message_id: 7, mime: 'image/png', omitido: false });
  assert.equal(ok.binary.archivo.data, 'iVBORw0KGgo=');
  assert.equal(ok.binary.archivo.fileName, 'evidencia.png');
  for (const malo of [{ base64: 'QUJD', mimetype: 'application/pdf' }, { base64: '', mimetype: 'image/jpeg' }, {}]) {
    const [r] = correr([malo]);
    assert.equal(r.json.omitido, true);
    assert.equal(r.binary, undefined);
  }
});

test('manejador de errores: mapea la ejecución fallida', () => {
  const mapear = codigo('workflows/core/ap__error_handler.sdk.js', 'MAPEAR');
  const [e] = ejecutar(mapear, [{ workflow: { name: 'ap__wa_entrada' }, execution: { id: '91', lastNodeExecuted: 'Entregar al backend', error: { message: 'x'.repeat(3000) } } }]);
  assert.equal(e.workflow, 'ap__wa_entrada');
  assert.equal(e.nodo, 'Entregar al backend');
  assert.equal(e.mensaje.length, 2000);
  assert.equal(e.ejecucion_id, '91');
});

// --- Fase 3.10: recuperación de mensajes perdidos (ap__wa_recuperar, CA-W05) ---------------------------------------
const REC = 'workflows/flows/ap__wa_recuperar.sdk.js';
const V = { ejecucion_id: 7, desde: '2026-12-10T12:00:00Z', hasta: '2026-12-10T14:55:00Z' };
const registro = (id, jid, ts, extra = {}) => ({ id: 'fila-' + id, key: { remoteJid: jid, fromMe: false, id, ...extra.key },
  messageType: 'conversation', message: { conversation: 'Hola ' + id }, messageTimestamp: ts, instanceId: 'x', ...extra.raiz });

test('recuperación: ventana inactiva o incompleta no hace nada', () => {
  const ventana = codigo(REC, 'VENTANA');
  assert.deepEqual(ejecutar(ventana, [{ activa: false }]), []);
  assert.deepEqual(ejecutar(ventana, [{ activa: true, desde: V.desde, hasta: V.hasta }]), [], 'sin corrida');
  assert.deepEqual(ejecutar(ventana, [{ activa: true, ...V, extra: 1 }]), [V]);
});

test('recuperación: solo instancias conectadas y sin propagar claves', () => {
  const r = ejecutar(codigo(REC, 'INSTANCIAS'), [
    { name: 'bot-prueba', connectionStatus: 'open', token: 'SECRETO' },
    { name: 'otra', connectionStatus: 'close' },
    { name: 'mal nombre', connectionStatus: 'open' },
  ], { Ventana: [V] });
  assert.deepEqual(r, [{ ejecucion_id: 7, instancia: 'bot-prueba', desde: V.desde, hasta: V.hasta }]);
});

test('recuperación: entrantes de personas, en orden, sin propios ni grupos', () => {
  const [e] = ejecutar(codigo(REC, 'ENTRANTES'), [{ messages: { total: 5, pages: 1, currentPage: 1, records: [
    registro('B', '51900000001@s.whatsapp.net', 1795874400),
    registro('A', '123456789012345@lid', 1795874340, { key: { remoteJidAlt: '51900000003@s.whatsapp.net' } }),
    registro('P', '51900000001@s.whatsapp.net', 1795874500, { key: { fromMe: true } }),
    registro('G', '120363000000000000@g.us', 1795874500),
    registro('D', 'status@broadcast', 1795874500),
  ] } }], { Instancias: [{ instancia: 'bot-prueba', ...V }] });
  assert.equal(e.instancia, 'bot-prueba');
  assert.equal(e.ejecucion_id, 7);
  assert.equal(e.truncado, false, 'total = registros leídos');
  assert.deepEqual(e.ids, ['A', 'B']);
  assert.deepEqual(ejecutar(codigo(REC, 'ENTRANTES'), [{}], { Instancias: [{ instancia: 'x' }] })[0].ids, []);
  const [t] = ejecutar(codigo(REC, 'ENTRANTES'), [{ messages: { total: 1500, records: [registro('C', '51900000001@s.whatsapp.net', 1)] } }],
    { Instancias: [{ instancia: 'x', ...V }] });
  assert.equal(t.truncado, true, 'Evolution tenía más que la página');
});

test('recuperación: se reinyectan solo los faltantes y la entrada los normaliza igual (LID incluido)', () => {
  const registros = [registro('A', '123456789012345@lid', 1795874340, { key: { remoteJidAlt: '51900000003@s.whatsapp.net' } }),
    registro('B', '51900000001@s.whatsapp.net', 1795874400)];
  const eventos = ejecutar(codigo(REC, 'REINYECTAR'), [{ faltantes: ['A', 'A', 'Z'] }],
    { Entrantes: [{ instancia: 'bot-prueba', total: 2, ids: ['A', 'B'], registros }] });
  assert.equal(eventos.length, 1, 'B ya estaba; Z no está en Evolution; A una sola vez');
  assert.equal(eventos[0].event, 'messages.upsert');
  assert.equal(eventos[0].recuperado, true);
  const [m] = ejecutar(normalizar, [{ body: eventos[0] }]);
  assert.equal(m.provider_message_id, 'A');
  assert.equal(m.instancia, 'bot-prueba');
  assert.deepEqual(m.remitente, { tipo: 'lid', id: '123456789012345', alt_id: '51900000003' });
  assert.equal(m.texto, 'Hola A');
  assert.equal(m.enviado_en, '2026-11-28T13:59:00.000Z');
  assert.equal(m.recuperado, true, 'el backend sabe que es recuperado (C2)');
  assert.equal(ejecutar(normalizar, [fixture('texto')])[0].recuperado, undefined, 'un mensaje normal no lo lleva');
});

test('tareas programadas: sigue con el mantenimiento si todo salió bien y falla si alguna tarea falló', () => {
  const comprobar = codigo('workflows/flows/ap__tarea_programada.sdk.js', 'COMPROBAR');
  const ok = { estado: 'ok' };
  const mant = { estado: 'ok', resumen: {}, evolution: { corte: '2026-11-21T08:00:00Z', corte_epoch: 1795248000 } };
  const nodos = { 'Presupuesto de IA': [ok], 'Seguimiento de viajes': [ok], 'Consolidado diario': [{ estado: 'omitida' }], Mantenimiento: [mant] };
  assert.deepEqual(ejecutar(comprobar, [mant], nodos), [mant]);
  assert.throws(() => ejecutar(comprobar, [mant], { ...nodos, 'Seguimiento de viajes': [{ error: { message: 'timeout' } }] }),
    /Seguimiento de viajes/);
  assert.throws(() => ejecutar(comprobar, [mant], { ...nodos, 'Presupuesto de IA': [{}] }), /Presupuesto de IA/);
});

test('CA-S12: los workflows no contienen teléfonos, claves, IDs de negocio ni envíos reales', () => {
  const archivos = ['workflows/core', 'workflows/flows'].flatMap((d) =>
    readdirSync(join(raiz, d)).filter((f) => f.endsWith('.sdk.js')).map((f) => `${d}/${f}`));
  assert.ok(archivos.length >= 4);
  for (const rel of archivos) {
    const s = fuente(rel);
    assert.doesNotMatch(s, /\b(51)?9\d{8}\b/, `${rel}: número de teléfono`);
    assert.doesNotMatch(s, /\b51\d{9}\b/, `${rel}: número de teléfono`);
    assert.doesNotMatch(s, /sk-ant-|Bearer\s+[A-Za-z0-9._-]{8,}|apikey\s*[:=]\s*['"][^'"]+|x-api-key/i, `${rel}: clave`);
    assert.doesNotMatch(s, /api\.anthropic\.com|\/message\/sendText/, `${rel}: llamada real (fase 3.3: solo mock y dry_run)`);
    assert.doesNotMatch(s, /\b(PROCOM|SAFCO|PRC-\d)/, `${rel}: datos de negocio`);
    assert.doesNotMatch(s, /fundo_id|persona_id\s*[:=]\s*\d|viaje_id\s*[:=]/, `${rel}: IDs de negocio`);
    assert.doesNotMatch(s, /\b[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\b/i, `${rel}: UUID`);
    assert.match(s, /timezone: 'America\/Lima'/, `${rel}: zona horaria`);
  }
});
