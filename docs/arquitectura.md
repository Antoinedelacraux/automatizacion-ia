# Arquitectura general (v2)

Estado: **propuesta para revisión** (2026-12-09). Reemplaza la arquitectura genérica de la Fase 1 y la propuesta v1
de la Fase 3. Decisiones detalladas en [adr/](adr/).

## 1. Vista general
```
 WhatsApp ◄──► Evolution API ──webhook (red interna)──► n8n ─────────HTTP + token──────────► Backend API (app)
 (registrador,                                          │  integraciones y tareas            │  reglas de negocio,
  conductor,                                            │  programadas, sin reglas           │  parser, plantillas,
  destinatarios)                                        ├──► Claude API (solo si hace falta) │  panel web (Filament)
                                                        │                                    │
                                                        └───────── nada directo a la BD ─────┤
                                                                                             ▼
 Navegador (panel, responsive) ──HTTPS/LAN──► app ──────────────────────────────────► PostgreSQL 16
                                                                                     (fuente oficial: dominio,
 Power BI ──── usuario bi_reader ──────────────────────────────────────────────────►  auditoría, cola, config)
```

## 2. Responsabilidades
| Capa | Responsable | Hace | No hace |
|---|---|---|---|
| Interpretación de intenciones | **Parser determinista** (backend) y, si no basta, **Claude** | Convierte el texto en un plan de operaciones JSON | Decidir, escribir en la BD, generar SQL |
| Autorizaciones | **Backend + BD** | Identidad, permisos por rol/persona/fundo | — |
| Reglas de negocio y cálculos | **Backend** (servicios de dominio) + **integridad en PostgreSQL** (restricciones, versión, disparadores de totales) | Validar, resolver el viaje, aplicar operaciones, recalcular, auditar | — |
| Almacenamiento | **PostgreSQL** | Fuente oficial de todo el estado | — |
| Plantillas | **Motor determinista** (Mustache) en el backend | Generar cada mensaje desde la plantilla publicada | Llamar a la IA |
| Automatizaciones | **n8n** | Webhooks, llamadas a Claude y a Evolution, tareas programadas, reintentos de integración | Reglas de negocio, teléfonos o IDs fijos |
| Mensajería | **Evolution API** | Recibir y enviar WhatsApp, descargar medios | — |
| Configuración y monitoreo | **Panel web** | Usuarios, permisos, suscripciones, plantillas, parámetros, monitor | — |

Principio de diseño: **n8n mueve datos entre sistemas externos; el backend decide.** Así el panel y WhatsApp usan
exactamente las mismas reglas ([ADR-007](adr/007-backend-api-y-panel.md)).

## 3. Despliegue (Docker Compose `automation-platform`, en WSL2)
| Servicio | Imagen | Puerto host | Nota |
|---|---|---|---|
| `postgres` | postgres:16.16-alpine (existente) | 127.0.0.1:5433 | BD `automation` (esquemas del dominio + `n8n` + `panel`) y BD `evolution` aparte |
| `n8n` | n8n 3.5.5 (existente) | 127.0.0.1:5678 | Solo integraciones; credenciales de Anthropic, Evolution y API interna |
| `app` (nuevo) | PHP 8.3 + Laravel + Filament, con `pdo_pgsql` | 127.0.0.1:8090 | Backend API + panel; sin cola propia, n8n programa las tareas |
| `evolution` (fase 3.10, perfil `whatsapp`) | `evoapicloud/evolution-api:v2.3.8` fijada por digest (ADR-020) | Sin puerto público; 127.0.0.1:8081 solo para administración | Webhook hacia `http://n8n:5678/webhook/...` por la red interna |
| Volúmenes | `pg_data`, `n8n_data`, `evolution_instances`, **`media`** (fotos) | — | `media` montado solo en `app` |

Redis: no se usa en esta versión ([ADR-004](adr/004-cola-outbox-postgres.md)).

## 4. Flujos principales
**A. Registro de salida**
1. Evolution → n8n `ap__wa_entrada`: valida el token del webhook y reenvía el evento a `POST /interno/mensajes`.
2. Backend: dedupe → identifica al remitente → permisos → parser.
3. Si el parser entiende el mensaje: valida, registra el viaje y encola la confirmación y las notificaciones en la
   misma transacción. Si no: responde a n8n `accion = interpretar_ia` con el pedido para la IA.
4. n8n `ap__ia_interpretar`: presupuesto, caché y tope por persona ya resueltos por el backend; llama a Claude (o al
   mock) y entrega la respuesta cruda a `POST /interno/ia/resultado` (un solo resultado por pedido).
5. Backend: valida el schema y la evidencia, y continúa como en el paso 3 (o pregunta lo que falte).

**B. Operación en lenguaje natural** (corrección, cancelación)
Igual que A hasta el plan de operaciones. Luego: resolver el viaje → validar cada operación → si vino de la IA o es
destructiva, pedir confirmación (conversación corta) → aplicar en una transacción con historial por campo →
recalcular totales → encolar una notificación de corrección por suscriptor.

**C. Llegada con foto**
n8n recibe la imagen → `POST /interno/mensajes` → backend responde `accion = descargar_medio` → n8n pide el archivo
a Evolution y lo sube a `POST /interno/evidencias` → backend guarda el archivo, resuelve el viaje del conductor y
registra la llegada (o pregunta, o deja la evidencia para asignación manual).

