# Operación del backend y el panel (fases 3.2 a 3.7)

Contenedor `app`: Laravel 13 + Filament 5 sobre PHP 8.3/Apache ([ADR-013](adr/013-entorno-del-backend.md)).
Panel en `http://127.0.0.1:8090/`; la API interna (`/interno`, puerto 8080) solo es accesible desde la red de Docker.

## 1. Puesta en marcha (la haces tú, una sola vez)
Claude no puede leer ni escribir `.env`. Desde WSL, en la raíz del proyecto:

```sh
sh scripts/generar-secretos-app.sh      # agrega a .env lo que falte: APP_KEY, APP_DB_PASSWORD, BI_READER_PASSWORD, INTERNAL_API_TOKEN (no los muestra)
sh scripts/db-activar-usuarios.sh       # habilita el inicio de sesión de los roles app y bi_reader con esas contraseñas
sh scripts/app.sh composer install      # dependencias en el volumen app_vendor (si aún no están)
docker compose --env-file .env -f infra/docker/docker-compose.yml up -d --no-deps app
docker compose --env-file .env -f infra/docker/docker-compose.yml exec app php artisan migrate --force
docker compose --env-file .env -f infra/docker/docker-compose.yml exec app php artisan panel:crear-usuario
```

La migración SQL `004_panel_referencias.sql` (permiso `REFERENCES` sobre `iam.personas`) debe estar aplicada antes de
`php artisan migrate`; en la BD del proyecto ya lo está (2026-12-09).

La fase 3.6 agrega `006_plantillas_operaciones.sql` (plantillas por defecto de confirmación, corrección y cancelación;
idempotente, solo inserta lo que falta). Aplicada en la BD del proyecto el 2026-12-10 (con respaldo previo, ver
[base-datos-operacion.md](base-datos-operacion.md)).

La fase 3.7 agrega `007_llegadas_seguimiento.sql`: plantillas de llegada, acuse, recordatorio, alerta de demora y
cierre automático, variables del acuse y el disparador de versión que ignora las columnas de seguimiento. Aplicada
en la BD del proyecto el 2026-12-10, junto con la 006. Las fotos se guardan en el
volumen `media` (`MEDIA_ROOT`, tamaño máximo `MEDIA_MAX_MB`, 10 por defecto).

La fase 3.10 agrega `009_recuperacion_whatsapp.sql` (parámetros `automatizacion.recuperacion.activa`,
`recuperacion.ventana_min`, `recuperacion.margen_min`); aplicada en la BD del proyecto el 2026-12-10 (respaldo
`antes-009-20261210-121959.dump`). Evolution: [evolution-operacion.md](evolution-operacion.md).
La tarea de mantenimiento y presupuesto (ADR-021) agrega `010_mantenimiento_presupuesto.sql` (5 parámetros y retención mínima
de 62 días), **aplicada** el 2026-12-10 con el respaldo `antes-010-20261210-130353.dump`.
La confirmación de registros de la IA (ADR-022) agrega `011_confirmar_registro.sql` (tipo de conversación
`confirmar_registro`), **aplicada** el 2026-12-10 con el respaldo `antes-011-20261210-133614.dump`.
La retención de las fotos (ADR-023) agrega `012_retencion_fotos.sql` (columna `transporte.evidencias.archivo_purgado_en`
e índice), **pendiente de aplicar** con tu autorización: respaldo y
`RESPALDO_OK=1 sh scripts/db-aplicar-migracion.sh db/migrations/012_retencion_fotos.sql`.

La fase 3.8 agrega `008_monitor_reportes.sql`: índices del monitor, la vista `reporting.consolidado_diario` (también
para `bi_reader`) y la plantilla del consolidado diario. Solo aditiva; aplicada en la BD del proyecto el 2026-12-10
(respaldo previo `antes-008-20261210-113712.dump`). La pantalla Sistema consulta `N8N_HEALTH_URL` (por defecto
`http://n8n:5678/healthz`) y `EVOLUTION_HEALTH_URL` (por defecto `http://evolution:8080/`); no hace falta definirlas.

