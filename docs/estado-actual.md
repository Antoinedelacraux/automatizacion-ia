# Estado actual del desarrollo

Actualizado: **2026-12-10**. Mantener este archivo al cerrar cada fase o sesión.

## Fase vigente
**3.10 — Evolution API real: implementada (2026-12-10); falta tu puesta en marcha y la verificación con el número.**
Después de la 3.10: tareas de mantenimiento y de presupuesto de la IA (ADR-021) implementadas el 2026-12-10; la
migración 010 se aplicó el mismo día con respaldo. Luego, confirmación de los registros de salida interpretados por la
IA (ADR-022), con la migración 011 aplicada el mismo día con respaldo. Después, retención de las fotos de llegada
(ADR-023); la migración 012 queda pendiente de aplicar con tu autorización.
La 3.8 (monitor y reportes) quedó en el commit 30281dc (migración 008 aplicada), la 3.7 (llegadas y seguimiento) en el commit
c581ed9, la 3.6 (operaciones) en 57bd64e, la 3.5
(plantillas) en c299919 y la 3.4 (administración) en 16b23c3. La 3.3 (registro de salida simulado) está
implementada y sigue pendiente de crear sus 4 workflows en n8n (no había MCP de n8n conectado). 3.0, 3.1 y 3.2 se
completaron el mismo día.

Panel (3.4, [ADR-015](adr/015-panel-de-administracion.md)): personas con números, roles por fundo, permisos
especiales, notificaciones, permisos efectivos y actividad en una sola pantalla; matriz rol × permiso; catálogos
(fundos, destinos, rutas, variedades, vehículos, conductores) y parámetros con valores por fundo, destino o ruta.
Plantillas (3.5, [ADR-016](adr/016-editor-de-plantillas.md)): editor con vista previa en vivo (datos de ejemplo o
de un viaje real visible para el usuario), validación al escribir, variables y emojis que se insertan con un clic,
versiones con autor, fecha y nota, publicar y restaurar, plantillas por rol y envío de prueba por la cola (solo a
personas de prueba y con datos de ejemplo; en `dry_run` queda simulado). Sin IA. Revisión `qa-seguridad`: 1 medio y
7 bajos, todos corregidos (prueba sin datos de terceros, idempotente y dentro del límite de WhatsApp; carrera al
crear plantilla por rol; sin versiones duplicadas; pruebas de permisos y de CA-P02 desde la página).

Operaciones (3.6, [ADR-017](adr/017-ejecutor-de-operaciones.md)): correcciones y cancelaciones por WhatsApp en
lenguaje natural (IA simulada) o con `CORREGIR …` / `CANCELAR …` (sin IA). Un solo ejecutor para WhatsApp y el panel:
referencia al viaje (código → placa → «ese viaje» → único abierto), preguntas y opciones sin IA, confirmación «SÍ/NO»
(siempre para ajustes de cantidad, cancelaciones y valores anteriores que no coinciden), aplicación idempotente y todo
o nada con conflicto por versión, historial por campo, una notificación por suscriptor y rechazos auditados. Panel:
pantalla Viajes con corrección de datos y lotes, cancelación e historial (sin ventana de 48 h). Prompt v2 y 19 casos
simulados (14 ejemplos de los requerimientos y 5 adicionales, entre ellos dos inyecciones). Revisión `qa-seguridad`: 3 altos, 6 medios y 5 bajos, corregidos (una orden nueva o un texto
que no responde ya no queda atrapado como respuesta; valores libres respondidos siempre se confirman; todo cambio sube
la versión del viaje; corregir la salida no reinicia la ventana de 48 h; solo se ofrecen viajes de fundos con permiso;
al confirmar se revisan de nuevo permiso, estado, ventana y placa; motivo con evidencia; confirmaciones reemplazadas
quedan rechazadas; versión en las acciones de lotes y cancelación del panel; largos acotados). Aceptado: al cambiar
fundo o destino de un viaje cerrado sin ruta activa, `ruta_id` queda vacío.