**D. Seguimiento programado**
n8n `ap__tarea_programada` cada 5 min → `POST /interno/tareas/seguimiento`. El backend calcula, con los parámetros de
la ruta, qué viajes pasan a `LLEGADA_PENDIENTE`, a quién recordar, a quién alertar y qué cerrar; todo idempotente.

**E. Cola de salida**
n8n `ap__cola_despachar` cada 15 s → `POST /interno/salida/reclamar` (lote con `FOR UPDATE SKIP LOCKED`) → envía por
Evolution (o simula en `dry_run`) respetando el intervalo configurado → `POST /interno/salida/{id}/resultado`.

**F. Panel**
Las pantallas llaman a los mismos servicios de dominio que la API interna; las correcciones del panel generan el
mismo historial y las mismas notificaciones, con canal `panel`.

## 5. API interna (consumida por n8n)
| Método y ruta | Uso |
|---|---|
| `POST /interno/mensajes` | Entrada normalizada de WhatsApp; devuelve la siguiente acción |
| `POST /interno/ia/resultado` | Respuesta cruda de la IA para validar y continuar |
| `POST /interno/evidencias` | Subida de una foto descargada de Evolution |
| `POST /interno/salida/reclamar` · `POST /interno/salida/{id}/resultado` | Cola de salida |
| `POST /interno/tareas/{seguimiento,consolidado,presupuesto,mantenimiento}` | Tareas programadas idempotentes |
| `GET /interno/salud` | Estado para el monitor y para n8n |
Autenticación por token de servicio (credencial de n8n), solo en la red interna de Docker. Contratos en
[contratos-json.md](contratos-json.md).

## 6. Seguridad
- Sin puertos públicos; el panel queda en `127.0.0.1` hasta decidir su exposición (D-10).
- El webhook de Evolution lleva un token en el header `X-Webhook-Token` (ADR-020); la API interna exige un token de servicio distinto.
- Usuarios de BD separados: `app` (dominio), `n8n` (solo su esquema), `bi_reader` (solo `reporting`), `evolution`.
- Fotos fuera de la carpeta pública, servidas por el backend con permiso y enlaces temporales.
- Panel: sesión con CSRF, contraseñas robustas, bloqueo por intentos, 2FA para administradores (D), auditoría;
  nadie se asigna roles ni permisos a sí mismo (RN-10).
- **Doble barrera de modos**: n8n tiene sus propias variables `WHATSAPP_MODE` y `AI_MODE` y siempre aplica la más
  restrictiva entre la suya y la que indica el backend.
- **Ejecuciones de n8n sin datos personales**: los workflows con teléfonos, textos, fotos o respuestas de la IA
  (`ap__wa_entrada`, `ap__medio_descargar`, `ap__cola_despachar`, `ap__ia_interpretar`) no guardan ejecuciones exitosas;
  las fallidas se purgan a los 14 días.
- n8n usará un usuario de BD propio, limitado a su esquema `n8n` (hoy usa el usuario principal; se cambia en la fase
  3.1 con autorización).

## 7. Escalabilidad y extensibilidad
| Necesidad | Cómo se resuelve |
|---|---|
| Fundo, destino, ruta, variedad nuevos | Filas en catálogos desde el panel |
| Nuevo tipo de notificación | Fila en `notif.tipos` + variables + plantilla + punto de disparo en el backend |
| Nueva intención | Entrada en el catálogo de intenciones, operación en el backend, nueva versión del prompt y del schema |
| Nuevo canal (Telegram) | Identidades por canal + un adaptador de envío en n8n |
| Más volumen | Índices por estado y fecha; la cola admite varios despachadores; Redis solo si se superan ~10 000 mensajes/día |

## 8. Variables de entorno nuevas
`APP_KEY`, `APP_URL`, `INTERNAL_API_TOKEN`, `WA_WEBHOOK_TOKEN`, `EVOLUTION_API_KEY`, `EVOLUTION_INSTANCE`,
`AI_MODE` (mock|live), `WHATSAPP_MODE` (dry_run|allowlist|live), `MEDIA_MAX_MB`, `APP_DB_PASSWORD` y
`BI_READER_PASSWORD` (roles `app` y `bi_reader`, fase 3.1) y, cuando se autorice, `N8N_DB_PASSWORD`. Todas en
`.env`; nunca en el código.

## 9. Decisiones
[ADR-002](adr/002-procesamiento-hibrido.md) híbrido · [ADR-003](adr/003-modelo-ia-haiku.md) Haiku ·
[ADR-004](adr/004-cola-outbox-postgres.md) cola en PostgreSQL · [ADR-005](adr/005-identidad-multicanal-y-permisos.md)
identidad y permisos · [ADR-007](adr/007-backend-api-y-panel.md) backend y panel ·
[ADR-008](adr/008-evidencias-fotograficas.md) fotos · [ADR-009](adr/009-motor-de-plantillas.md) plantillas ·
[ADR-010](adr/010-plan-de-operaciones-ia.md) plan de operaciones · [ADR-011](adr/011-estados-y-seguimiento.md)
estados y seguimiento · [ADR-012](adr/012-parametros-con-alcance.md) parámetros.
