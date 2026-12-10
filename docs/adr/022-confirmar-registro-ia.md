# ADR-022 — Confirmación de los registros de salida interpretados por la IA

- Estado: Aceptada
- Fecha: 2026-12-10
- Relacionados: RN-3.12, RN-4.1, RN-4.2, RN-9.4, ADR-017 (operaciones), ADR-021

## Contexto
RN-3.12 pide confirmación previa cuando la interpretación vino de la IA (`operaciones.confirmar`). Desde la 3.6 eso se
cumplía para las correcciones y cancelaciones, pero no para los **registros de salida**: un mensaje libre
interpretado por la IA creaba el viaje y notificaba a los suscriptores sin que la persona viera qué se entendió.
La verificación de evidencia (RN-9.4) evita valores inventados, pero no una lectura equivocada de un valor que sí
está en el texto (por ejemplo, las jabas de un lote asignadas a otro). Era un pendiente conocido antes de la IA real
(3.9).

## Decisión
1. **Cuándo se confirma un registro.** Una vez que el registro está completo y normalizado contra los catálogos, se
   decide según `operaciones.confirmar`:
   - `siempre`: se confirman todos, también los del parser.
   - `ia_multiple_o_destructiva` (por defecto): solo los interpretados por la IA.
   - `solo_destructiva`: ninguno, porque registrar no es destructivo.

   Si el registro empezó en la IA y se completó con una respuesta a «faltan datos», sigue contando como de la IA.
2. **Conversación nueva `confirmar_registro`.** Guarda el borrador (la salida y quién la interpretó), no el viaje.
   - La pregunta resume lo entendido, con los valores ya normalizados: placa y marca, conductor y licencia, fundo →
     destino con fecha y hora, cada lote y los totales.
   - El resumen incluye las advertencias de la normalización (por ejemplo, una salida de hace más de unas horas).
   - Se responde sin IA:
     - «SÍ» registra (se vuelve a normalizar el borrador en ese momento). Ese «SÍ» queda como `confirmacion` del
       parser, no como un mensaje interpretado por la IA.
     - «NO» (también «CANCELAR» a secas) lo descarta y pide el mensaje corregido.
     - Cualquier otra cosa es un mensaje nuevo: la confirmación queda sin efecto, se avisa a la persona con la placa
       («No registré la salida de la placa … que esperaba tu SÍ») y el texto sigue el camino normal (parser → IA).
       Así no se pierde un mensaje corregido enviado sin «NO» antes.
   - Vence como las demás (`conversacion.ttl_min`). La tarea de mantenimiento la cierra y avisa (ADR-021).
3. **Una sola conversación, con aviso.** Si al abrir una conversación había otra abierta (por ejemplo, el resultado
   de la IA de un mensaje anterior llega con una confirmación pendiente), la anterior queda sin efecto y la pregunta
   nueva empieza con un aviso que lo dice (con la placa, si era un registro por confirmar).
4. **Cierre del mensaje de origen.** El mensaje que abrió una conversación pasa de `esperando_respuesta` a
   `procesado`, con `resultado.conversacion`: el resultado del registro, `descartado`, `reemplazado`, `cancelada` o
   `expirada`. Vale para todo cierre: al responder, al cancelarla un mensaje nuevo, al vencer (sea al llegar otro
   mensaje o en la tarea de mantenimiento) y al reemplazarla otra. Las respuestas intermedias (un dato que completa
   un registro, una respuesta sin datos) quedan `procesado`; solo el mensaje que abrió la conversación espera.
5. **Reenvío.** Un mensaje cuya conversación se descartó, venció, se reemplazó o se canceló se puede volver a enviar
   sin que la deduplicación (RN-0.1) lo trate como repetido. Tampoco cuentan los mensajes ya marcados como
   `duplicado`: decide el estado de su original.
6. **Trazabilidad.** El texto del viaje (`viaje_historial.mensaje_texto`) guarda el mensaje original y todas las
   respuestas que aportaron datos, separados por «— respuesta —».
7. **Migración 011.** Reemplaza la restricción CHECK de `core.conversaciones.tipo` para admitir `confirmar_registro`.
   Es idempotente y no toca datos.

## Consecuencias
- Con la IA real, un mensaje libre cuesta un mensaje más de la persona («SÍ»), a cambio de que nada se registre ni se
  difunda sin que lo vea. Con el formato estándar (parser) no cambia nada con el valor por defecto.
- Si el catálogo cambia entre la pregunta y el «SÍ», la segunda normalización puede pedir un dato. Es lo correcto.
- La respuesta «SÍ» no se deduplica porque hay una conversación abierta (RN-0.1). Un «SÍ» repetido después ya no
  encuentra nada pendiente.
- Aceptado en la revisión QA:
  - Si la salida ya estaba registrada, el duplicado se detecta recién con el «SÍ» («Esta salida ya está
    registrada»), no antes de preguntar.
  - Lo registrado puede diferir de lo mostrado si el catálogo cambió entre la pregunta y el «SÍ» (ver la segunda
    consecuencias).
