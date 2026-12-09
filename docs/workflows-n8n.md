# Workflows de n8n (v2)

Estado: **propuesta para revisión**. Con el backend centralizado ([ADR-007](adr/007-backend-api-y-panel.md)), n8n
solo hace integraciones y programación. Ningún workflow contiene reglas de negocio, teléfonos ni IDs de negocio.

| Workflow | Disparador | Qué hace |
|---|---|---|
| `ap__wa_entrada` | Webhook `POST /webhook/wa/<WA_WEBHOOK_TOKEN>` | Filtra eventos (`messages.upsert`, no `fromMe`), normaliza a `MensajeEntrante`, llama a `/interno/mensajes` y ejecuta la `AccionSiguiente` (sub-workflows de IA o de medio). Responde 200 de inmediato |
| `ap__ia_interpretar` (sub) | Llamado por `ap__wa_entrada` | Con el `PedidoIA`: en `mock` devuelve el fixture; en `live` llama a `POST https://api.anthropic.com/v1/messages` (credencial de n8n). Entrega la respuesta a `/interno/ia/resultado`; si el backend pide reintento, repite una vez |
| `ap__medio_descargar` (sub) | Llamado por `ap__wa_entrada` | Pide la imagen a Evolution (`getBase64FromMediaMessage`) y la sube a `/interno/evidencias` |
| `ap__cola_despachar` | Cada 15 s | Reclama un lote, envía por `ap__canal_whatsapp` respetando intervalo y variación, informa cada resultado |
| `ap__canal_whatsapp` (sub) | Llamado por el despachador | `dry_run`: no llama a Evolution, devuelve `simulado`. `allowlist`/`live`: `POST /message/sendText`. Clasifica errores en transitorios o permanentes |
| `ap__tarea_programada` | Cada 5 min / cada hora / diario | Llama a `/interno/tareas/seguimiento` (5 min), `presupuesto` (1 h), `consolidado` (cada 15 min; el backend decide si es la hora), `mantenimiento` (03:00) |
| `ap__error_handler` | Error workflow de todos | Registra en `core.error_log` vía backend y genera `sistema.alerta` |
| `ap__reconciliar` | Cada hora y al arrancar | Pide a Evolution los mensajes recibidos desde el último procesado y reenvía los que falten a `/interno/mensajes` (RN-0.4) |
| `ap__salud` | Cada 5 min | Comprueba n8n, backend y estado de la instancia de Evolution; registra el resultado para el panel |

## Convenciones
- Fuente SDK en `workflows/**/<nombre>.sdk.js`; crear con `validate_workflow` → `create_workflow_from_code`; probar
  con `test_workflow` y pin data. Publicar o ejecutar requiere autorización.
- Credenciales de n8n: `Backend interno` (header `Authorization: Bearer`), `Anthropic` (header `x-api-key`),
  `Evolution` (header `apikey`). Nunca valores en los nodos.
- Zona horaria del workflow: America/Lima. Timeout por ejecución: 60 s (IA: 30 s por llamada).
- Los nodos Code se limitan a mapear campos; si una transformación crece, va al backend.
- Variables `WHATSAPP_MODE` y `AI_MODE` también en el entorno de n8n; se aplica la más restrictiva (RN-8.7).
- Los workflows con datos personales no guardan ejecuciones exitosas (`saveDataSuccessExecution: none`).