El contenedor monta el código en solo lectura; Apache escribe únicamente en `storage/` y `bootstrap/cache/`.
`scripts/app.sh` crea el volumen `automation-platform_app_vendor` antes que Compose, así que Compose avisará de que
el volumen ya existía: es esperado.

`panel:crear-usuario` pide el nombre, el correo y la contraseña de forma oculta (mínimo 12 caracteres). Si no hay
ningún administrador, ofrece el rol ADMIN. La creación queda auditada.

Agrega a `.env.example` (a mano; Claude no puede editarlo) las claves `APP_KEY=`, `INTERNAL_API_TOKEN=` y, si
quieres cambiar el puerto del panel, `APP_HOST_PORT=8090`.

## 2. Comandos de desarrollo
| Acción | Comando (WSL, raíz del proyecto) |
|---|---|
| Composer / artisan en un contenedor efímero | `sh scripts/app.sh composer ...` · `sh scripts/app.sh php artisan ...` |
| Pruebas automatizadas (PostgreSQL desechable) | `sh scripts/backend-pruebas.sh` |
| Prueba de humo de Apache (panel vs. API interna) | `sh scripts/app-humo.sh` |

Ninguno toca la BD del proyecto ni los contenedores en marcha.

## 3. Servicios del dominio (`backend/app/Dominio`)
| Servicio | Responsabilidad | Pruebas |
|---|---|---|
| `Permisos\EvaluadorPermisos` | Denegar explícito > permitir explícito > rol; alcance por fundo; persona activa y rol vigente | CA-K02 |
| `Parametros\ServicioParametros` | Resolución ruta → destino → fundo → global → defecto; validación de tipo, rango y alcance; auditoría | CA-K08 |
| `Plantillas\MotorPlantillas` / `ServicioPlantillas` | Mustache sin escape HTML; validación contra `notif.variables`; borrador → publicada → archivada; restaurar; vista previa (ejemplo o viaje visible); plantillas por rol; envío de prueba por la cola; permisos `panel.plantillas.*` | CA-K03, CA-K04, CA-T01–T08 |
| `Cola\ServicioCola` | Reserva con `FOR UPDATE SKIP LOCKED`; reintentos 30 s / 2 min / 10 min; incierto al vencer la reserva; allowlist; reintento y cancelación manual auditados (3.8) | CA-K05–K07, K09, M03 |
| `Auditoria\Auditor` | Registro en `core.audit_log` | todas |
| `Texto\Normalizador`, `Interpretacion\ParserSalida` | Parser determinista del formato estándar con errores leves (etiquetas con hasta 2 errores, `8.59`, `F9J 813`, emojis, totales) | `ParserSalidaTest`, CA-S01, S02, S07 |
| `Interpretacion\ValidadorInterpretacion` / `Evidencia` | Estructura del contrato C5 y verificación de evidencia de cada valor (RN-9.4) | CA-S08 |
| `Viajes\NormalizadorSalida` | Catálogo (fundo, destino, variedad por código o alias), placa, ventana de fecha y hora, herencia de variedad, faltantes y pregunta | CA-S06, S11 |
| `Viajes\ServicioRegistro` | RN-2 en una transacción: permiso, duplicado por contenido, vehículo y conductor, cierre del viaje abierto, código, seguimiento, historial, confirmación y difusión | CA-S01, S05, S09, S10 |
| `Notificaciones\ServicioNotificaciones` | Encolado al actor y difusión a suscriptores con permiso sobre el fundo, plantilla por rol, horario y `dedupe_key` | CA-S04, S09 |
| `IA\ServicioIA` / `RespuestasSimuladas` | PedidoIA (C4) con topes y presupuesto; en `mock`, respuesta de `prompts/<flujo>/mock/`; un resultado por pedido y un reintento | CA-S08 |
| `Entrada\ServicioEntrada` | Orquesta la entrada: idempotencia, remitente, duplicados, conversación, parser → IA → registro u operación; confirmación de registros de la IA (`confirmar_registro`, ADR-022) | CA-S01–S11, CA-N17, N19 |
| `Operaciones\ServicioOperaciones` | Ejecutor de correcciones y cancelaciones (RN-3): permiso por fundo, estado y ventana; plan concreto; confirmación; aplicación idempotente, todo o nada, conflicto por versión; historial por campo; notificaciones; rechazos auditados ([ADR-017](adr/017-ejecutor-de-operaciones.md)) | CA-N02–N16, N19 |
| `Operaciones\ResolutorViaje` | Referencia al viaje: código → placa → «ese viaje» (30 min) → único abierto | CA-N04, N05 |
| `Entrada\FlujoOperaciones` / `Interpretacion\ParserOperaciones` | Conversaciones `elegir_viaje`, `faltan_datos` y `confirmar_operaciones` sin IA; `CORREGIR …` / `CANCELAR …` | CA-N03, N09, N17 |
| `Llegadas\ServicioLlegadas` | Fotos de llegada (RN-5): validación por contenido, SHA-256, guardado fuera de lo público, asociación (1 viaje, elección, adicional, tardía, sin asignar), hora de envío y confiabilidad; regularización (RN-7); permiso para ver fotos ([ADR-018](adr/018-llegadas-y-seguimiento.md)) | CA-L01–L10 |
| `Llegadas\ServicioSeguimiento` | Tarea cada 5 min (RN-6): LLEGADA_PENDIENTE, recordatorios, alerta, cierre; parámetros por ruta → destino → fundo; candado y `SKIP LOCKED`; idempotente | CA-G01–G09 |
| `Reportes\ServicioConsolidado` | Consolidado diario (CA-M06): desde `consolidado.hora` (Lima), una vez por día (ejecución `ok` con la fecha, candado, `dedupe_key`), cifras de `reporting.consolidado_diario`, solo fundos con permiso por suscriptor ([ADR-019](adr/019-monitor-y-reportes.md)) | CA-M06 |
| `Reportes\ServicioMonitor` | Cifras de Inicio, consumo de IA del día y del mes frente a los topes, servicios (sondeo HTTP de 2 s), cola, tareas y errores recientes | CA-M04, M05 |
| `Personas\ServicioPersonas` | Alta y edición de personas con números, roles, permisos especiales y suscripciones en una transacción; RN-10 (sin autoasignación, solo se concede lo que se tiene, siempre un administrador activo); al desactivar cancela envíos pendientes y conversaciones; actividad | CA-P03–P06, P09, P11 |
| `Permisos\ServicioMatriz` | Matriz rol × permiso (requiere `panel.permisos` y `panel.roles.admin`; ADMIN inmutable) y permisos efectivos | CA-P07 |
| `Catalogos\ServicioCatalogos` | Fundos, destinos, rutas, variedades, vehículos y conductores: normalización, unicidad de código y alias, auditoría; sin borrado | CA-P02 |