Llegadas y seguimiento (3.7, [ADR-018](adr/018-llegadas-y-seguimiento.md)): la foto del conductor por WhatsApp
confirma la llegada con la hora de envío (no confiable si la recepción se retrasó) y avisa a los suscriptores; con
varios viajes pregunta a cuál corresponde; después de un cierre automático la foto queda como evidencia tardía y sin
viaje queda sin asignar con aviso al administrador. Las fotos se validan por su contenido real, se guardan fuera de
la carpeta pública y solo se ven en el panel con permiso (cada consulta auditada); ninguna pasa por la IA. Tarea de
seguimiento cada 5 min (`POST /interno/tareas/seguimiento`): LLEGADA_PENDIENTE, recordatorios al conductor, una
alerta de demora y cierre automático, con parámetros por ruta, destino y fundo, horario e idempotencia; los
recordatorios ya no suben la versión del viaje (migración 007). Panel: «Regularizar llegada» de viajes cerrados
automáticamente y fotos de llegada en la ficha del viaje. Workflows `ap__medio_descargar` y `ap__tarea_programada`
(fuentes validadas con el MCP de n8n, aún no creados). Revisión `qa-seguridad`: 1 alto, 7 medios y 11 bajos. Corregidos: la foto de un segundo
viaje ya no se suma como adicional al primero; al confirmar se revisa de nuevo que el viaje siga siendo del conductor
y de un fundo con permiso; una foto que abre una pregunta avisa si dejó sin efecto algo pendiente; las descargas que
nunca llegan se cierran a los 30 min con pedido de reenvío y alerta; un viaje con error ya no detiene la tarea;
regularización solo con fotos de la ventana de evidencia tardía y anteriores al siguiente viaje; la vista de fotos
exige acceso al panel y sesión vigente (si no, vuelve al login) y añade CSP; nueva bandeja «Fotos sin asignar»
(`evidencia.asignar` global) para revisarlas y descartarlas; duplicado en paralelo, fotos liberadas y conductor
inactivo bien cerrados; envío con reloj adelantado no deja la llegada en el futuro. Aceptados: regularizar sin
versión del formulario (bloqueo y estado lo cubren), sin acuse para la misma foto reenviada, y el disparador de la
007 sube la versión en viajes ya llegados (sentido seguro).

Monitor y reportes (3.8, [ADR-019](adr/019-monitor-y-reportes.md)): la pantalla Viajes es el monitor (filtros por
placa, conductor, fundo, destino, estado y fechas; pestañas por estado con conteos; exportación CSV auditada, con
`panel.monitor` sobre el fundo y sin fórmulas); filtros por debajo de 2 s con 50 000 viajes. Mensajería (cola por
estado; reintentar y cancelar con `panel.cola`, auditados) y mensajes recibidos sin teléfonos; IA (gasto del día y
del mes frente a los topes, validez, caché, intenciones); Sistema (PostgreSQL, n8n y Evolution con sondeo de 2 s,
cola, última ejecución de cada tarea, errores recientes); tarjetas en Inicio según permisos. Consolidado diario
(`POST /interno/tareas/consolidado`, llamado por `ap__tarea_programada`): a la hora configurada, una vez por día,
cada suscriptor solo con sus fundos; apagado por defecto. Vista `reporting.consolidado_diario` para Power BI
(`bi_reader` solo lee `reporting`). Migración 008 (índices, vista, plantilla del consolidado) aplicada en la BD del
proyecto el 2026-12-10, con respaldo `~/respaldos/automation-platform/antes-008-20261210-113712.dump` (WSL). Revisión `qa-seguridad`: 0 altos, 6 medios y 10 bajos. Corregidos: el reintento manual ya no
reinicia los intentos (un resultado tardío del envío anterior se rechaza) ni revive cancelados, y respeta el horario;
el texto de los mensajes solo con `panel.cola` y auditado; un destinatario con error no deja sin consolidado al resto;
el fallo del seguimiento vuelve a quedar como error en n8n y los tiempos máximos caben en la ejecución; la
exportación exige `panel.monitor`; números largos ocultos en errores; índice duplicado y UPDATE de plantillas
acotados; Inicio sin cálculos de más; sondeo sin redirecciones; las pruebas no salen a la red. Aceptados (ADR-019):
el consolidado de un día que no salió antes de medianoche no se recupera, la hora del consolidado debe caer dentro
del horario de envío, la 008 no reescribe una plantilla general ya editada, las pestañas no reflejan los filtros.

Todo se guarda con los servicios de `app/Dominio` (RN-10: sin autoasignación, solo se concede lo que se tiene, siempre
un administrador activo; auditoría antes/después). Login con bloqueo por cuenta tras 5 intentos fallidos.

