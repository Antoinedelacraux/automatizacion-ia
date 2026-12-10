import { workflow, node, trigger, sticky, expr, newCredential } from '@n8n/workflow-sdk';

const COMPROBAR = `// <comprobar>
// Con onError «continuar», una tarea fallida entrega { error } en lugar de { estado }. Si alguna falló, la ejecución
// termina en error (alerta de ap__error_handler) y no se purga Evolution ese día; si no, sigue con la respuesta del
// mantenimiento (que puede traer evolution.corte_epoch).
const tareas = ['Presupuesto de IA', 'Seguimiento de viajes', 'Consolidado diario', 'Mantenimiento'];
const fallidas = tareas.filter((n) => { const j = $(n).first().json || {}; return j.error !== undefined || typeof j.estado !== 'string'; });
if (fallidas.length > 0) {
  throw new Error('Fallaron tareas programadas: ' + fallidas.join(', '));
}
return [{ json: $('Mantenimiento').first().json }];
// </comprobar>`;

// Tareas programadas (3.7 seguimiento, 3.8 consolidado, ADR-021 presupuesto y mantenimiento). Cada 5 min avisa al
// backend, que decide todo con su reloj: presupuesto de la IA (RN-9.5), seguimiento (RN-6), consolidado (CA-M06) y
// mantenimiento (RN-4.2, retención). Cada tarea corre aunque falle la anterior (onError continúa); al final «Comprobar
// tareas» marca la ejecución como fallida si alguna falló, para que avise ap__error_handler. Sin reglas aquí, sin IA
// (CA-G09) y sin ejecuciones esperando: la corrida siguiente retoma (todo es idempotente, CA-G05). Una vez al día el
// mantenimiento devuelve `evolution.corte_epoch` y n8n borra los mensajes que Evolution guarda en su propia BD
// (credencial Postgres «Evolution BD», rol `evolution`, solo su BD). 30 + 60·4 = 270 s < 280 s de límite.

const cada5min = trigger({
  type: 'n8n-nodes-base.scheduleTrigger', version: 1.2,
  config: {
    name: 'Cada 5 min',
    parameters: { rule: { interval: [{ field: 'minutes', minutesInterval: 5 }] } },
    position: [240, 300],
  },
  output: [{ timestamp: '2026-11-28T11:05:00-05:00' }],
});

const presupuesto = node({
  type: 'n8n-nodes-base.httpRequest', version: 4.2,
  config: {
    name: 'Presupuesto de IA',
    parameters: {
      method: 'POST',
      url: 'http://app:8080/interno/tareas/presupuesto',
      authentication: 'genericCredentialType',
      genericAuthType: 'httpHeaderAuth',
      sendBody: true,
      specifyBody: 'json',
      jsonBody: expr('{{ JSON.stringify({ ejecutada_en: $now.toISO() }) }}'),
      options: { timeout: 30000 },
    },
    credentials: { httpHeaderAuth: newCredential('Backend interno') },
    executeOnce: true,
    onError: 'continueRegularOutput',
    position: [480, 300],
  },
  output: [{ estado: 'ok', resumen: { mes: '2026-11', pct_mes: 12.5, alertas: [], apagada: null, reactivada: false } }],
});

const seguimiento = node({
  type: 'n8n-nodes-base.httpRequest', version: 4.2,
  config: {
    name: 'Seguimiento de viajes',
    parameters: {
      method: 'POST',
      url: 'http://app:8080/interno/tareas/seguimiento',
      authentication: 'genericCredentialType',
      genericAuthType: 'httpHeaderAuth',
      sendBody: true,
      specifyBody: 'json',
      jsonBody: expr('{{ JSON.stringify({ ejecutada_en: $now.toISO() }) }}'),
      options: { timeout: 60000 },
    },
    credentials: { httpHeaderAuth: newCredential('Backend interno') },
    executeOnce: true,
    onError: 'continueRegularOutput',
    position: [720, 300],
  },
  output: [{ estado: 'ok', resumen: { a_pendiente: 0, recordatorios: 0, alertas: 0, cierres: 0 } }],
});

const consolidado = node({
  type: 'n8n-nodes-base.httpRequest', version: 4.2,
  config: {
    name: 'Consolidado diario',
    parameters: {
      method: 'POST',
      url: 'http://app:8080/interno/tareas/consolidado',
      authentication: 'genericCredentialType',
      genericAuthType: 'httpHeaderAuth',
      sendBody: true,
      specifyBody: 'json',
      jsonBody: expr('{{ JSON.stringify({ ejecutada_en: $now.toISO() }) }}'),
      options: { timeout: 60000 },
    },
    credentials: { httpHeaderAuth: newCredential('Backend interno') },
    executeOnce: true,
    onError: 'continueRegularOutput',
    position: [960, 300],
  },
  output: [{ estado: 'omitida', motivo: 'antes_de_la_hora' }],
});

