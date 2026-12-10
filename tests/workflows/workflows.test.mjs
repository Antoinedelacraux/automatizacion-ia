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
function ejecutar(js, items) {
  const $input = { all: () => items.map((json) => ({ json })), first: () => ({ json: items[0] }) };
  return new Function('$input', js)($input).map((i) => i.json);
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