Qué hace hoy el backend (`POST /interno/mensajes`): recibe un mensaje de WhatsApp normalizado, lo deduplica, identifica
al remitente, interpreta el formato estándar sin IA (con errores leves), pregunta lo que falta y registra la salida
con código, lotes, historial, cierre automático del viaje anterior de la placa y notificaciones encoladas a los
suscriptores con permiso. Los mensajes libres van a la IA **simulada** (respuestas de `prompts/camiones/interpretar/mock/`),
con verificación de evidencia: un valor que no está en el texto nunca llega a la BD.
Desde la 3.6 también corrige y cancela viajes (por WhatsApp y desde el panel) con las mismas reglas, y desde la 3.7
registra llegadas con fotos y hace el seguimiento y el cierre automático.
Pruebas: backend 177/177, 1421 aserciones (CA-S01–S11, CA-P01–P11, CA-T01–T08, CA-N01–N19, CA-L01–L10, CA-G01–G09,
CA-M01–M07, regresiones y 3.2); migraciones 001–008 aplicadas dos veces y CA-B OK en BD desechable; workflows 9/9 con Node
(normalización de Evolution y CA-S12).

Evolution API real (3.10, [ADR-020](adr/020-evolution-api-real.md)): servicio `evolution` en compose con la imagen
`evoapicloud/evolution-api:v2.3.8` fijada por digest, arranque que exige `EVOLUTION_API_KEY` y `EVOLUTION_DB_PASSWORD`,
BD propia `evolution` (rol sin acceso al dominio), sin Redis, sin telemetría y con datos personales mínimos (no guarda
contactos, chats ni historial). Scripts que ejecutas tú: `evolution-preparar-bd.sh` y `evolution-instancia.sh`
(crear, webhook, qr, estado, reiniciar; claves en archivos 0600, nunca en la línea de comandos). Webhook por
instancia, solo `messages.upsert`, con el token en el header `X-Webhook-Token`; grupos, estados e historial
ignorados; llamadas rechazadas sin aviso (el aviso sería un WhatsApp real). Recuperación de mensajes perdidos
(CA-W05): `ap__wa_recuperar` cada 10 min pide la ventana al backend, busca en Evolution, pregunta qué falta
(contrato C11) y reinyecta solo eso en la entrada; corridas visibles en Sistema; un texto recuperado tarde, cuando la
persona ya escribió después, queda para revisión. Migración 009 (parámetros de la recuperación) aplicada el
2026-12-10 con respaldo. Probado: 183 pruebas del backend (1457 aserciones), 13 de workflows, migraciones 001–009 dos veces y
Evolution v2.3.8 real en contenedores desechables (arranque, guardas, 401 sin clave, scripts, webhook con header,
`fetchInstances`, `findMessages` con ventana; 37 tablas solo en su BD). El envío real sigue en `dry_run`.
Revisión `qa-seguridad`: 1 alto, 5 medios, 9 bajos. Corregidos el alto (el rechazo de llamadas enviaba un WhatsApp
real), los medios M1, M2, M4 y M5 y los bajos B1–B5, B7–B9. Quedan documentados: purga de los mensajes guardados por
Evolution (M3, en la tarea de mantenimiento), recuperación de toda instancia conectada (B6) y `.env.example` sin las
claves nuevas (Claude no puede leerlo ni editarlo).

Mantenimiento y presupuesto ([ADR-021](adr/021-mantenimiento-y-presupuesto.md)): `ap__tarea_programada` llama cada
5 min a `/interno/tareas/presupuesto` (alertas al 50, 80 y 100 % del tope mensual y al tope diario, una sola vez;
apagado de la IA al 100 %; reactivación el mes siguiente solo si la apagó la tarea y nadie la tocó) y a
`/interno/tareas/mantenimiento` (conversaciones vencidas cerradas con aviso a la persona, RN-4.2; mensajes atascados más
de 60 min pasan a error con una alerta; una vez al día desde las 03:00, purgas de retención del payload crudo, la cola
cerrada, las llamadas a la IA, los errores y las ejecuciones). n8n borra después los mensajes de la BD de Evolution
anteriores al corte que da el backend (7 días; credencial Postgres «Evolution BD»). Migración 010 (5 parámetros) aplicada
el 2026-12-10 con `antes-010-20261210-130353.dump`. Probado: 191 pruebas del backend (1524 aserciones), 14 de workflows, migraciones 001–010 dos veces, el
workflow con `validate_workflow` y la consulta de purga en un PostgreSQL desechable (cascada a `MessageUpdate`).
Revisión `qa-seguridad`: sin altos, 4 medios y 9 bajos.
- Medios corregidos:
  - Una tarea que falla ya no detiene a las demás, y la ejecución igual queda en error para que llegue el aviso.
  - La alerta del 100 % ahora dice que la IA se reactiva subiendo el tope mensual.
  - Cada conversación vencida se cierra en su propia transacción, junto con su mensaje de origen.
  - La retención mínima de la cola y de los registros es de 62 días, para que las alertas mensuales no se repitan.
