# ADR-023 — Retención de las fotos de llegada

- Estado: Aceptada
- Fecha: 2026-12-10
- Relacionados: ADR-008 (evidencias), ADR-021 (mantenimiento), Ley 29733

## Contexto
ADR-008 guarda las fotos de llegada en el volumen `media` y sus metadatos en `transporte.evidencias`, con una
retención de 12 meses (`retencion.fotos_meses`). Nada aplicaba esa retención: ADR-021 la dejó fuera porque borrar
archivos merecía su propia revisión. Una foto puede mostrar a personas, placas y lugares, así que es un dato personal.

## Decisión
1. **Qué se borra.** La tarea de mantenimiento, en su parte diaria (ADR-021), borra el **archivo** de las evidencias
   recibidas hace más de `retencion.fotos_meses`, en cualquier estado.
   - La **fila se conserva**: viaje, hora de llegada, persona, hash y estado son la traza del registro y no son la
     imagen.
   - La evidencia queda marcada con `archivo_purgado_en` (migración 012). El panel muestra «Eliminada (retención)» en
     lugar del enlace, y el visor responde 410.
2. **Cómo se borra, con seguridad.** La regla es no marcar nunca como purgada una foto que pueda seguir en disco.
   - **Volumen verificado.** Si `MEDIA_ROOT` está vacío, no existe o no contiene `evidencias/`, no se toca nada. Eso
     cubre el volumen sin montar y la ruta equivocada, por ejemplo la carpeta por defecto de Laravel.
   - **Solo rutas válidas.** Se aceptan solo rutas como las que escribe el backend: `evidencias/AAAA/MM/<archivo>`,
     sin `..` ni enlaces simbólicos (ni el archivo ni su carpeta). La carpeta debe resolver a sí misma dentro del
     volumen.
   - **Foto ausente.** Se marca solo si su carpeta `AAAA/MM` existe y se puede leer. Si la carpeta falta o es
     inaccesible, no se puede afirmar que la foto no esté.
   - **Fallos.** Lo que no se pudo borrar o comprobar no se marca: queda para el día siguiente, se registra en
     `core.error_log` (`mantenimiento.fotos`) y se envía una alerta `sistema.alerta`, una por día.
   - **Carpetas vacías.** Las carpetas `AAAA/MM` y `AAAA` que quedan vacías se quitan al final de la corrida, después
     de marcar, y nunca `evidencias/`.
   - **Tope.** Como máximo 2000 fotos por día; lo que quede se borra al día siguiente.
   - **Bandeja.** Una evidencia `sin_asignar` o `tardia` purgada pasa a `descartada` («Foto eliminada por retención
     sin haberse asignado»): sale de la bandeja, porque ya nadie puede revisarla. Tampoco se ofrece para regularizar
     un viaje.
3. **Resumen.** El resumen diario del mantenimiento suma `fotos` (evidencias purgadas).

## Consecuencias
- Pasados los 12 meses, una regularización o una consulta de esa llegada ya no puede ver la foto. Ese es el
  objetivo de la retención; el dato operativo (hora de llegada) sigue en el viaje.
- Si se reenvía la misma imagen después de purgarla, se reconoce por su hash y no se vuelve a guardar. Es coherente
  con la retención.
- Aceptado en la revisión QA: un intento de ver una foto purgada (410) no se audita; solo se auditan las consultas
  que muestran la imagen.
- El respaldo del volumen `media` sigue pendiente. Es tarea de infraestructura y debe respetar esta misma
  retención, porque un respaldo más largo la anularía.
