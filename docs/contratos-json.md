# Contratos JSON (v2)

Estado: **propuesta para revisión**. Schemas en [schemas/camiones/](../schemas/camiones/); se validan en cada
frontera. Datos de ejemplo **ficticios**.

| # | Contrato | Frontera | Schema |
|---|---|---|---|
| C1 | Webhook de Evolution (`messages.upsert`, subconjunto) | Evolution → n8n | Documentado aquí |
| C2 | `MensajeEntrante` | n8n → `POST /interno/mensajes` | [mensaje_entrante.schema.json](../schemas/camiones/mensaje_entrante.schema.json) |
| C3 | `AccionSiguiente` | Backend → n8n | §C3 |
| C4 | `PedidoIA` / respuesta cruda | Backend → n8n → Claude → backend | §C4 |
| C5 | `Interpretacion` | Parser o IA → backend | [ia_interpretacion.schema.json](../schemas/camiones/ia_interpretacion.schema.json) |
| C6 | `RegistroViaje` | Interpretación normalizada → servicio de registro | [registro_viaje.schema.json](../schemas/camiones/registro_viaje.schema.json) |
| C7 | `ResultadoOperacion` | Servicio de dominio → respuesta / panel | §C7 |
| C8 | `Evidencia` | n8n → `POST /interno/evidencias` | §C8 |
| C9 | Cola de salida | `reclamar` / `resultado` | §C9 |
| C10 | Tarea programada | n8n → `POST /interno/tareas/{tarea}` | §C10 |

## C1. Webhook de Evolution (campos usados)
```json
{ "event": "messages.upsert", "instance": "bot-camiones",
  "data": { "key": { "remoteJid": "51900000001@s.whatsapp.net", "fromMe": false, "id": "3EB0A1B2C3D4E5F6" },
            "pushName": "Registrador Prueba", "messageType": "conversation",
            "message": { "conversation": "FUNDO PROCOM\nDESTINO SAFCO\n..." },
            "messageTimestamp": 1795874340 } }
```
Texto: `message.conversation` o `message.extendedTextMessage.text`; imagen: `messageType = imageMessage` con
`message.imageMessage.caption` y `mimetype`. Se ignoran `fromMe`, grupos (`@g.us`), `status@broadcast` y otros
eventos. LID (`@lid`): se toma el identificador alterno si el payload lo trae; se verificará con un payload real.

## C2. MensajeEntrante
```json
{ "canal": "whatsapp", "instancia": "bot-camiones", "provider_message_id": "3EB0A1B2C3D4E5F6",
  "remitente": { "tipo": "phone", "id": "51900000001", "alt_id": null },
  "tipo": "texto", "texto": "Cambia la placa B67-908 por B67-910, coloca 350 jabas en el lote H5 y cambia la hora de salida a las 09:15",
  "media": null, "enviado_en": "2026-11-28T09:30:00-05:00", "payload_crudo": { "…": "…" } }
```

## C3. AccionSiguiente (respuesta de `POST /interno/mensajes`)
```json
{ "inbound_message_id": 1201, "accion": "interpretar_ia", "motivo": null,
  "pedido_ia": { "…": "ver C4" }, "medio": null }
```
`accion` ∈ `ninguna` (ignorado, duplicado, no autorizado, o todo ya resuelto y encolado) · `interpretar_ia` ·
`descargar_medio` (con `medio: {provider_message_id}`; solo para fotos de un conductor, fase 3.7). `motivo` explica el resultado para el registro de n8n
(`registrado`, `duplicado`, `no_autorizado`, `ignorado`, `pregunta`, `rechazada`, `irrelevante`, `desconocida`,
`reintento`, …); n8n solo decide por `accion`. Las respuestas al usuario **nunca** viajan aquí: el backend
las encola y las envía el despachador.

## C4. PedidoIA y respuesta cruda
```json
{ "llamada_id": 77, "modo": "mock", "modelo": "claude-haiku-5-5", "prompt_version": "camiones/interpretar/v2",
  "schema_version": "v2", "max_tokens": 1000,
  "system": "…prompt estable…", "schema": { "…": "ia_interpretacion v2" },
  "user": "<ahora>2026-11-28 09:30</ahora><mensaje>Cambia la placa …</mensaje>",
  "fixture": "correccion_multiple_01", "respuesta_mock": "{\"intencion\":\"correccion_viaje\", …}" }
```
`fixture` y `respuesta_mock` solo vienen en `mock` (de `prompts/<flujo>/mock/`, [ADR-014](adr/014-entrada-y-ia-simulada.md)).
n8n llama a la API (o devuelve `respuesta_mock` en `mock`) y entrega a `POST /interno/ia/resultado`:
`{ "llamada_id": 77, "ok": true, "contenido": "<json devuelto>", "usage": { "input_tokens": 2241, "output_tokens": 388,
"cache_read_input_tokens": 0, "cache_creation_input_tokens": 0 }, "latencia_ms": 1830, "error": null }`.
El backend responde con otra `AccionSiguiente` (normalmente `ninguna`, o `interpretar_ia` para el único reintento,
con un `llamada_id` nuevo). Un `llamada_id` acepta **un solo** resultado. n8n usa el modo más restrictivo entre su
`AI_MODE` y el `modo` recibido: si cualquiera es `mock`, no llama a la API.