- Bajos corregidos:
  - Como máximo una alerta de atascados por hora.
  - Purga de las llamadas a la IA y de las ejecuciones en cualquier estado.
  - Día y mes de Lima en las consultas de gasto (también en `ServicioIA`).
  - Un tope 0 cuenta como tope alcanzado.
  - El texto de la alerta aclara si la IA ya estaba apagada a mano.
- Bajos aceptados (en el ADR): la purga de Evolution sin índice, el rol dueño en la credencial y los avisos fuera de
  horario.

Confirmación de registros de la IA ([ADR-022](adr/022-confirmar-registro-ia.md), RN-3.12): un registro de salida
interpretado por la IA ya no crea el viaje directamente. Se muestra lo entendido (placa, conductor, fundo → destino,
fecha y hora, lotes y totales) y se espera «SÍ»; «NO» lo descarta; otra respuesta repite la pregunta. Con
`operaciones.confirmar = siempre` también se confirman los del formato estándar; con `solo_destructiva`, ninguno. El
mensaje que abrió una conversación deja de quedar «esperando respuesta» al cerrarse por cualquier motivo. Migración
011 (tipo de conversación `confirmar_registro`) aplicada el 2026-12-10 con `antes-011-20261210-133614.dump`. Probado: 197 pruebas del backend (1567
aserciones) y migraciones 001–011 dos veces.
Revisión `qa-seguridad`: sin altos, 4 medios y 8 bajos.
- Medios corregidos:
  - Un texto libre enviado mientras se espera el «SÍ» ya no se pierde: es un mensaje nuevo y se avisa que la
    confirmación quedó sin efecto.
  - Un resultado tardío de la IA que reemplaza otra conversación lo avisa, con la placa.
  - Ningún mensaje queda «esperando respuesta» para siempre (cancelaciones, vencimientos, respuestas intermedias).
  - Lo descartado o vencido se puede reenviar enseguida.
- Bajos corregidos: el texto del viaje guarda todas las respuestas, el «SÍ» cuenta como confirmación del parser, el
  resumen muestra las advertencias, una sola clave `resultado.conversacion` y una prueba para «CANCELAR» a secas.
- Bajos aceptados (en el ADR): el duplicado se detecta recién con el «SÍ» y se vuelve a normalizar al confirmar.

Retención de las fotos ([ADR-023](adr/023-retencion-fotos.md)): la parte diaria del mantenimiento borra del volumen
`media` las fotos con más de `retencion.fotos_meses` (12) y marca la evidencia (`archivo_purgado_en`); la fila se
conserva como traza y el panel muestra «Eliminada (retención)». Solo borra dentro del volumen; si `MEDIA_ROOT` no
existe no marca nada; un archivo que no se pudo borrar se reintenta al día siguiente. Migración 012 lista, sin
aplicar. Probado: 198 pruebas del backend (1586 aserciones) y migraciones 001–012 dos veces.
Revisión `qa-seguridad`: 1 alto, 3 medios y 7 bajos.
- Alto corregido: con `MEDIA_ROOT` equivocado o el volumen sin montar se podían marcar como purgadas fotos que
  seguían en disco. Ahora se exige `evidencias/` y que la carpeta del mes exista y sea legible.
- Medios corregidos: una carpeta inaccesible ya no cuenta como «foto ausente», las fotos purgadas no se ofrecen para
  regularizar y las pendientes purgadas salen de la bandeja.
- Bajos corregidos: enlaces simbólicos rechazados, alerta diaria si la retención queda incompleta y una prueba en su
  propia carpeta.
- Bajos aceptados (en el ADR): el 410 sin auditoría y el reenvío de una foto ya purgada.

