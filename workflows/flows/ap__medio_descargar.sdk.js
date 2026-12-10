import { workflow, node, trigger, sticky, expr, newCredential } from '@n8n/workflow-sdk';

// Descarga de una foto de llegada (fase 3.7, ADR-008). Sub-workflow de ap__wa_entrada cuando el backend responde
// `descargar_medio` (C3). Pide la imagen a Evolution y la sube al backend (C8), que valida el tipo real, el tamaño y
// el SHA-256 y decide la asociación. Sin reglas de negocio, sin IA (CA-L10), sin teléfonos ni IDs de negocio.
// Descargar no envía mensajes: no depende de WHATSAPP_MODE. Necesita Evolution (fase 5) para funcionar de verdad.

const A_BINARIO = `// <a_binario>
// Respuesta de Evolution (getBase64FromMediaMessage) → binario para el multipart. Solo imágenes permitidas.
const PERMITIDOS = ['image/jpeg', 'image/png', 'image/webp'];
const salida = [];
for (const item of $input.all()) {
  const b64 = typeof item.json.base64 === 'string' ? item.json.base64.replace(/^data:[^,]*,/, '') : '';
  const mime = String(item.json.mimetype ?? '').split(';')[0].trim().toLowerCase();
  const pedido = $('Pedido de medio').item.json;
  if (!b64 || !PERMITIDOS.includes(mime)) {
    salida.push({ json: { inbound_message_id: pedido.inbound_message_id, omitido: true, mime } });
    continue;
  }
  const ext = { 'image/jpeg': 'jpg', 'image/png': 'png', 'image/webp': 'webp' }[mime];
  salida.push({
    json: { inbound_message_id: pedido.inbound_message_id, mime, omitido: false },
    binary: { archivo: { data: b64, mimeType: mime, fileName: 'evidencia.' + ext } },
  });
}
return salida;
// </a_binario>`;

const pedido = trigger({
  type: 'n8n-nodes-base.executeWorkflowTrigger', version: 1.1,
  config: { name: 'Pedido de medio', parameters: { inputSource: 'passthrough' }, position: [240, 300] },
  output: [{ inbound_message_id: 1, provider_message_id: 'PRUEBA1', instancia: 'bot-prueba' }],
});

const descargar = node({
  type: 'n8n-nodes-base.httpRequest', version: 4.2,
  config: {
    name: 'Descargar de Evolution',
    parameters: {
      method: 'POST',
      url: expr('http://evolution:8080/chat/getBase64FromMediaMessage/{{ encodeURIComponent($json.instancia) }}'),
      authentication: 'genericCredentialType',
      genericAuthType: 'httpHeaderAuth',
      sendBody: true,
      specifyBody: 'json',
      jsonBody: expr('{{ JSON.stringify({ message: { key: { id: $json.provider_message_id } }, convertToMp4: false }) }}'),
      options: { timeout: 30000 },
    },
    credentials: { httpHeaderAuth: newCredential('Evolution API') },
    retryOnFail: true, maxTries: 3, waitBetweenTries: 3000,
    position: [480, 300],
  },
  output: [{ base64: 'iVBORw0KGgo=', mimetype: 'image/png' }],
});

const aBinario = node({
  type: 'n8n-nodes-base.code', version: 2,
  config: {
    name: 'Preparar archivo',
    parameters: { mode: 'runOnceForAllItems', language: 'javaScript', jsCode: A_BINARIO },
    position: [720, 300],
  },
  output: [{ inbound_message_id: 1, mime: 'image/png', omitido: false }],
});

const soloArchivos = node({
  type: 'n8n-nodes-base.filter', version: 2.2,
  config: {
    name: '¿Es imagen?',
    parameters: {
      conditions: {
        options: { caseSensitive: true, typeValidation: 'loose', version: 2 },
        combinator: 'and',
        conditions: [{ id: 'c1', leftValue: expr('{{ $json.omitido }}'), rightValue: true,
          operator: { type: 'boolean', operation: 'notEquals' } }],
      },
      options: {},
    },
    position: [960, 300],
  },
  output: [{ inbound_message_id: 1, mime: 'image/png' }],
});

const subir = node({
  type: 'n8n-nodes-base.httpRequest', version: 4.2,
  config: {
    name: 'Subir al backend',
    parameters: {
      method: 'POST',
      url: 'http://app:8080/interno/evidencias',
      authentication: 'genericCredentialType',
      genericAuthType: 'httpHeaderAuth',
      sendBody: true,
      contentType: 'multipart-form-data',
      bodyParameters: {
        parameters: [
          { parameterType: 'formData', name: 'inbound_message_id', value: expr('{{ $json.inbound_message_id }}') },
          { parameterType: 'formData', name: 'mime', value: expr('{{ $json.mime }}') },
          { parameterType: 'formBinaryData', name: 'archivo', inputDataFieldName: 'archivo' },
        ],
      },
      options: { timeout: 30000 },
    },
    credentials: { httpHeaderAuth: newCredential('Backend interno') },
    retryOnFail: true, maxTries: 3, waitBetweenTries: 2000,   // idempotente por inbound_message_id y SHA-256
    position: [1200, 300],
  },
  output: [{ evidencia_id: 'a3e1', estado: 'asociada' }],
});

const nota = sticky('## ap__medio_descargar (fase 3.7)\nSub-workflow: Evolution → backend. El backend valida la imagen y '
  + 'decide la llegada; aquí no hay reglas. Credenciales: «Evolution API» (apikey) y «Backend interno» (Bearer).',
  [pedido, descargar, aBinario, subir], { color: 4 });

export default workflow('ap-medio-descargar', 'ap__medio_descargar', {
  settings: { timezone: 'America/Lima', executionTimeout: 120, saveDataSuccessExecution: 'none', saveDataErrorExecution: 'none', saveManualExecutions: false },
})
  .add(pedido)
  .to(descargar)
  .to(aBinario)
  .to(soloArchivos)
  .to(subir)
  .add(nota);