### Pantallas del panel (fase 3.4)
| Pantalla | Ruta | Permiso |
|---|---|---|
| Personas | `/personas` | `panel.personas` |
| Roles y permisos | `/roles-y-permisos` | `panel.permisos` (editar: además `panel.roles.admin`) |
| Fundos, destinos, rutas, variedades, vehículos, conductores | `/fundos`, `/destinos`, `/rutas`, `/variedades`, `/vehiculos`, `/conductores` | `panel.catalogos` |
| Parámetros | `/parametros` | `panel.parametros` |
| Plantillas | `/plantillas` | cualquiera de `panel.plantillas.editar`, `.publicar`, `.prueba` (cada acción exige el suyo) |
| Inicio (fase 3.8) | `/` | tarjetas según el permiso de cada pantalla de detalle |
| Mensajería (fase 3.8) | `/mensajeria` | ver: `panel.cola` o `panel.monitor` global; reintentar o cancelar: `panel.cola` (auditado) |
| Mensajes recibidos (fase 3.8) | `/mensajes-recibidos` | `panel.monitor` global; sin teléfonos ni payload crudo |
| IA (fase 3.8) | `/ia` | `panel.ia` |
| Sistema (fase 3.8) | `/sistema` | `panel.monitor` global |
| Viajes y monitor (fases 3.6–3.8) | `/viajes`, `/viajes/{id}/corregir` | filtros, pestañas por estado y exportación CSV (auditada); lista: `viaje.ver`, `viaje.corregir`, `viaje.cancelar` o `viaje.regularizar` sobre el fundo; corregir datos y lotes: `viaje.corregir`; cancelar: `viaje.cancelar`; regularizar llegada: `viaje.regularizar`; pestaña de fotos: `evidencia.ver` |
| Fotos sin asignar (fase 3.7) | `/fotos-sin-asignar` | `evidencia.asignar` con alcance global; descartar con motivo (auditado) |
| Foto de evidencia (fase 3.7) | `/evidencias/{id}` | sesión del panel; `evidencia.ver` sobre el fundo del viaje (o `viaje.regularizar` para una foto candidata); cada consulta auditada |

