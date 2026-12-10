import { workflow, node, trigger, sticky, expr, newCredential } from '@n8n/workflow-sdk';

// Tareas programadas (fase 3.7: seguimiento; fase 3.8: consolidado). Cada 5 min avisa al backend, que decide qué
// viajes pasan a LLEGADA_PENDIENTE, a quién recordar, cuándo alertar y qué cerrar (RN-6, C10), y si ya es la hora del
// consolidado diario y aún no se envió hoy (CA-M06). Sin reglas aquí, sin IA (CA-G09) y sin ejecuciones esperando:
// si una corrida falla, la siguiente retoma (las acciones son idempotentes, CA-G05). Un fallo del seguimiento corta la
// ejecución (queda guardada como error y el consolidado se intenta en la siguiente); 80 s + 80 s < 180 s de límite. Presupuesto y mantenimiento se
// agregan en sus fases.

const cada5min = trigger({
  type: 'n8n-nodes-base.scheduleTrigger', version: 1.2,
  config: {
    name: 'Cada 5 min',
    parameters: { rule: { interval: [{ field: 'minutes', minutesInterval: 5 }] } },
    position: [240, 300],
  },
  output: [{ timestamp: '2026-11-28T11:05:00-05:00' }],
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
      options: { timeout: 80000 },
    },
    credentials: { httpHeaderAuth: newCredential('Backend interno') },
    position: [480, 300],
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
      options: { timeout: 80000 },
    },
    credentials: { httpHeaderAuth: newCredential('Backend interno') },
    executeOnce: true,
    position: [720, 300],
  },
  output: [{ estado: 'omitida', motivo: 'antes_de_la_hora' }],
});

const nota = sticky('## ap__tarea_programada (fases 3.7 y 3.8)\nCada 5 min → /interno/tareas/seguimiento y '
  + '/interno/tareas/consolidado. El backend usa su reloj, un candado y la hora configurada: dos corridas a la vez no '
  + 'se pisan y el consolidado sale una vez al día. Credencial: «Backend interno» (Bearer).', [cada5min, seguimiento, consolidado], { color: 4 });

export default workflow('ap-tarea-programada', 'ap__tarea_programada', {
  settings: { timezone: 'America/Lima', executionTimeout: 180, saveDataSuccessExecution: 'none', saveDataErrorExecution: 'all', saveManualExecutions: false },
})
  .add(cada5min)
  .to(seguimiento)
  .to(consolidado)
  .add(nota);