## C5. Interpretacion (mensaje con 3 ediciones)
```json
{ "intencion": "correccion_viaje",
  "referencia_viaje": { "tipo": "placa", "valor": "B67-908" },
  "salida": null,
  "operaciones": [
    { "op": "fijar_campo", "campo": "placa", "lote": null, "valor_anterior": "B67-908", "valor_nuevo": "B67-910",
      "delta": null, "lote_nuevo": null, "motivo": null },
    { "op": "fijar_campo_lote", "campo": "jabas", "lote": "H5", "valor_anterior": null, "valor_nuevo": "350",
      "delta": null, "lote_nuevo": null, "motivo": null },
    { "op": "fijar_campo", "campo": "hora_salida", "lote": null, "valor_anterior": null, "valor_nuevo": "09:15",
      "delta": null, "lote_nuevo": null, "motivo": null } ],
  "faltantes": [], "ambiguedades": [] }
```
Registro de salida: `intencion = registro_salida`, `salida` con los campos del mensaje y `lotes[]` (la variedad
heredada queda `null`; la herencia la aplica el backend).

## C6. RegistroViaje (normalizado)
```json
{ "fundo": "PROCOM", "destino": "SAFCO", "conductor": "Jaime Lionel Ruiz Qqueso", "licencia": "F43099008",
  "marca": "JAC", "placa": "F9J813", "placa_display": "F9J-813", "fecha_salida": "2026-11-28T08:59:00-05:00",
  "ganchos": 0, "cobertores": 10,
  "lotes": [ { "orden": 1, "lote": "H5", "variedad": "AUTUMN CRISP", "jabas": 400, "parihuelas": 8 },
             { "orden": 2, "lote": "H8", "variedad": "AUTUMN CRISP", "jabas": 100, "parihuelas": 2 } ],
  "interpretado_por": "parser" }
```

## C7. ResultadoOperacion
```json
{ "resultado": "esperando_confirmacion",
  "operacion_id": "0b9f…", "viaje": { "id": "6f1c…", "codigo": "PRC-261128-007", "version": 3 },
  "cambios": [ { "accion": "EDITAR_CAMPO", "lote": null, "campo": "placa", "antes": "B67-908", "despues": "B67-910" },
               { "accion": "EDITAR_LOTE", "lote": "H5", "campo": "jabas", "antes": "400", "despues": "350" },
               { "accion": "EDITAR_CAMPO", "lote": null, "campo": "hora_salida", "antes": "08:59", "despues": "09:15" } ],
  "totales": { "jabas": 450, "parihuelas": 10 }, "errores": [], "mensajes_encolados": 1 }
```
`resultado` ∈ `registrado | duplicado | aplicada | esperando_confirmacion | pregunta | conflicto | rechazada`
(los de operaciones coinciden con `transporte.operaciones.estado`; `registrado`, `duplicado` y `pregunta` son solo
respuestas).

**OperacionPlan** (lo que se guarda en `transporte.operaciones.plan`): la lista de operaciones ya validadas, cada una
con `op`, `ambito` (viaje/lote), `lote_id`, `campo`, `antes` y `despues` (valores normalizados), más `version_base`.
Las intenciones exclusivas del panel o del sistema (`regularizar_llegada`, `cierre_automatico`) usan el mismo
formato pero no pasan por la IA ni figuran en `ia.intenciones`.
`errores` usa códigos estables: `SIN_PERMISO`, `VIAJE_NO_ENCONTRADO`, `VIAJE_AMBIGUO`, `LOTE_NO_ENCONTRADO`,
`LOTE_AMBIGUO`, `VALOR_INVALIDO`, `VALOR_ANTERIOR_NO_COINCIDE`, `CANTIDAD_NEGATIVA`, `SIN_LOTES`, `FUERA_DE_VENTANA`,
`ESTADO_NO_PERMITE`, `SIN_EVIDENCIA`, `CATALOGO_DESCONOCIDO`, `PRESUPUESTO_IA_AGOTADO`. Cada código tiene una plantilla
de respuesta.

## C8. Evidencia (multipart `POST /interno/evidencias`)
Campos: `inbound_message_id`, `mime`, `archivo` (binario). Respuesta:
```json
{ "evidencia_id": "a3e1…", "estado": "asociada", "viaje": { "codigo": "PRC-261128-007" },
  "llegada_en": "2026-11-28T10:42:11-05:00", "tiempo_traslado_min": 103, "mensajes_encolados": 4 }
```
`estado` ∈ `asociada | pendiente_eleccion | tardia | sin_asignar` (estados guardados) o `duplicada | rechazada`
(respuestas sin guardar la evidencia; una evidencia descartada después en el panel queda `descartada`).

