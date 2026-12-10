# Workflows de n8n (v2)

Estado: **propuesta para revisión**. Con el backend centralizado ([ADR-007](adr/007-backend-api-y-panel.md)), n8n
solo hace integraciones y programación. Ningún workflow contiene reglas de negocio, teléfonos ni IDs de negocio.

| Workflow | Disparador | Qué hace |
|---|---|---|
| `ap__wa_entrada` | Webhook `POST /webhook/wa/entrada` con autenticación por header (credencial `Webhook Evolution`, [ADR-014](adr/014-entrada-y-ia-simulada.md)) | Filtra eventos (`messages.upsert`, no `fromMe`), normaliza a `MensajeEntrante`, llama a `/interno/mensajes` y ejecuta la `AccionSiguiente` (sub-workflows de IA o de medio). Responde 200 de inmediato |
| `ap__ia_interpretar` (sub) | Llamado por `ap__wa_entrada` | Con el `PedidoIA`: en `mock` devuelve el fixture; en `live` llama a `POST https://api.anthropic.com/v1/messages` (credencial de n8n). Entrega la respuesta a `/interno/ia/resultado`; si el backend pide reintento, repite una vez |
| `ap__medio_descargar` (sub) | Llamado por `ap__wa_entrada` | Pide la imagen a Evolution (`getBase64FromMediaMessage`) y la sube a `/interno/evidencias` |
| `ap__cola_despachar` | Cada 15 s | Reclama un lote, envía por `ap__canal_whatsapp` respetando intervalo y variación, informa cada resultado |
| `ap__canal_whatsapp` (sub) | Llamado por el despachador | `dry_run`: no llama a Evolution, devuelve `simulado`. `allowlist`/`live`: `POST /message/sendText`. Clasifica errores en transitorios o permanentes |
| `ap__wa_recuperar` | Cada 10 min | Pide la ventana al backend, lista las instancias conectadas de Evolution, busca los mensajes de la ventana (`findMessages`), pregunta cuáles faltan (`/interno/recuperacion/faltantes`) y reinyecta solo esos en `/webhook/wa/entrada` (CA-W05, [ADR-020](adr/020-evolution-api-real.md)) |
| `ap__tarea_programada` | Cada 5 min | Llama a `/interno/tareas/presupuesto`, `seguimiento`, `consolidado` y `mantenimiento` (el backend decide horas y una vez al día); con el corte que devuelve el mantenimiento, borra los mensajes viejos de la BD de Evolution (ADR-021) |
| `ap__error_handler` | Error workflow de todos | Registra en `core.error_log` vía backend y genera `sistema.alerta` |
| `ap__reconciliar` | Cada hora y al arrancar | Pide a Evolution los mensajes recibidos desde el último procesado y reenvía los que falten a `/interno/mensajes` (RN-0.4) |
| `ap__salud` | Cada 5 min | Comprueba n8n, backend y estado de la instancia de Evolution; registra el resultado para el panel |

## Estado de las fuentes (fases 3.3 y 3.7)
| Fuente | Nodos | Notas |
|---|---|---|
| [`flows/ap__wa_entrada.sdk.js`](../workflows/flows/ap__wa_entrada.sdk.js) | Webhook → Normalizar (Code) → `/interno/mensajes` (3 intentos) → Acción siguiente (switch) → `ap__ia_interpretar` o Preparar medio → `ap__medio_descargar` | `ninguna` no sigue por ninguna rama |
| [`flows/ap__medio_descargar.sdk.js`](../workflows/flows/ap__medio_descargar.sdk.js) | Disparador → Evolution `getBase64FromMediaMessage` → Preparar archivo (Code) → ¿Es imagen? → `/interno/evidencias` (multipart) | Credencial nueva `Evolution API` (header `apikey`); necesita Evolution (fase 5) |
| [`flows/ap__wa_recuperar.sdk.js`](../workflows/flows/ap__wa_recuperar.sdk.js) | Cada 10 min → ventana → `fetchInstances` → `findMessages` → faltantes → reinyección de a uno (fase 3.10) | Credenciales `Backend interno`, `Evolution API`, `Webhook Evolution` |
| [`flows/ap__tarea_programada.sdk.js`](../workflows/flows/ap__tarea_programada.sdk.js) | Cada 5 min → presupuesto → seguimiento → consolidado → mantenimiento → (una vez al día) purga de `evolution_api."Message"` (ADR-019, ADR-021) | Credenciales «Backend interno» y «Evolution BD» (Postgres) |
| [`flows/ap__ia_interpretar.sdk.js`](../workflows/flows/ap__ia_interpretar.sdk.js) | Disparador → Simular → `/interno/ia/resultado` → ¿reintento? → Simular → resultado | Solo `mock`: sin nodo ni credencial de Anthropic (fase 3.9) |
| [`flows/ap__cola_despachar.sdk.js`](../workflows/flows/ap__cola_despachar.sdk.js) | Cada 15 s → reclamar → Simular envíos → resultado `simulado` | Solo `dry_run`: sin nodo de Evolution (fases 3.8 y 3.10) |
| [`core/ap__error_handler.sdk.js`](../workflows/core/ap__error_handler.sdk.js) | Error Trigger → Mapear → `/interno/errores` | Asignar como «Error workflow» de cada `ap__` |

La lógica de los nodos Code se prueba sin n8n: `node --test tests/workflows/` (fixtures ficticios de Evolution en
`tests/fixtures/evolution/`, más la revisión CA-S12). La creación en n8n (`validate_workflow` →
`create_workflow_from_code`, inactivos) queda pendiente de que existan las credenciales en n8n (las 6 fuentes pasan `validate_workflow`, 2026-12-10); al
crearlos se elige `ap__ia_interpretar` en «Interpretar» y `ap__medio_descargar` en «Descargar medio», y se asigna el
error workflow.

## Convenciones
- Fuente SDK en `workflows/**/<nombre>.sdk.js`; crear con `validate_workflow` → `create_workflow_from_code`; probar
  con `test_workflow` y pin data. Publicar o ejecutar requiere autorización.
- Credenciales de n8n: `Backend interno` (header `Authorization: Bearer`), `Anthropic` (header `x-api-key`),
  `Evolution` (header `apikey`). Nunca valores en los nodos.
- Zona horaria del workflow: America/Lima. Timeout por ejecución: 60 s (IA: 30 s por llamada).
- Los nodos Code se limitan a mapear campos; si una transformación crece, va al backend.
- Variables `WHATSAPP_MODE` y `AI_MODE` también en el entorno de n8n; se aplica la más restrictiva (RN-8.7).
- Los workflows con datos personales no guardan ejecuciones exitosas (`saveDataSuccessExecution: none`).
