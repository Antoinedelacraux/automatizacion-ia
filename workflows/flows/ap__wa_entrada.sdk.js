import { workflow, node, trigger, sticky, expr, newCredential } from '@n8n/workflow-sdk';

// Entrada de WhatsApp (fase 3.3). Solo integra: normaliza el webhook de Evolution (C1 → C2), lo entrega al backend y
// ejecuta la AccionSiguiente (C3). Sin reglas de negocio, teléfonos, claves ni IDs de negocio (CA-S12).
// El bloque entre los marcadores <normalizar> se prueba con Node en tests/workflows/.

const NORMALIZAR = `// <normalizar>
// Evolution messages.upsert (C1) → MensajeEntrante (C2). Se ignoran: otros eventos, fromMe, grupos, difusiones.
const salida = [];
for (const item of $input.all()) {
  const p = item.json.body ?? item.json;
  if (!p || p.event !== 'messages.upsert' || !p.data || !p.data.key) continue;
  const d = p.data;
  const k = d.key;
  if (k.fromMe === true || !k.id) continue;
  const jid = String(k.remoteJid ?? '');
  if (!/@(s\\.whatsapp\\.net|lid)$/.test(jid)) continue;
  const usuario = jid.split('@')[0];
  if (!/^\\d{6,20}$/.test(usuario)) continue;
  const esLid = jid.endsWith('@lid');
  const altJid = String(k.remoteJidAlt ?? k.senderPn ?? d.senderPn ?? '');
  const alt = /^\\d{6,20}@s\\.whatsapp\\.net$/.test(altJid) ? altJid.split('@')[0] : null;

  const m = d.message ?? {};
  let tipo = 'otro';
  let texto = null;
  let media = null;
  if (typeof m.conversation === 'string') {
    tipo = 'texto'; texto = m.conversation;
  } else if (typeof m.extendedTextMessage?.text === 'string') {
    tipo = 'texto'; texto = m.extendedTextMessage.text;
  } else if (m.imageMessage) {
    tipo = 'imagen';
    texto = typeof m.imageMessage.caption === 'string' ? m.imageMessage.caption : null;
    const bytes = Number(m.imageMessage.fileLength);
    media = { mime: String(m.imageMessage.mimetype ?? 'application/octet-stream').slice(0, 100),
              bytes: Number.isFinite(bytes) && bytes >= 0 ? Math.floor(bytes) : null };
  } else if (m.protocolMessage?.editedMessage || m.editedMessage) {
    tipo = 'edicion';
  }
  const ts = Number(d.messageTimestamp);
  const enviadoEn = (Number.isFinite(ts) && ts > 0 ? new Date(ts * 1000) : new Date()).toISOString();

  salida.push({ json: {
    canal: 'whatsapp',
    instancia: String(p.instance ?? '').slice(0, 100),
    provider_message_id: String(k.id).slice(0, 200),
    remitente: { tipo: esLid ? 'lid' : 'phone', id: usuario, alt_id: esLid ? alt : null },
    tipo,
    texto: texto === null ? null : texto.slice(0, 4000),
    media,
    enviado_en: enviadoEn,
    payload_crudo: p,
  } });
}
return salida;
// </normalizar>`;

const webhook = trigger({
  type: 'n8n-nodes-base.webhook', version: 2,
  config: {
    name: 'Webhook Evolution',
    parameters: {
      httpMethod: 'POST',
      path: 'wa/entrada',
      authentication: 'headerAuth',          // el token va en un header configurado en Evolution, no en la URL
      responseMode: 'onReceived',
      options: { responseCode: 200 },
    },
    credentials: { httpHeaderAuth: newCredential('Webhook Evolution') },
    position: [240, 300],
  },
  output: [{ body: { event: 'messages.upsert', instance: 'bot-prueba', data: { key: { remoteJid: '00000000@s.whatsapp.net', fromMe: false, id: 'PRUEBA1' }, message: { conversation: 'Hola' }, messageTimestamp: 1795874340 } } }],
});

const normalizar = node({
  type: 'n8n-nodes-base.code', version: 2,
  config: {
    name: 'Normalizar mensaje',
    parameters: { mode: 'runOnceForAllItems', language: 'javaScript', jsCode: NORMALIZAR },
    position: [480, 300],
  },
  output: [{ canal: 'whatsapp', instancia: 'bot-prueba', provider_message_id: 'PRUEBA1', tipo: 'texto', texto: 'Hola' }],
});

const backend = node({
  type: 'n8n-nodes-base.httpRequest', version: 4.2,
  config: {
    name: 'Entregar al backend',
    parameters: {
      method: 'POST',
      url: 'http://app:8080/interno/mensajes',
      authentication: 'genericCredentialType',
      genericAuthType: 'httpHeaderAuth',
      sendBody: true,
      specifyBody: 'json',
      jsonBody: expr('{{ JSON.stringify($json) }}'),
      options: { timeout: 30000 },
    },
    credentials: { httpHeaderAuth: newCredential('Backend interno') },
    retryOnFail: true, maxTries: 3, waitBetweenTries: 2000,   // idempotente por provider_message_id
    position: [720, 300],
  },
  output: [{ inbound_message_id: 1, accion: 'ninguna', motivo: 'irrelevante', pedido_ia: null, medio: null }],
});

const soloIA = node({
  type: 'n8n-nodes-base.filter', version: 2.2,
  config: {
    name: '¿Interpretar con IA?',
    parameters: {
      conditions: {
        options: { caseSensitive: true, typeValidation: 'strict', version: 2 },
        combinator: 'and',
        conditions: [{ id: 'c1', leftValue: expr('{{ $json.accion }}'), rightValue: 'interpretar_ia',
          operator: { type: 'string', operation: 'equals' } }],
      },
      options: {},
    },
    position: [960, 300],
  },
  output: [{ accion: 'interpretar_ia', pedido_ia: { llamada_id: 1, modo: 'mock' } }],
});

const ia = node({
  type: 'n8n-nodes-base.executeWorkflow', version: 1.2,
  config: {
    name: 'Interpretar (ap__ia_interpretar)',
    parameters: {
      source: 'database',
      // se elige de la lista al crear el workflow en n8n (el id lo asigna n8n; no va en la fuente)
      workflowId: { __rl: true, mode: 'list', value: '', cachedResultName: 'ap__ia_interpretar' },
      options: { waitForSubWorkflow: false },
    },
    position: [1200, 300],
  },
  output: [{}],
});

const nota = sticky('## ap__wa_entrada (fase 3.3)\nNormaliza el webhook de Evolution y lo entrega al backend. '
  + 'El backend decide todo y encola las respuestas; este workflow nunca responde al usuario. '
  + 'Credenciales: «Webhook Evolution» (header) y «Backend interno» (Bearer).', [webhook, normalizar, backend], { color: 4 });

export default workflow('ap-wa-entrada', 'ap__wa_entrada', {
  settings: { timezone: 'America/Lima', executionTimeout: 60, saveDataSuccessExecution: 'none', saveDataErrorExecution: 'none', saveManualExecutions: false },
})
  .add(webhook)
  .to(normalizar)
  .to(backend)
  .to(soloIA)
  .to(ia)
  .add(nota);
