import { workflow, node, trigger, sticky, expr, newCredential } from '@n8n/workflow-sdk';

// Sub-workflow de IA (fase 3.3): SOLO simulado. Devuelve la respuesta simulada que trae el PedidoIA (C4) y la entrega a
// /interno/ia/resultado. No existe rama a la API de Anthropic: llegará en la fase 3.9 con autorización (costo cero aquí).
// Si el backend pide el único reintento (RN-9.3), se simula una vez más; nunca hay un tercer intento.

const SIMULAR = `// <simular_ia>
// n8n en modo mock: nunca llama a la API. Un pedido que no es mock o no trae respuesta simulada se informa como error.
const entrada = $input.first().json;
const pedido = entrada.pedido_ia ?? entrada;
const usage = { input_tokens: 0, output_tokens: 0, cache_read_input_tokens: 0, cache_creation_input_tokens: 0 };
if (pedido.modo !== 'mock' || typeof pedido.respuesta_mock !== 'string') {
  return [{ json: { llamada_id: pedido.llamada_id, ok: false, contenido: null, usage, latencia_ms: 0,
    error: 'n8n está en modo mock: el pedido no trae respuesta simulada' } }];
}
return [{ json: { llamada_id: pedido.llamada_id, ok: true, contenido: pedido.respuesta_mock, usage, latencia_ms: 0, error: null } }];
// </simular_ia>`;

const entregar = (nombre, x) => node({
  type: 'n8n-nodes-base.httpRequest', version: 4.2,
  config: {
    name: nombre,
    parameters: {
      method: 'POST',
      url: 'http://app:8080/interno/ia/resultado',
      authentication: 'genericCredentialType',
      genericAuthType: 'httpHeaderAuth',
      sendBody: true,
      specifyBody: 'json',
      jsonBody: expr('{{ JSON.stringify($json) }}'),
      options: { timeout: 30000 },
    },
    credentials: { httpHeaderAuth: newCredential('Backend interno') },
    retryOnFail: true, maxTries: 3, waitBetweenTries: 2000,   // seguro: el backend acepta un solo resultado por llamada
    position: [x, 300],
  },
  output: [{ aceptado: true, inbound_message_id: 1, accion: 'ninguna', motivo: 'registrado', pedido_ia: null }],
});

const simular = (nombre, x) => node({
  type: 'n8n-nodes-base.code', version: 2,
  config: { name: nombre, parameters: { mode: 'runOnceForAllItems', language: 'javaScript', jsCode: SIMULAR }, position: [x, 300] },
  output: [{ llamada_id: 1, ok: true, contenido: '{}', latencia_ms: 0, error: null }],
});

const inicio = trigger({
  type: 'n8n-nodes-base.executeWorkflowTrigger', version: 1.1,
  config: { name: 'Pedido de IA', parameters: { inputSource: 'passthrough' }, position: [240, 300] },
  output: [{ inbound_message_id: 1, accion: 'interpretar_ia', pedido_ia: { llamada_id: 1, modo: 'mock', respuesta_mock: '{}' } }],
});

const reintento = node({
  type: 'n8n-nodes-base.filter', version: 2.2,
  config: {
    name: '¿Reintento?',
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
  output: [{ accion: 'interpretar_ia', pedido_ia: { llamada_id: 2, modo: 'mock', respuesta_mock: '{}' } }],
});

const nota = sticky('## ap__ia_interpretar (fase 3.3, solo mock)\nSin llamadas a la API ni credencial de Anthropic. '
  + 'El modo live se agrega en la fase 3.9 con autorización.', [inicio], { color: 3 });

export default workflow('ap-ia-interpretar', 'ap__ia_interpretar', {
  settings: { timezone: 'America/Lima', executionTimeout: 60, saveDataSuccessExecution: 'none', saveDataErrorExecution: 'none', saveManualExecutions: false,
    callerPolicy: 'workflowsFromSameOwner' },
})
  .add(inicio)
  .to(simular('Simular IA', 480))
  .to(entregar('Entregar resultado', 720))
  .to(reintento)
  .to(simular('Simular IA (reintento)', 1200))
  .to(entregar('Entregar reintento', 1440))
  .add(nota);
