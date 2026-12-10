# ADR-021 — Tareas de mantenimiento y de presupuesto de la IA

- Estado: Aceptada
- Fecha: 2026-12-10
- Relacionados: RN-4.2, RN-9.5, ADR-008 (retención), ADR-011 (tareas programadas), ADR-019, ADR-020 (Evolution)

## Contexto
La arquitectura (§5) prevé `POST /interno/tareas/{presupuesto,mantenimiento}`, que llama `ap__tarea_programada`.
Hacía falta:
- Cumplir el tope de gasto de la IA con alertas al 50, 80 y 100 % y apagado al 100 % (RN-9.5). Hasta ahora
  `ServicioIA::impedimento` dejaba de llamar a la IA, pero nadie se enteraba.
- Cerrar las conversaciones vencidas y avisar a la persona (RN-4.2). Hasta ahora solo se cerraban cuando esa misma
  persona volvía a escribir.
- Marcar los mensajes que se quedaron a medio procesar, porque n8n se cayó o una foto no se pudo descargar (QA 3.3).
- Aplicar la retención de datos personales (Ley 29733) a los parámetros `retencion.*`, incluidos los mensajes que
  Evolution guarda en su propia BD (QA 3.10 M3).

## Decisión
1. **Presupuesto** (`ServicioPresupuesto`), en cada corrida de 5 min:
   - **Alertas.** Por cada umbral de `ia.alertas_pct` que se alcanza, envía una alerta `sistema.alerta`. La referencia
     es `ia:presupuesto:<mes>:<umbral>` y su `dedupe_key` impide repetirla mientras la fila siga en la cola. Por eso
     `retencion.cola_dias` y `retencion.registros_dias` tienen un mínimo de 62 días: la alerta y la marca del apagado
     sobreviven al mes siguiente.
   - **Tope 0.** Un tope mensual de 0 cuenta como tope alcanzado, igual que en `ServicioIA::impedimento`.
   - **Reactivar a mano.** Con el gasto al 100 % no tiene efecto, porque el impedimento sigue bloqueando y la tarea la
     vuelve a apagar. Para reactivar antes del mes nuevo hay que subir el tope mensual. Así lo dice la alerta, que
     también aclara si la IA ya estaba apagada a mano.
   - **Tope diario.** Al alcanzarlo, envía una alerta al día y no apaga nada (el impedimento ya existía).
   - **Apagado.** Al 100 % del tope mensual pone `automatizacion.ia.activa = false`, con auditoría en el canal `sistema`.
   - **Reactivación.** Si `ia.reactivar_cada_mes` está activo, en un mes nuevo vuelve a encender la IA, pero solo si la
     última vez la apagó esta tarea y nadie cambió el parámetro después. La prueba es que la fila del parámetro tiene
     `updated_by` nulo y `updated_at` dentro de la corrida que la apagó. Un apagado manual se respeta.
   - Esta tarea no tiene interruptor, porque protege costos.
2. **Mantenimiento** (`ServicioMantenimiento`), con el interruptor `automatizacion.mantenimiento.activa`:
   - En cada corrida:
     - Cierra las conversaciones abiertas que vencieron y avisa a la persona con `operacion.resultado` (referencia
       `conversacion:<id>:expirada`).
     - Pasa a `procesado` (`resultado.conversacion = expirada`, ADR-022) el mensaje que abrió la conversación.
     - Expira las operaciones que esperaban confirmación y libera las fotos que esperaban la elección de un viaje.
     - Cada conversación se cierra en su propia transacción. Si una falla, queda abierta para la corrida siguiente, se
       registra en `core.error_log` y las demás siguen.
     - Pasa a `error` (motivo `atascado`) los mensajes que llevan en `recibido` o `procesando` más de
       `mantenimiento.atascado_min` (60 min por defecto). Registra el caso en `core.error_log` y envía como máximo una
       alerta agrupada por hora.
   - Una vez al día, desde `mantenimiento.hora` (03:00), aplica las purgas de retención:
     - `payload_crudo` de los mensajes recibidos (`retencion.mensajes_crudos_dias`). El mensaje se conserva porque el
       viaje lo referencia y su texto es la traza del registro.
     - Cola cerrada (`retencion.cola_dias`). Los mensajes pendientes nunca se borran.
     - Llamadas a la IA (`retencion.ia_llamadas_meses`), en cualquier estado: pasado el plazo ninguna sigue en curso.
     - Errores y ejecuciones de tareas (`retencion.registros_dias`, nuevo: 180 días).
   - Las fechas se comparan con zona explícita (ISO 8601). Así el día y el mes son los de Lima, sea cual sea la zona
     de la sesión de PostgreSQL. Se corrigió también en `ServicioIA::impedimento`.
   - La corrida diaria también devuelve `evolution.corte_epoch`: el instante actual menos `retencion.evolution_dias`
     (nuevo: 7 días; la recuperación mira como máximo 24 h).
3. **Purga de Evolution en n8n.** El backend no tiene ni debe tener acceso a la BD `evolution`. Por eso el último nodo
   de `ap__tarea_programada` (Postgres, credencial «Evolution BD» con el rol `evolution`) borra
   `evolution_api."Message"` con `messageTimestamp < corte_epoch`, como máximo 50 000 filas por día.
   - `MessageUpdate` y `Media` se borran en cascada; esto se verificó en el esquema Prisma de la imagen fijada.
   - La consulta lleva el corte como parámetro (`$1`) y no contiene reglas de negocio: el corte lo decide el backend.
4. **Orden en el workflow:** presupuesto, seguimiento, consolidado, mantenimiento y, al final, la purga de Evolution.
   - Cada llamada al backend continúa aunque falle (`onError` continúa), así que una tarea rota no bloquea a las demás.
   - El nodo «Comprobar tareas» hace fallar la ejecución si alguna tarea falló, para que avise `ap__error_handler`. Ese
     día no se purga Evolution: lo pendiente se borra al día siguiente.
   - Cada llamada tiene un tiempo límite y el workflow tiene un límite de 280 s.
5. **Reloj.** Todas las comparaciones usan el reloj de la aplicación (Lima), no `now()` de PostgreSQL, igual que las
   demás reglas. Así las pruebas pueden fijar la fecha.
6. **Migración 010.** Agrega 5 parámetros:
   - `automatizacion.mantenimiento.activa`
   - `mantenimiento.hora`
   - `mantenimiento.atascado_min`
   - `retencion.registros_dias`
   - `retencion.evolution_dias`

## Consecuencias
- n8n necesita una credencial Postgres más («Evolution BD»). Si falta o Evolution no está instalado, solo falla el
  último nodo, una vez al día; las tareas anteriores ya terminaron.
- Un mensaje marcado como atascado no se reprocesa solo. Queda en «error» para revisarlo, y la alerta avisa.
- Quedan fuera:
  - La retención de las fotos (`retencion.fotos_meses`) y el respaldo del volumen `media`. Borrar archivos del
    volumen merece su propia revisión.
  - Los contactos y chats que Evolution guarde, que son mínimos por configuración (ADR-020).
- Aceptado en la revisión QA:
  - La purga de Evolution recorre la tabla entera, porque `messageTimestamp` no tiene índice y no se toca el esquema
    de Evolution. Con 7 días de mensajes de un solo número es poco.
  - La credencial «Evolution BD» usa el rol dueño de esa BD. Ese rol no tiene acceso al dominio.
  - Los avisos de conversación vencida usan `operacion.resultado`, que no respeta el horario. Es la respuesta a algo
    que la persona inició, como las demás respuestas.
