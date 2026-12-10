# ADR-017: Ejecutor de operaciones, conversaciones y correcciones desde el panel

- Estado: aceptada (fase 3.6, 2026-12-09)
- Relacionadas: ADR-010 (plan de operaciones de la IA), ADR-011 (estados y seguimiento), ADR-014 (entrada e IA
  simulada), ADR-015 (panel sobre los servicios del dominio)

## Contexto
ADR-010 fijó que la IA solo devuelve un plan de operaciones y que el backend decide. La fase 3.6 implementa ese
ejecutor para WhatsApp y para el panel: resolución del viaje, preguntas, confirmación, cancelación, historial y
notificaciones (RN-3, RN-4, CA-N01–N19).

## Decisión
1. **Un solo ejecutor** (`App\Dominio\Operaciones\ServicioOperaciones`) para WhatsApp y el panel. `proponer()` valida
   permiso, estado y ventana; `planificar()` convierte cada operación del vocabulario cerrado en cambios concretos
   (valor normalizado, antes → después) sobre una copia del viaje, de modo que cada operación ve el resultado de las
   anteriores (p. ej. eliminar un lote y luego no poder dejar el viaje sin lotes). Si falta un dato, devuelve la
   pregunta; si viola una regla, rechaza (fila `rechazada` en `transporte.operaciones` y `core.audit_log`).
2. **Plan concreto guardado**: la operación guarda los cambios ya resueltos (no la interpretación) con
   `version_base`. Al confirmar se aplica exactamente lo que se mostró.
3. **Aplicación idempotente y todo o nada**: `UPDATE … SET estado = 'aplicada' WHERE estado IN ('propuesta',
   'esperando_confirmacion') RETURNING` (un «SÍ» doble aplica una vez); luego `SELECT … FOR UPDATE` del viaje y
   comparación de versión: si cambió, la operación queda en `conflicto` y se muestra el estado actual (RN-3.13). Todo
   dentro de una transacción.
4. **Confirmación** (RN-3.12): según `operaciones.confirmar` (por defecto, si vino de la IA, si son varias operaciones
   o si es destructiva) y **siempre** para `ajustar_cantidad_lote`, `cancelar_viaje` y cuando el valor anterior
   mencionado no coincide con la BD (RN-3.6: se muestra «450 (indicaste 400) → 300»). En el panel, la confirmación es
   el propio formulario o la ventana modal.
5. **Referencia al viaje** (`ResolutorViaje`, RN-3.3): código → placa (abiertos; si no hay, cerrados no cancelados
   dentro de la ventana) → «ese viaje» (último registrado o corregido por la persona en 30 min, con el reloj de la
   BD) → único viaje abierto que registró. 0 candidatos con placa o código: se informa; sin referencia: se pregunta;
   varios: opciones numeradas (máx. 5) sin cambiar nada.
6. **Conversaciones sin IA** (RN-4.3): `elegir_viaje`, `faltan_datos` (marcada con `contexto.flujo = 'operacion'`) y
   `confirmar_operaciones`. El contexto guarda solo el borrador compacto (operaciones, respuestas, viaje elegido),
   nunca un historial. Respuestas: «sí/no», número de opción, placa, código, número con signo, o el valor pedido. Un
   mensaje que no es respuesta a una confirmación o elección la deja sin efecto, avisa y se procesa como nuevo
   (RN-4.1). Al vencer la conversación, la operación pasa a `expirada`. El reenvío del mensaje que abrió la
   conversación es duplicado (CA-N19).
7. **Parser determinista de operaciones** (`ParserOperaciones`): `CORREGIR <placa|código> <CAMPO> <valor>`,
   `CORREGIR <placa|código> LOTE <código> <CAMPO> <valor>` y `CANCELAR <placa|código> <motivo>`, sin IA. «Sí»,
   «no» o un número sin nada pendiente se responden sin IA.
8. **Evidencia ampliada**: además de los valores de v1, se exige evidencia para el lote nuevo y para la placa o el
   código de la referencia; lo que no está en el texto se anula y se pregunta (CA-N18).
9. **Prompt v2** (`prompts/camiones/interpretar/v2.md`): reglas de las correcciones (una operación por cambio,
   referencia, valor anterior solo si se menciona, faltantes) y ejemplos de corrección múltiple y cancelación. v1 no
   se edita. Schema sin cambios (v2).
10. **Historial y notificaciones** (RN-3.14): una fila por campo con la versión resultante, actor, canal, mensaje
    original (con las respuestas) o «Panel: <motivo>»; una sola difusión por suscriptor (`viaje.correccion` o
    `viaje.cancelacion`, dedupe `viaje:<id>:v<versión>`), al fundo nuevo y al anterior si cambió; el autor recibe el
    resultado (WhatsApp) y no la difusión. Cambiar hora, fundo o destino recalcula ruta y primer control.
11. **Panel** (`ViajeResource`): lista de los fundos con `viaje.ver`, `viaje.corregir` o `viaje.cancelar`;
    corrección del viaje (solo lo que cambió, motivo obligatorio, versión del formulario como base), lotes (editar,
    agregar, eliminar) y cancelación con motivo. Sin ventana de 48 h (RN-3.10). Se audita en `core.audit_log`.
12. **Plantillas por defecto** (migración 006): `operacion.confirmar`, `viaje.correccion` y `viaje.cancelacion`.

13. **Endurecimiento (revisión qa-seguridad)**: toda operación actualiza el viaje (sube la versión aunque solo cambie
    el código o la variedad de un lote); la ventana se cuenta desde la salida o el registro, lo que sea antes, y por
    WhatsApp la salida no se mueve más atrás que la ventana; al confirmar se revalidan permiso, estado, ventana y placa;
    los candidatos se filtran por permiso; un texto libre respondido en una conversación siempre se confirma; una
    orden `CORREGIR`/`CANCELAR` o un texto que no responde se trata como mensaje nuevo.

## Consecuencias
- Al cambiar fundo o destino de un viaje cerrado sin ruta activa entre ellos, `ruta_id` queda vacío (aceptado).
- Corregir por WhatsApp un viaje de más de 48 h solo es posible en el panel.
- Las respuestas de una conversación que no encajan se vuelven a preguntar; todavía no se manda la respuesta compleja
  a la IA con el borrador (RN-4.4): queda para cuando la evaluación en `live` (3.9) muestre que hace falta.
- El seguimiento programado (3.7) debe respetar `CANCELADO` (sin `proximo_seguimiento_en`).
- La migración 006 debe aplicarse en la BD del proyecto (con respaldo previo y autorización).
