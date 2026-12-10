import { workflow, node, trigger, sticky, expr, newCredential } from '@n8n/workflow-sdk';

// Recuperación de mensajes de WhatsApp perdidos (fase 3.10, CA-W05, ADR-020). Solo integra: el backend fija la ventana
// (parámetros recuperacion.*) y dice qué ids faltan; los faltantes se reinyectan en ap__wa_entrada por su propio webhook,
// así siguen exactamente el mismo camino que un mensaje normal. Sin reglas de negocio, teléfonos, claves ni IDs.
// Los bloques entre marcadores <...> se prueban con Node en tests/workflows/.

const VENTANA = `// <ventana>
// C11: { activa, ejecucion_id, desde, hasta } (ISO 8601 UTC). Inactiva o incompleta → no se hace nada.
const v = $input.first().json;
return v && v.activa === true && Number.isInteger(v.ejecucion_id) && typeof v.desde === 'string' && typeof v.hasta === 'string'
  ? [{ json: { ejecucion_id: v.ejecucion_id, desde: v.desde, hasta: v.hasta } }] : [];
// </ventana>`;

const INSTANCIAS = `// <instancias>
// fetchInstances → solo las instancias conectadas (open). No se propaga nada más (la respuesta trae claves).
const { ejecucion_id, desde, hasta } = $('Ventana').first().json;
const salida = [];
for (const item of $input.all()) {
  const i = item.json;
  const nombre = String(i.name ?? i.instanceName ?? '');
  if (i.connectionStatus !== 'open' || !/^[A-Za-z0-9_-]{1,100}$/.test(nombre)) continue;
  salida.push({ json: { ejecucion_id, instancia: nombre, desde, hasta } });
}
return salida;
// </instancias>`;

const ENTRANTES = `// <entrantes>
// findMessages (C1 guardado por Evolution) → por instancia: ids de mensajes entrantes de personas, del más antiguo al
// más nuevo. fromMe, grupos y difusiones se descartan aquí y otra vez al normalizar en ap__wa_entrada.
const instancias = $('Instancias').all();
return $input.all().map((item, i) => {
  const m = item.json.messages ?? {};
  const todos = Array.isArray(m.records) ? m.records : [];
  const registros = todos
    .filter((r) => r && r.key && r.key.fromMe !== true && typeof r.key.id === 'string' && r.key.id !== ''
      && /@(s\\.whatsapp\\.net|lid)$/.test(String(r.key.remoteJid ?? '')))
    .sort((a, b) => Number(a.messageTimestamp) - Number(b.messageTimestamp));
  // truncado: Evolution tenía en la ventana más mensajes (de todo tipo) que los de la página leída
  const truncado = Number.isInteger(m.total) && m.total > todos.length;
  const { ejecucion_id, instancia } = instancias[i].json;
  return { json: { ejecucion_id, instancia, truncado, ids: registros.map((r) => r.key.id).slice(-1000), registros } };
});
// </entrantes>`;

const REINYECTAR = `// <reinyectar>
// Respuesta de /interno/recuperacion/faltantes → un evento messages.upsert por cada faltante, del más antiguo al más
// nuevo (la entrada responde de inmediato y procesa en paralelo: el orden es aproximado, ADR-020).
const entrantes = $('Entrantes').all();
const salida = [];
$input.all().forEach((item, i) => {
  const faltan = new Set(Array.isArray(item.json.faltantes) ? item.json.faltantes : []);
  const e = entrantes[i].json;
  for (const r of e.registros) {
    if (faltan.has(r.key.id)) {
      faltan.delete(r.key.id);   // un id repetido se reinyecta una sola vez
      salida.push({ json: { event: 'messages.upsert', instance: e.instancia, data: r, recuperado: true } });
    }
  }
});
return salida;
// </reinyectar>`;

const cada10min = trigger({
  type: 'n8n-nodes-base.scheduleTrigger', version: 1.2,
  config: {
    name: 'Cada 10 min',
    parameters: { rule: { interval: [{ field: 'minutes', minutesInterval: 10 }] } },
    position: [240, 300],
  },
  output: [{}],
});

const pedirVentana = node({
  type: 'n8n-nodes-base.httpRequest', version: 4.2,
  config: {
    name: 'Pedir ventana',
    parameters: {
      method: 'POST', url: 'http://app:8080/interno/recuperacion/ventana',
      authentication: 'genericCredentialType', genericAuthType: 'httpHeaderAuth',
      sendBody: true, specifyBody: 'json', jsonBody: '{}',
      options: { timeout: 20000 },
    },
    credentials: { httpHeaderAuth: newCredential('Backend interno') },
    position: [480, 300],
  },
  output: [{}],
});

const ventana = node({
  type: 'n8n-nodes-base.code', version: 2,
  config: { name: 'Ventana', parameters: { mode: 'runOnceForAllItems', language: 'javaScript', jsCode: VENTANA }, position: [720, 300] },
  output: [{ ejecucion_id: 1, desde: '2026-12-10T12:00:00Z', hasta: '2026-12-10T14:55:00Z' }],
});

