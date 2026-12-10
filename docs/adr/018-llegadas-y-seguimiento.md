# ADR-018 — Llegadas con fotos, seguimiento programado y regularización

Fecha: 2026-12-10 · Estado: **Aceptada** (fase 3.7; desarrolla ADR-008 y ADR-011)

## Contexto
La fase 3.7 implementa RN-5 (llegadas con fotos), RN-6 (seguimiento y cierre automático) y RN-7 (regularización).
Al implementarlas surgieron decisiones que ADR-008 y ADR-011 no fijaban.

## Decisión
1. **Flujo de la foto.** `POST /interno/mensajes` con `tipo = imagen`:
   - Si el remitente es un conductor activo vinculado (`transporte.conductores.persona_id`) con `llegada.registrar`,
     se responde `descargar_medio` (C3). Si no, el mensaje queda `ignorado` (`no_conductor`).
   - `ap__medio_descargar` pide la imagen a Evolution y la sube a `POST /interno/evidencias` (C8).
   - La leyenda de la foto no se interpreta y ninguna foto pasa por la IA.
2. **Validación del archivo en el backend.**
   - Tipo real con `finfo`, que debe coincidir con el `mime` declarado y ser jpeg, png o webp. Tamaño máximo `MEDIA_MAX_MB`.
   - El SHA-256 es único: el reenvío de la misma foto se ignora.
   - El nombre es un UUID aleatorio, guardado en `media/evidencias/AAAA/MM/`, fuera de la carpeta pública.
   - Idempotente por mensaje: un reintento de n8n devuelve la misma evidencia.
3. **Asociación.** En una transacción, con la fila del conductor bloqueada para que sus fotos se procesen en serie:
   1. Foto adicional dentro de la ventana de 15 min de una llegada confirmada: se suma.
   2. Si hay una elección pendiente: la foto se suma a esa pregunta.
   3. Viajes abiertos del conductor con salida anterior al envío:
      - con 1 viaje, se confirma la llegada;
      - con varios, se pregunta con hasta 5 opciones.
   4. Cierre automático dentro de la ventana de evidencia tardía: la foto queda `tardia`.
   5. En cualquier otro caso: `sin_asignar`, con aviso `sistema.alerta`.

   Si el viaje elegido ya no admite la llegada (lo cerró la tarea mientras se elegía), la foto queda `sin_asignar`.
4. **Hora de llegada** = hora de envío de WhatsApp. Es **no confiable** si la recepción se retrasó más de
   `llegada.desfase_max_min`. La recepción se toma como la menor entre la hora de registro y el reloj del backend.
5. **Elección de viaje.**
   - La respuesta solo puede ser un número.
   - Cualquier otro texto cancela la elección y se procesa como mensaje nuevo.
   - Las fotos de una elección cancelada o vencida pasan a `sin_asignar` (`liberarElecciones`, también en la tarea).
6. **Seguimiento** (`POST /interno/tareas/seguimiento`, cada 5 min):
   - **Exclusión y lote:** candado `pg_try_advisory_lock` (una ejecución a la vez) y lote de 200 viajes.
   - **Bloqueo por viaje:** `FOR UPDATE SKIP LOCKED`, para no esperar a una foto o corrección en curso.
   - **Reloj:** el del backend; `ejecutada_en` es solo informativo.
   - **Recordatorios atrasados:** si la tarea se atrasó, solo se envía el último que corresponde, numerado. Por ejemplo, a
     los 60 min se envía el n.º 3, nunca una ráfaga.
   - **Próximo momento:** el más cercano entre vencimiento, siguiente recordatorio, alerta y cierre.
   - **Horario:** lo aplica la cola. `alActor` recibe el fundo para usar el horario del fundo.
   - **Automatización desactivada por fundo:** sus viajes se excluyen de la consulta y no se tocan.
   - **Registro:** cada ejecución queda en `core.tareas_ejecuciones` (`ok`, `omitida` o `error`).
7. **Versión del viaje** (migración 007).
   - El disparador `incrementar_version` no sube la versión cuando solo cambian `proximo_seguimiento_en`,
     `recordatorios_enviados` o `alerta_demora_en`. Así, un recordatorio no invalida una corrección pendiente de «SÍ»
     (RN-3.13).
   - Los cambios de estado sí suben la versión y dejan historial (`CAMBIO_ESTADO`, canal `sistema`).
8. **Regularización** (panel, `viaje.regularizar`, solo `CERRADO_AUTOMATICAMENTE`).
   - **Evidencias que se ofrecen:** solo las tardías o sin asignar del conductor del viaje, enviadas después de la salida.
   - **Hora y confiabilidad:**

     | Caso | Hora de llegada | Confiable |
     |---|---|---|
     | Con foto | La de envío | No |
     | Con foto y hora comprobada | La comprobada | Sí |
     | Sin foto | La comprobada (obligatoria) | No |

   - **Lo que registra:** queda como operación `regularizar_llegada`, con historial `REGULARIZAR`, auditoría y
     notificación `viaje.llegada` marcada como regularizada.
9. **Consulta de fotos.**
   - Ruta `/evidencias/{id}`, con la sesión del panel.
   - **Permisos:**
     - foto asociada: `evidencia.ver` sobre el fundo del viaje;
     - foto aún sin viaje: `viaje.regularizar` sobre el viaje que se regulariza, y solo si es una de sus evidencias candidatas.
   - **Respuesta:** `Cache-Control: no-store` y `nosniff`.
   - **Seguridad:** cada consulta se audita (`evidencia.ver`). La ruta del archivo se resuelve con `realpath` dentro de `MEDIA_ROOT`.

10. **Endurecimiento (revisión qa-seguridad).**
    - **Fotos adicionales:** solo se suman a la llegada anterior si el conductor no tiene otro viaje en tránsito.
    - **Al confirmar:** se vuelve a comprobar que el viaje sea del conductor y que haya `llegada.registrar` sobre su fundo.
    - **Descargas que no llegan:** la tarea las cierra a los 30 min, pide el reenvío y alerta.
    - **Un viaje con error** se registra en `core.error_log`, se reintenta en 30 min y no detiene a los demás.
    - **Bandeja «Fotos sin asignar»:** pantalla del panel con `evidencia.asignar` global. Una foto sin viaje no tiene
      fundo, por eso el permiso se exige con alcance global.
    - **Sesión invalidada:** al abrir una foto con una sesión que ya no vale, se vuelve al login del panel
      (`redirectGuestsTo`).

## Alternativas
- **Asociar por la hora de recepción:** descartada, porque una caída de WhatsApp alargaría el traslado.
- **Ejecutar los recordatorios atrasados en ráfaga:** descartada, por ruido para el conductor.
- **Dejar la versión subir con cada recordatorio:** descartada, porque generaba conflictos falsos en las correcciones.

## Consecuencias
- La tarea depende del reloj del contenedor `app` (zona America/Lima).
- Las fotos se guardan en el volumen `media`, que necesita respaldo y retención (12 meses, ADR-008). El borrado por
  retención es una tarea de mantenimiento de una fase posterior.
- `ap__medio_descargar` necesita Evolution (fase 5) para funcionar de verdad. Mientras tanto se prueba con pin data.