const mantenimiento = node({
  type: 'n8n-nodes-base.httpRequest', version: 4.2,
  config: {
    name: 'Mantenimiento',
    parameters: {
      method: 'POST',
      url: 'http://app:8080/interno/tareas/mantenimiento',
      authentication: 'genericCredentialType',
      genericAuthType: 'httpHeaderAuth',
      sendBody: true,
      specifyBody: 'json',
      jsonBody: expr('{{ JSON.stringify({ ejecutada_en: $now.toISO() }) }}'),
      options: { timeout: 60000 },
    },
    credentials: { httpHeaderAuth: newCredential('Backend interno') },
    executeOnce: true,
    onError: 'continueRegularOutput',
    position: [1200, 300],
  },
  output: [{ estado: 'ok', resumen: { conversaciones_vencidas: 0, atascados: 0, fecha_purga: '2026-11-28' },
    evolution: { corte: '2026-11-21T08:00:00Z', corte_epoch: 1795248000 } }],
});

const comprobar = node({
  type: 'n8n-nodes-base.code', version: 2,
  config: {
    name: 'Comprobar tareas',
    parameters: { mode: 'runOnceForAllItems', language: 'javaScript', jsCode: COMPROBAR },
    position: [1440, 300],
  },
  output: [{ estado: 'ok', evolution: { corte: '2026-11-21T08:00:00Z', corte_epoch: 1795248000 } }],
});

const tocaPurga = node({
  type: 'n8n-nodes-base.filter', version: 2.2,
  config: {
    name: '¿Purgar Evolution?',
    parameters: {
      conditions: {
        options: { caseSensitive: true, typeValidation: 'loose', version: 2 },
        combinator: 'and',
        conditions: [{ id: 'c1', leftValue: expr('{{ $json.evolution?.corte_epoch ?? 0 }}'), rightValue: 0,
          operator: { type: 'number', operation: 'gt' } }],
      },
      options: {},
    },
    position: [1680, 300],
  },
  output: [{ evolution: { corte_epoch: 1795248000 } }],
});

// Solo mensajes (las actualizaciones y medios asociados se borran en cascada); un tope por corrida evita una
// transacción enorme la primera vez: lo que quede se borra al día siguiente.
const purgaEvolution = node({
  type: 'n8n-nodes-base.postgres', version: 2.9,
  config: {
    name: 'Purgar mensajes de Evolution',
    parameters: {
      resource: 'database',
      operation: 'executeQuery',
      query: 'WITH viejos AS (SELECT id FROM evolution_api."Message" WHERE "messageTimestamp" < $1 LIMIT 50000) '
        + 'DELETE FROM evolution_api."Message" m USING viejos v WHERE m.id = v.id',
      options: { queryReplacement: expr('{{ $json.evolution.corte_epoch }}'), connectionTimeout: 20 },
    },
    credentials: { postgres: newCredential('Evolution BD') },
    executeOnce: true,
    position: [1920, 300],
  },
  output: [{ success: true }],
});

const nota = sticky('## ap__tarea_programada (3.7, 3.8, ADR-021)\nCada 5 min → /interno/tareas/{presupuesto, seguimiento, '
  + 'consolidado, mantenimiento}. El backend usa su reloj, candados y las horas configuradas: dos corridas a la vez no '
  + 'se pisan, el consolidado y las purgas corren una vez al día. Credenciales: «Backend interno» (Bearer) y «Evolution BD» '
  + '(Postgres, host postgres, BD evolution, usuario evolution). Asignar ap__error_handler.',
  [cada5min, presupuesto, seguimiento, consolidado, mantenimiento, comprobar, tocaPurga, purgaEvolution], { color: 4 });

export default workflow('ap-tarea-programada', 'ap__tarea_programada', {
  settings: { timezone: 'America/Lima', executionTimeout: 280, saveDataSuccessExecution: 'none', saveDataErrorExecution: 'all', saveManualExecutions: false },
})
  .add(cada5min)
  .to(presupuesto)
  .to(seguimiento)
  .to(consolidado)
  .to(mantenimiento)
  .to(comprobar)
  .to(tocaPurga)
  .to(purgaEvolution)
  .add(nota);