const instancias = node({
  type: 'n8n-nodes-base.code', version: 2,
  config: { name: 'Instancias', parameters: { mode: 'runOnceForAllItems', language: 'javaScript', jsCode: INSTANCIAS }, position: [1200, 300] },
  output: [{ ejecucion_id: 1, instancia: 'bot-prueba', desde: '2026-12-10T12:00:00Z', hasta: '2026-12-10T14:55:00Z' }],
});

const entrantes = node({
  type: 'n8n-nodes-base.code', version: 2,
  config: { name: 'Entrantes', parameters: { mode: 'runOnceForAllItems', language: 'javaScript', jsCode: ENTRANTES }, position: [1680, 300] },
  output: [{ ejecucion_id: 1, instancia: 'bot-prueba', truncado: false, ids: [], registros: [] }],
});

const faltantes = node({
  type: 'n8n-nodes-base.httpRequest', version: 4.2,
  config: {
    name: 'Consultar faltantes',
    parameters: {
      method: 'POST', url: 'http://app:8080/interno/recuperacion/faltantes',
      authentication: 'genericCredentialType', genericAuthType: 'httpHeaderAuth',
      sendBody: true, specifyBody: 'json', jsonBody: expr('{{ JSON.stringify({ ejecucion_id: $json.ejecucion_id, canal: "whatsapp", instancia: $json.instancia, ids: $json.ids, truncado: $json.truncado }) }}'),
      options: { timeout: 20000 },
    },
    credentials: { httpHeaderAuth: newCredential('Backend interno') },
    position: [1920, 300],
  },
  output: [{}],
});

const aReinyectar = node({
  type: 'n8n-nodes-base.code', version: 2,
  config: { name: 'Reinyectar', parameters: { mode: 'runOnceForAllItems', language: 'javaScript', jsCode: REINYECTAR }, position: [2160, 300] },
  output: [{ event: 'messages.upsert', instance: 'bot-prueba', data: {} }],
});

const listar = node({
  type: 'n8n-nodes-base.httpRequest', version: 4.2,
  config: {
    name: 'Listar instancias',
    parameters: {
      method: 'GET', url: 'http://evolution:8080/instance/fetchInstances',
      authentication: 'genericCredentialType', genericAuthType: 'httpHeaderAuth',
      options: { timeout: 15000 },
    },
    credentials: { httpHeaderAuth: newCredential('Evolution API') },
    position: [960, 300],
  },
  output: [{ name: 'bot-prueba', connectionStatus: 'open' }],
});

const buscar = node({
  type: 'n8n-nodes-base.httpRequest', version: 4.2,
  config: {
    name: 'Buscar mensajes',
    parameters: {
      method: 'POST',
      url: expr('http://evolution:8080/chat/findMessages/{{ encodeURIComponent($json.instancia) }}'),
      authentication: 'genericCredentialType', genericAuthType: 'httpHeaderAuth',
      sendBody: true, specifyBody: 'json',
      // gte y lte juntos (si falta uno, Evolution ignora el filtro); offset = tamaño de página, más reciente primero
      jsonBody: expr('{{ JSON.stringify({ where: { messageTimestamp: { gte: $json.desde, lte: $json.hasta } }, page: 1, offset: 1000 }) }}'),
      options: { timeout: 30000 },
    },
    credentials: { httpHeaderAuth: newCredential('Evolution API') },
    position: [1440, 300],
  },
  output: [{ messages: { total: 0, pages: 0, currentPage: 1, records: [] } }],
});

const reinyectar = node({
  type: 'n8n-nodes-base.httpRequest', version: 4.2,
  config: {
    name: 'Reinyectar en la entrada',
    parameters: {
      method: 'POST', url: 'http://127.0.0.1:5678/webhook/wa/entrada',
      authentication: 'genericCredentialType', genericAuthType: 'httpHeaderAuth',
      sendBody: true, specifyBody: 'json', jsonBody: expr('{{ JSON.stringify($json) }}'),
      // de a uno y con pausa (≤ 200 por instancia y corrida): no se satura la entrada; orden aproximado
      options: { timeout: 15000, batching: { batch: { batchSize: 1, batchInterval: 1000 } } },
    },
    credentials: { httpHeaderAuth: newCredential('Webhook Evolution') },
    position: [2400, 300],
  },
  output: [{}],
});

const nota = sticky('## ap__wa_recuperar (fase 3.10, CA-W05)\nCada 10 min: ventana del backend → instancias conectadas '
  + '→ mensajes de Evolution en la ventana → el backend dice cuáles faltan → se reinyectan en ap__wa_entrada. '
  + 'Credenciales: «Backend interno», «Evolution API» (header apikey) y «Webhook Evolution». Desactivar desde el panel: '
  + 'automatizacion.recuperacion.activa. Asignar «ap__error_handler» como Error workflow (Settings).', [cada10min], { color: 4 });

export default workflow('ap-wa-recuperar', 'ap__wa_recuperar', {
  settings: { timezone: 'America/Lima', executionTimeout: 300, saveDataSuccessExecution: 'none', saveDataErrorExecution: 'none', saveManualExecutions: false },
})
  .add(cada10min)
  .to(pedirVentana)
  .to(ventana)
  .to(listar)
  .to(instancias)
  .to(buscar)
  .to(entrantes)
  .to(faltantes)
  .to(aReinyectar)
  .to(reinyectar)
  .add(nota);
