# Estado actual del desarrollo

Actualizado: **2026-12-09**. Mantener este archivo al cerrar cada fase o sesión.

## Fase vigente
**3.6 — Operaciones en lenguaje natural: implementada (2026-12-09).** La 3.5 (plantillas) quedó en el commit c299919 y
la 3.4 (administración) en 16b23c3. La 3.3 (registro de salida simulado) está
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

Todo se guarda con los servicios de `app/Dominio` (RN-10: sin autoasignación, solo se concede lo que se tiene, siempre
un administrador activo; auditoría antes/después). Login con bloqueo por cuenta tras 5 intentos fallidos.

Qué hace hoy el backend (`POST /interno/mensajes`): recibe un mensaje de WhatsApp normalizado, lo deduplica, identifica
al remitente, interpreta el formato estándar sin IA (con errores leves), pregunta lo que falta y registra la salida
con código, lotes, historial, cierre automático del viaje anterior de la placa y notificaciones encoladas a los
suscriptores con permiso. Los mensajes libres van a la IA **simulada** (respuestas de `prompts/camiones/interpretar/mock/`),
con verificación de evidencia: un valor que no está en el texto nunca llega a la BD.
Desde la 3.6 también corrige y cancela viajes (por WhatsApp y desde el panel) con las mismas reglas.
Pruebas: backend 129/129, 1007 aserciones (CA-S01–S11, CA-P01–P11, CA-T01–T08, CA-N01–N19, regresiones y 3.2);
migraciones 001–006 aplicadas dos veces y CA-B OK en BD desechable; workflows 8/8 con Node
(normalización de Evolution y CA-S12).

## Entorno
| Componente | Estado |
|---|---|
| Docker Engine en WSL2 (Ubuntu 24.04, D:) | En uso, WSL siempre activo |
| PostgreSQL 16.16 | `127.0.0.1:5433`; migraciones 001 a 005 aplicadas (la 006 de la fase 3.6, pendiente de tu autorización) (esquemas `core`, `iam`, `transporte`, `notif`, `ia`, `config`, `reporting`, `panel`, más `n8n`); catálogos y parámetros sembrados, sin viajes. Roles `app` y `bi_reader` creados sin inicio de sesión |
| n8n 3.5.5 | `127.0.0.1:5678`; solo `ap__hola_mundo` (inactivo). Fuentes SDK de `ap__wa_entrada`, `ap__ia_interpretar`, `ap__cola_despachar` y `ap__error_handler` listas en `workflows/`, sin crear en n8n |
| Backend y panel | Laravel 13 + Filament 5 (PHP 8.3) en `backend/`; imagen `automation-platform-app:dev` construida; 129 pruebas OK y prueba de humo de Apache 11/11. Contenedor `app` levantado el 2026-12-09 (necesario para montar `prompts/` y `schemas/`); la API interna responde 503 hasta que completes la puesta en marcha (usuarios de la BD) según [backend-operacion.md](backend-operacion.md) |
| Evolution API | No instalada (fase 3.10, con autorización) |
| Claude API | Sin clave configurada (fase 3.9, con autorización) |
| Modos | `AI_MODE=mock`, `WHATSAPP_MODE=dry_run` |

## Documentación de la arquitectura v2 (aprobada)
Análisis, requerimientos, arquitectura, modelo de datos y DDL validada, reglas de negocio, intenciones, costos,
contratos, notificaciones, panel, workflows, plan por fases, plan de pruebas y ADR 002–012. Índice en
[README.md](README.md).

## Próximo paso
1. Tú: puesta en marcha del panel (secretos en `.env`, activar usuarios de la BD, crear tu usuario) según
   [backend-operacion.md](backend-operacion.md) §1.
2. Crear en n8n (inactivos) los 4 workflows de la 3.3 en una sesión con el MCP de n8n conectado, con las credenciales
   `Backend interno` y `Webhook Evolution` que crees tú en n8n ([workflows-n8n.md](workflows-n8n.md)).
3. Revisar el panel en el navegador (127.0.0.1:8090) a 375, 768 y 1280 px cuando la puesta en marcha esté lista
   (CA-P10: las pruebas automáticas solo comprueban el viewport; la revisión visual queda pendiente).
4. Aplicar la migración 006 en la BD del proyecto (con respaldo; sin ella las correcciones por WhatsApp no pueden
   generar sus mensajes), con tu autorización.
5. Siguientes fases (3.7, 3.9, 3.10), cada una con tu autorización.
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
- Las fotos de llegada se guardan como `ignorado` hasta la 3.7. Las respuestas complejas a una pregunta de
  corrección todavía no se envían a la IA con el borrador (RN-4.4): se vuelve a preguntar (ADR-017).
- Confirmación del usuario para **registros** interpretados por IA (`operaciones.confirmar`) y barrido de mensajes
  atascados en `procesando` siguen pendientes (tareas programadas, 3.7).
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