## Entorno
| Componente | Estado |
|---|---|
| Docker Engine en WSL2 (Ubuntu 24.04, D:) | En uso, WSL siempre activo |
| PostgreSQL 16.16 | `127.0.0.1:5433`; migraciones 001 a 011 aplicadas (009 el 2026-12-10 con `antes-009-20261210-121959.dump`; 010 y 011 el mismo día con `antes-010-20261210-130353.dump` y `antes-011-20261210-133614.dump`) (006 y 007 el 2026-12-10 con respaldo `antes-006-007-20261210-091853.dump`; 008 el mismo día con `antes-008-20261210-113712.dump`, ambos en `~/respaldos/automation-platform/` de WSL) (esquemas `core`, `iam`, `transporte`, `notif`, `ia`, `config`, `reporting`, `panel`, más `n8n`); catálogos y parámetros sembrados, sin viajes. Roles `app` y `bi_reader` creados sin inicio de sesión |
| n8n 3.5.5 | `127.0.0.1:5678`; solo `ap__hola_mundo` (inactivo). Fuentes SDK de `ap__wa_entrada`, `ap__ia_interpretar`, `ap__cola_despachar` y `ap__error_handler` listas en `workflows/`, sin crear en n8n |
| Backend y panel | Laravel 13 + Filament 5 (PHP 8.3) en `backend/`; imagen `automation-platform-app:dev` construida; 191 pruebas OK y prueba de humo de Apache 11/11. Contenedor `app` levantado el 2026-12-09 (necesario para montar `prompts/` y `schemas/`); la API interna responde 503 hasta que completes la puesta en marcha (usuarios de la BD) según [backend-operacion.md](backend-operacion.md) |
| Evolution API | Preparada, sin instalar: servicio `evolution` (v2.3.8 fijada por digest, perfil `whatsapp`) en compose; probada en contenedores desechables (sin número vinculado). Instalación y vinculación según [evolution-operacion.md](evolution-operacion.md) |
| Claude API | Sin clave configurada (fase 3.9, con autorización) |
| Modos | `AI_MODE=mock`, `WHATSAPP_MODE=dry_run` |

## Documentación de la arquitectura v2 (aprobada)
Análisis, requerimientos, arquitectura, modelo de datos y DDL validada, reglas de negocio, intenciones, costos,
contratos, notificaciones, panel, workflows, plan por fases, plan de pruebas y ADR 002–012. Índice en
[README.md](README.md).

## Próximo paso
1. Aplicar la migración 012 (retención de las fotos), con respaldo y tu autorización.
2. Tú: puesta en marcha del panel (secretos en `.env`, activar usuarios de la BD, crear tu usuario) según
   [backend-operacion.md](backend-operacion.md) §1.
3. Crear en n8n (inactivos) los 7 workflows de las fases 3.3, 3.7 y 3.10 (el MCP de n8n ya está conectado), después
   de que crees en n8n las credenciales `Backend interno`, `Webhook Evolution`, `Evolution API` y `Evolution BD`
   ([workflows-n8n.md](workflows-n8n.md), [evolution-operacion.md](evolution-operacion.md) §1.6).
4. 3.10 — Tú, con mi apoyo: secretos nuevos, BD `evolution`, iniciar Evolution, crear la instancia y vincular el número de prueba; luego la verificación CA-W01–W05
   ([evolution-operacion.md](evolution-operacion.md)). Agrega a `.env.example` `EVOLUTION_DB_PASSWORD` y
   `WA_WEBHOOK_TOKEN` (sin valores).
5. Revisar el panel en el navegador (127.0.0.1:8090) a 375, 768 y 1280 px cuando la puesta en marcha esté lista
   (CA-P10: las pruebas automáticas solo comprueban el viewport; la revisión visual queda pendiente).
6. Activar el consolidado diario (`automatizacion.consolidado.activa` en Parámetros) cuando quieras recibirlo.
7. Siguiente fase: 3.9 (IA real acotada, con costo), con tu autorización. El envío real de WhatsApp (`allowlist`)
   necesita además tu autorización escrita.
Decisiones abiertas: D-11b, D-12, D-17 y D-19 ([decisiones-pendientes.md](decisiones-pendientes.md)).

## Pendientes conocidos
- Revisión `qa-seguridad` de la 3.4: 2 altos, 3 medios y 5 bajos. Corregidos: quien tiene algo que el gestor no
  tiene (o es ADMIN) solo admite cambios de nombre y notas sin `panel.roles.admin` (evita ponerle un número propio a
  un administrador, dejarlo sin acceso con «denegar» o desactivarlo); siempre queda una persona activa que puede
  entrar y administrar (no basta el rol); marcar personas de prueba requiere `panel.roles.admin`; los cambios de
  personas se serializan (bloqueo consultivo); fecha de vigencia inválida o choque de unicidad dan un error legible;
  un rol vencido ya no impide editar la ficha; número ficticio en una prueba. Quedan: el bloqueo de 15 min por correo
  lo puede provocar un tercero (aceptado, ADR-015); vincular un conductor a una persona exige solo `panel.catalogos`
  (revisar en 3.7, cuando esa vinculación autorice fotos de llegada); dos alias iguales guardados a la vez en
  catálogos distintos no tienen respaldo en la BD.
