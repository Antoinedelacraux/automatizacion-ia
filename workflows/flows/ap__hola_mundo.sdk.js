import { workflow, node, trigger, sticky, expr } from '@n8n/workflow-sdk';

const inicio = trigger({
  type: 'n8n-nodes-base.manualTrigger', version: 1,
  config: { name: 'Inicio manual', position: [240, 300] },
  output: [{}]
});

const saludo = node({
  type: 'n8n-nodes-base.set', version: 3.4,
  config: {
    name: 'Saludo',
    parameters: {
      mode: 'manual',
      assignments: {
        assignments: [
          { id: 'a1', name: 'mensaje', value: 'hola mundo', type: 'string' },
          { id: 'a2', name: 'origen', value: 'ap__hola_mundo', type: 'string' },
          { id: 'a3', name: 'ejecutado_en', value: expr('{{ $now.toISO() }}'), type: 'string' }
        ]
      },
      options: {}
    },
    position: [540, 300]
  },
  output: [{ mensaje: 'hola mundo', origen: 'ap__hola_mundo', ejecutado_en: '2026-12-09T09:00:00.000-05:00' }]
});

const nota = sticky('## Prueba de humo (Fase 2)\nWorkflow inactivo de prueba. Sin IA, sin WhatsApp, sin credenciales.', [inicio, saludo], { color: 4 });

export default workflow('ap-hola-mundo', 'ap__hola_mundo', {
  settings: { timezone: 'America/Lima', executionTimeout: 60 }
})
  .add(inicio)
  .to(saludo)
  .add(nota);