## C9. Cola de salida
`POST /interno/salida/reclamar` `{ "canal": "whatsapp", "limite": 10 }` (ambos opcionales; `limite` 1–50, por defecto
`cola.lote`) →
```json
{ "intervalo_ms": 4000, "jitter_ms": 2000, "modo": "dry_run",
  "mensajes": [ { "id": 88, "canal": "whatsapp", "destino": "51900000003", "es_prueba": true,
                  "cuerpo": "🚛 SALIDA DE CAMIÓN\n…", "intento": 1, "bloqueado_hasta": "2026-11-28T09:01:00-05:00" } ] }
```
`POST /interno/salida/88/resultado` `{ "estado": "enviado" | "simulado" | "error_transitorio" | "error_permanente",
"intento": 1, "provider_message_id": "…", "error": null }`. `intento` es obligatorio y debe ser el que devolvió
`reclamar`: un resultado de otro intento se ignora (`{"aceptado": false}`). `provider_message_id` es obligatorio con
`enviado`. El backend calcula el siguiente intento. n8n aplica el modo más
restrictivo entre su `WHATSAPP_MODE` y el recibido, y en `allowlist` no envía mensajes con `es_prueba = false`.
Solo se reclaman mensajes `pendiente`/`reintentar` con `programado_para <= now()` e `intentos < max_intentos`; un
`enviando` vencido pasa a `incierto` y nunca se reclama de nuevo. Los mensajes a personas o números desactivados se
cancelan y nunca se entregan a n8n; en `allowlist`, tampoco los que no son de prueba (el backend lo aplica también
en la reserva).

## C10. Tarea programada
`POST /interno/tareas/seguimiento` `{ "ejecutada_en": "2026-11-28T11:05:00-05:00" }` →
`{ "estado": "ok", "resumen": { "a_pendiente": 2, "recordatorios": 3, "alertas": 1, "cierres": 0 } }`.
Si la automatización está desactivada: `{ "estado": "omitida" }`.

`POST /interno/tareas/consolidado` (fase 3.8, ADR-019) `{ "ejecutada_en": "…" }` →
`{ "estado": "ok", "resumen": { "fecha": "2026-11-28", "destinatarios": 2, "mensajes": 2 } }` o
`{ "estado": "omitida", "motivo": "automatizacion_desactivada" | "antes_de_la_hora" | "ya_enviado" | "otra_ejecucion_en_curso" }`.

`POST /interno/tareas/presupuesto` (ADR-021) `{ "ejecutada_en": "…" }` → `{ "estado": "ok", "resumen": { "mes": "2026-11",
"gasto_mes_usd": 16.0, "gasto_dia_usd": 0.4, "pct_mes": 80.0, "alertas": ["mes:50", "mes:80"], "apagada": null,
"reactivada": false } }` (`alertas`: las encoladas en esta corrida; `apagada`: el mes, si la apagó ahora) o
`{ "estado": "omitida", "motivo": "otra_ejecucion_en_curso" }`.

`POST /interno/tareas/mantenimiento` (ADR-021) `{ "ejecutada_en": "…" }` → `{ "estado": "ok", "resumen": {
"conversaciones_vencidas": 1, "atascados": 0 } }`; en la primera corrida del día desde `mantenimiento.hora` el resumen
suma `fecha_purga`, `payload_crudo`, `cola`, `ia_llamadas`, `errores`, `ejecuciones`, `fotos` (filas purgadas; `fotos`: ADR-023) y la respuesta
agrega `"evolution": { "corte": "2026-11-21T08:00:00Z", "corte_epoch": 1795248000 }` para que n8n purgue la BD de
Evolution. `{ "estado": "omitida", "motivo": "automatizacion_desactivada" | "otra_ejecucion_en_curso" }`.

## C11. Recuperación de mensajes perdidos (fase 3.10, ADR-020)
`POST /interno/recuperacion/ventana` `{}` → `{ "activa": true, "ejecucion_id": 41, "desde": "2026-12-10T11:30:00Z",
"hasta": "2026-12-10T14:25:00Z" }` (UTC; `hasta` deja fuera los últimos `recuperacion.margen_min`; abre la corrida) o
`{ "activa": false, "motivo": "automatizacion_desactivada" | "ventana_invalida" }`.

`POST /interno/recuperacion/faltantes` `{ "ejecucion_id": 41, "canal": "whatsapp", "instancia": "bot-prueba",
"ids": ["3EB0…"], "truncado": false }` (`ids` del más antiguo al más nuevo, ≤ 1000, cada uno ≤ 200 caracteres;
`truncado` = Evolution tenía más mensajes que los leídos) → `{ "faltantes": ["3EB0…"] }` (≤ 200): los que el backend
no tiene o quedaron en `recibido` hace menos de 30 min. 404 si la corrida no existe. Cierra la corrida sumando
`{instancias, revisados, faltantes, truncado}`.

Los faltantes se reinyectan en `POST /webhook/wa/entrada` como `{ "event": "messages.upsert", "instance": …,
"data": <registro de findMessages>, "recuperado": true }` (mismo C1 que el webhook de Evolution). El normalizador
agrega `"recuperado": true` al MensajeEntrante (C2, opcional): un texto recuperado cuando la persona ya escribió
después queda `ignorado` («recuperado_desfasado») para revisión.