El inicio de sesión bloquea una cuenta 15 minutos tras 5 intentos fallidos con su correo (además del límite por IP).
Ninguna pantalla borra: se desactiva ([ADR-015](adr/015-panel-de-administracion.md)).

## 4. API interna (n8n → backend)
Encabezado `Authorization: Bearer <INTERNAL_API_TOKEN>`; límite de 600 peticiones por minuto, contado después de
validar el token. En el puerto 8080 solo existe `/interno` (Apache y el middleware `SoloApiEnSitioInterno`).

| Método y ruta | Uso |
|---|---|
| `GET /interno/salud` | Estado, BD, modos y tamaño de la cola (503 si la BD no responde) |
| `POST /interno/salida/reclamar` | `{canal:"whatsapp", limite:1–50}` → mensajes reservados y modo vigente. No entrega mensajes a personas o números desactivados, ni (en `allowlist`) a quien no sea de prueba |
| `POST /interno/mensajes` | MensajeEntrante (C2) → AccionSiguiente (C3) con `motivo`. Idempotente por `(canal, instancia, provider_message_id)` |
| `POST /interno/ia/resultado` | Resultado de un PedidoIA (C4). Un solo resultado por `llamada_id` (`aceptado:false` si se repite; 404 si no existe) |
| `POST /interno/errores` | `{workflow, nodo?, mensaje, ejecucion_id}` desde `ap__error_handler` → `core.error_log` y una `sistema.alerta` por ejecución |
| `POST /interno/evidencias` | Multipart (C8): `inbound_message_id`, `mime`, `archivo`. 422 si el archivo no es una imagen válida o el mensaje no espera medio; idempotente por mensaje y por SHA-256 |
| `POST /interno/tareas/seguimiento` | `{ejecutada_en?}` (C10) → `{estado: ok\|omitida, resumen}`; usa el reloj del backend |
| `POST /interno/recuperacion/ventana` | `{}` (C11) → `{activa, ejecucion_id?, desde?, hasta?, motivo?}` en UTC según `recuperacion.*`; abre la corrida |
| `POST /interno/recuperacion/faltantes` | `{ejecucion_id, canal, instancia, ids[≤1000], truncado?}` (C11) → `{faltantes[≤200]}`: ids no recibidos o en `recibido` hace < 30 min; cierra la corrida |
| `POST /interno/tareas/consolidado` | `{ejecutada_en?}` (C10) → `{estado: ok\|omitida, motivo?, resumen?}`; envía el consolidado una vez al día desde la hora configurada |
| `POST /interno/tareas/presupuesto` | `{ejecutada_en?}` (C10) → alertas de gasto de la IA, apagado al tope mensual y reactivación del mes nuevo (RN-9.5, ADR-021) |
| `POST /interno/tareas/mantenimiento` | `{ejecutada_en?}` (C10) → conversaciones vencidas, mensajes atascados y, una vez al día, purgas de retención y `evolution.corte_epoch` (ADR-021) |
| `POST /interno/salida/{id}/resultado` | `{estado: enviado\|simulado\|error_transitorio\|error_permanente, intento, provider_message_id (obligatorio si enviado), error?}`. `intento` es el que devolvió `reclamar`; un resultado de otro intento se ignora (`aceptado:false`) |

Desde n8n la URL base es `http://app:8080/interno`. El contenedor monta `prompts/` y `schemas/` en solo lectura en
`/var/www/recursos` (prompt del sistema, schema y respuestas simuladas de la IA).
