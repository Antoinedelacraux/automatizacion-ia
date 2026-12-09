import { workflow, node, trigger, sticky, expr, newCredential } from '@n8n/workflow-sdk';

// Manejador de errores de todos los workflows ap__ (se asigna como «Error workflow» en cada uno al crearlos en n8n).
// Registra el fallo en core.error_log vía backend, que genera la alerta sistema.alerta (una por ejecución).

const MAPEAR = `// <mapear_error>
const e = $input.first().json;
const texto = (v, max) => (v === undefined || v === null ? null : String(v).slice(0, max));
return [{ json: {
  workflow: texto(e.workflow?.name, 200) ?? 'desconocido',
  nodo: texto(e.execution?.lastNodeExecuted ?? e.trigger?.error?.node?.name, 200),
  mensaje: texto(e.execution?.error?.message ?? e.trigger?.error?.message, 2000) ?? 'Error sin mensaje',
  // sin id de ejecución (falla del disparador): clave estable para que los reintentos no dupliquen la alerta
  ejecucion_id: texto(e.execution?.id, 100)
    ?? texto('disparador-' + (e.workflow?.id ?? e.workflow?.name ?? '') + '-' + (e.trigger?.error?.timestamp ?? ''), 100),
} }];
// </mapear_error>`;

const alFallar = trigger({
  type: 'n8n-nodes-base.errorTrigger', version: 1,
  config: { name: 'Error en un workflow', position: [240, 300] },
  output: [{ workflow: { name: 'ap__wa_entrada' }, execution: { id: '1', lastNodeExecuted: 'Entregar al backend', error: { message: 'timeout' } } }],
});

const mapear = node({
  type: 'n8n-nodes-base.code', version: 2,
  config: { name: 'Mapear error', parameters: { mode: 'runOnceForAllItems', language: 'javaScript', jsCode: MAPEAR }, position: [480, 300] },
  output: [{ workflow: 'ap__wa_entrada', nodo: 'Entregar al backend', mensaje: 'timeout', ejecucion_id: '1' }],
});

const registrar = node({
  type: 'n8n-nodes-base.httpRequest', version: 4.2,
  config: {
    name: 'Registrar en el backend',
    parameters: {
      method: 'POST', url: 'http://app:8080/interno/errores',
      authentication: 'genericCredentialType', genericAuthType: 'httpHeaderAuth',
      sendBody: true, specifyBody: 'json', jsonBody: expr('{{ JSON.stringify($json) }}'),
      options: { timeout: 15000 },
    },
    credentials: { httpHeaderAuth: newCredential('Backend interno') },
    retryOnFail: true, maxTries: 3, waitBetweenTries: 5000,
    position: [720, 300],
  },
  output: [{ registrado: true, error_id: 1, alertas_encoladas: 1 }],
});

const nota = sticky('## ap__error_handler\nError workflow de todos los ap__. Sin datos sensibles: solo nombre, nodo, mensaje e id de ejecución.',
  [alFallar], { color: 2 });

export default workflow('ap-error-handler', 'ap__error_handler', {
  settings: { timezone: 'America/Lima', executionTimeout: 60 },
})
  .add(alFallar)
  .to(mapear)
  .to(registrar)
  .add(nota);
