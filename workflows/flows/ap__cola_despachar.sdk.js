import { workflow, node, trigger, sticky, expr, newCredential } from '@n8n/workflow-sdk';

// Despachador de la cola de salida (fase 3.3): SOLO dry_run. Reclama mensajes y los informa como «simulado» con el
// intento recibido (C9). No hay nodo de Evolution: el envío real (allowlist/live) llega en la fase 3.8 con autorización.
// El destino y el cuerpo no pasan del primer nodo (no se guardan en las ejecuciones).

const SIMULAR = `// <simular_envios>
const MODO_N8N = 'dry_run';   // fase 3.3: el más restrictivo siempre gana y aquí no existe otro
const r = $input.first().json;
const mensajes = Array.isArray(r.mensajes) ? r.mensajes : [];
return mensajes
  .filter((m) => Number.isInteger(m.id) && Number.isInteger(m.intento))
  .map((m) => ({ json: { id: m.id, estado: 'simulado', intento: m.intento, provider_message_id: null,
    error: null, modo: MODO_N8N } }));
// </simular_envios>`;

const cada15s = trigger({
  type: 'n8n-nodes-base.scheduleTrigger', version: 1.2,
  config: {
    name: 'Cada 15 s',
    parameters: { rule: { interval: [{ field: 'seconds', secondsInterval: 15 }] } },
    position: [240, 300],
  },
  output: [{}],
});

const http = (nombre, url, cuerpo, x) => node({
  type: 'n8n-nodes-base.httpRequest', version: 4.2,
  config: {
    name: nombre,
    parameters: {
      method: 'POST', url,
      authentication: 'genericCredentialType',
      genericAuthType: 'httpHeaderAuth',
      sendBody: true, specifyBody: 'json', jsonBody: cuerpo,
      options: { timeout: 15000 },
    },
    credentials: { httpHeaderAuth: newCredential('Backend interno') },
    position: [x, 300],
  },
  output: [{}],
});

const simular = node({
  type: 'n8n-nodes-base.code', version: 2,
  config: { name: 'Simular envíos', parameters: { mode: 'runOnceForAllItems', language: 'javaScript', jsCode: SIMULAR }, position: [720, 300] },
  output: [{ id: 1, estado: 'simulado', intento: 1, provider_message_id: null, error: null }],
});

const nota = sticky('## ap__cola_despachar (fase 3.3, solo dry_run)\nReclama y marca «simulado». Sin Evolution ni envíos reales.',
  [cada15s], { color: 3 });

export default workflow('ap-cola-despachar', 'ap__cola_despachar', {
  settings: { timezone: 'America/Lima', executionTimeout: 60, saveDataSuccessExecution: 'none', saveDataErrorExecution: 'none', saveManualExecutions: false },
})
  .add(cada15s)
  .to(http('Reclamar mensajes', 'http://app:8080/interno/salida/reclamar', '{"canal":"whatsapp"}', 480))
  .to(simular)
  .to(http('Informar resultado', expr('http://app:8080/interno/salida/{{ $json.id }}/resultado'),
    expr('{{ JSON.stringify({ estado: $json.estado, intento: $json.intento, provider_message_id: null, error: null }) }}'), 960))
  .add(nota);