- Revisión `qa-seguridad` de la 3.3: 4 altos, 4 medios y 7 bajos. Corregidos los altos y medios (mensaje que falla a
  mitad queda listo para el reintento de n8n y en `core.error_log`; migración 005 sin tabla temporal, válida también
  al crear una BD nueva; sin deduplicar respuestas de una conversación; una salida atrasada no cierra un viaje más
  reciente; una sola conversación abierta; cantidades de la IA sin evidenciar con partes de fechas, horas o códigos;
  n8n sin guardar ejecuciones fallidas con datos personales; alerta de error con clave estable) y los bajos 11, 14 y
  15 (alerta sin licencia, texto del usuario sin etiquetas del prompt, `WHATSAPP_MODE` de n8n por defecto `dry_run`).
  Quedan para fases siguientes: barrido de mensajes atascados en `procesando` (tareas, 3.6), confirmación del usuario
  para registros interpretados por IA (`operaciones.confirmar`, 3.6), permiso y aviso al cerrar un viaje abierto de
  otro fundo, tope de IA con bloqueo y caché de llamadas (3.9).
- La migración 005 se reescribió después de aplicarla (mismo efecto, sin tabla temporal); no hace falta volver a
  aplicarla en la BD del proyecto.
- Las respuestas complejas a una pregunta de corrección todavía no se envían a la IA con el borrador (RN-4.4): se
  vuelve a preguntar (ADR-017).
- Los mensajes atascados ya pasan a error con alerta (ADR-021), pero no se reprocesan solos. (La confirmación de
  registros de la IA quedó resuelta en ADR-022.)
- Vincular un conductor a una persona (`panel.catalogos`, pendiente de la 3.4): desde la 3.7 eso solo no basta para
  registrar llegadas; la persona necesita además `llegada.registrar` (rol CONDUCTOR) sobre el fundo del viaje.
- Respaldo del volumen `media` (fotos): pendiente; debe respetar la retención de 12 meses (ADR-023).
- Chats y contactos que guarda Evolution (mínimos por configuración): sin purga propia (ADR-021, QA B8).
- Respaldo previo a la 005: `~/respaldos/automation-platform/antes-005-20261209-141939.dump` (WSL).
- `.env.example` conserva la variable obsoleta `N8N_BASIC_AUTH_ACTIVE` (la regla de seguridad impide que Claude lo
  lea o edite; puedes borrarla a mano).
- Las tablas de la migración 001 quedan sin uso; no se borran sin tu autorización.
- n8n sigue conectándose con el usuario administrador de la BD; el cambio a `n8n_app` está preparado y probado
  ([propuesta](sql/usuario_n8n.propuesta.sql)), pendiente de tu autorización (D-19).
- La fase 3.2 pasó la revisión de `qa-seguridad`: ningún hallazgo crítico y todos los altos y medios corregidos
  (allowlist y destinatarios desactivados en la propia reserva, resultado ligado al intento, código montado en solo
  lectura, entre otros). Bajos aceptados: imagen con etiquetas sin fijar y con composer/git, y una condición de
  carrera mínima del primer ADMIN en `panel:crear-usuario`.
- `backend/CLAUDE.md` del esqueleto de Laravel pedía ejecutar un instalador externo (`curl … | iex`) e instalar
  `laravel/boost`; no se siguió y se reemplazó por un puntero a las reglas del proyecto.
- Las pruebas muestran un aviso por prueba: `phpdotenv` intenta leer `backend/.env`, que no existe a propósito. Es
  inofensivo y no cambia el resultado.
- Respaldos previos a la 002, 003 y 004 en `~/respaldos/automation-platform/` (WSL); historial en
  [base-datos-operacion.md](base-datos-operacion.md).
- La fase 3.1 pasó la revisión de `qa-seguridad` (12 hallazgos, ninguno crítico; corregidos con la migración 003,
  los scripts y las pruebas).
- La arquitectura v2 pasó la revisión del agente `qa-seguridad` (25 hallazgos, corregidos en la documentación y en la DDL).
