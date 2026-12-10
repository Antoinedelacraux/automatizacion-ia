# ADR-019 — Monitor, mensajería y consolidado diario

Fecha: 2026-12-10 · Estado: **Aceptada** (fase 3.8; desarrolla panel-admin §2 y ADR-011)

## Contexto
La fase 3.8 agrega el monitor de viajes, la mensajería, el consumo de IA, el estado del sistema, el consolidado diario
y las vistas para Power BI (CA-M01–M07). Al implementarlo había que fijar quién ve cada pantalla, cómo se programa el
consolidado sin otro programador y cómo medir los servicios sin credenciales.

## Decisión
1. **Monitor de viajes sobre la pantalla Viajes.** No hay una segunda lista: `ViajeResource` (fundos visibles del
   usuario) suma estos elementos:
   - filtros por placa (normalizada, sin guiones), conductor, fundo, destino, estado y rango de fechas en hora de Lima;
   - pestañas por estado con conteos de una sola consulta agrupada;
   - exportación CSV del resultado filtrado.
   La exportación tiene un tope de 50 000 filas, se audita (`viajes.exportar`, con filtros y número de filas) y anula
   fórmulas (`=`, `+`, `-`, `@` al inicio de una celda se escriben con apóstrofo).
   Los textos de búsqueda escapan `%` y `_`. Los índices de la migración 008 mantienen los filtros por debajo de 2 s
   con 50 000 viajes (CA-M01, probado).
2. **Alcance de las pantallas de operación.** Mensajería, mensajes recibidos y Sistema muestran datos de todos los
   fundos. Por eso exigen `panel.monitor` con **alcance global**: un jefe con monitor solo de su fundo ve el monitor
   de viajes e Inicio, pero no la cola ni los mensajes de otros.
   - Reintentar o cancelar un mensaje, y ver su texto (lleva licencia y nombres; cada consulta se audita como
     `mensaje.ver`), exige `panel.cola`.
   - Exportar el CSV exige además `panel.monitor` sobre el fundo: solo se exportan esos fundos.
   - Los textos de errores y resúmenes de tareas de Sistema ocultan secuencias de 9 o más dígitos (teléfonos, JID).
   - La pantalla IA exige `panel.ia`.
   - Las tarjetas de Inicio aparecen solo si el usuario puede abrir la pantalla de detalle.
3. **Reintento y cancelación manual** (`ServicioCola`):
   - Reintentar está permitido desde `fallido` o `incierto` (un `cancelado` no revive: puede ser de `allowlist` o
     de un viaje cancelado). El mensaje vuelve a `pendiente` **sin reiniciar los intentos** (se amplía el tope): así
     el resultado tardío del envío anterior trae otro número de intento y se rechaza. Los tipos con horario se
     reprograman dentro de él.
   - Cancelar está permitido desde `pendiente`, `reintentar` o `incierto`. Un mensaje `enviando` no se toca: lo tiene
     n8n y su resultado manda.
   - Todo pasa con la fila bloqueada, revisando el estado de nuevo, y queda en `core.audit_log`.
   - Antes de reintentar un `incierto`, el panel advierte que puede duplicarse.
   - El modo `dry_run`/`allowlist` se aplica igual al reclamar: un reintento no se salta el modo.
4. **Mensajes recibidos sin datos sensibles.** Solo se muestran la persona identificada, el texto y lo que hizo el
   sistema. El modelo oculta el número del remitente y el payload crudo, y la consulta ni siquiera los selecciona
   (Ley 29733).
5. **Consolidado diario dentro de `ap__tarea_programada`.**
   - n8n llama a `POST /interno/tareas/consolidado` cada 5 min, después del seguimiento. El backend decide; n8n no
     guarda horas ni reglas.
   - Se envía desde `consolidado.hora` (hora de Lima) y una sola vez por día. Lo garantizan tres cosas: una ejecución
     `ok` con esa fecha, un candado consultivo y la clave `consolidado:<fecha>:<fundo|todos>` por persona (RN-8.4).
   - Solo se envía el consolidado del día en curso: si n8n estuvo detenido toda la noche, ese día no se recupera
     (queda visible en Sistema).
   - La automatización viene apagada por defecto (`automatizacion.consolidado.activa = false`).
   - Destinatarios:
     - quien está suscrito a «todos» recibe un mensaje con los fundos sobre los que tiene `notif.reporte.consolidado`;
     - quien está suscrito a fundos concretos recibe uno por fundo.
   - El horario de envío lo aplica la cola, como en todo tipo que respeta horario.
6. **Una vista para el consolidado y para Power BI.** `reporting.consolidado_diario` tiene una fila por día y fundo:
   viajes, jabas, parihuelas, llegadas, cerrados sin llegada, en curso y traslado promedio. No incluye cancelados.
   - `bi_reader` solo lee `reporting`: las vistas no tienen teléfonos ni licencias (CA-M07, probado con
     `has_table_privilege`).
   - `reporting.viaje_lotes` mantiene la forma del Excel actual: una fila por lote.
7. **Estado de servicios sin credenciales.**
   - Sistema sondea por HTTP las URLs internas `N8N_HEALTH_URL` (por defecto `http://n8n:5678/healthz`) y
     `EVOLUTION_HEALTH_URL`, con un tiempo máximo de 2 s. Las URLs salen de la configuración del contenedor, nunca de
     la petición, y no llevan credenciales.
   - n8n aparece «degradado» si responde pero no hubo un seguimiento en los últimos 15 minutos (reloj de la BD): el
     programador está detenido.
   - Inicio no sondea (se refresca cada minuto): solo revisa si las tareas corren.
   - El estado de la instancia de Evolution, que requiere su clave, se agrega en 3.10.

## Alternativas descartadas
- **Exportación con el `ExportAction` de Filament:** necesita cola de Laravel y tablas de exportación; aquí
  `QUEUE_CONNECTION=sync` y n8n programa las tareas.
- **Un workflow aparte con su propio cron a la hora del consolidado:** duplica la hora en n8n (regla fuera del
  backend) y obliga a editar el workflow cuando cambie el parámetro.
- **Mostrar la cola a quien tenga `panel.monitor` de un fundo, filtrada por el fundo del viaje:** muchos mensajes no
  tienen viaje (alertas, preguntas, consolidado) y quedarían fuera o se filtrarían mal.

## Consecuencias
- La migración 008 es solo aditiva (índices, una vista y la plantilla del consolidado) y se aplica con respaldo y
  autorización.
- `ap__tarea_programada` hace dos llamadas por corrida (80 s de tiempo máximo cada una, 180 s en total). Si el
  seguimiento falla, la ejecución queda como error en n8n y el consolidado se intenta en la corrida siguiente.
- Un destinatario del consolidado con error (p. ej. su plantilla por rol) se registra en `core.error_log` y no
  impide los demás (`fallidos` en el resumen).
- Limitaciones aceptadas: un día cuyo consolidado no salió antes de la medianoche no se recupera; con
  `consolidado.hora` después del fin del horario de envío (21:00 por defecto) el mensaje sale al inicio del día
  siguiente; la plantilla general existente no se reescribe con la 008.
