# ADR-010 — La IA propone un plan de operaciones; el backend lo valida y lo ejecuta

Fecha: 2026-12-09 · Estado: **Aceptada** (2026-12-09, fase 3.0)

## Contexto
El registrador debe poder escribir libremente ("cambia la placa B67-908 por B67-910, coloca 350 jabas en el lote H5 y
cambia la hora a las 09:15"). La IA no puede tocar la BD ni generar SQL, y un error de interpretación puede alterar
datos reales.

## Decisión
1. La IA (o el parser, si reconoce el formato) devuelve una **`Interpretacion`**: intención, referencia al viaje y una
   lista de **operaciones tipadas** de un vocabulario cerrado:
   `fijar_campo`, `fijar_campo_lote`, `ajustar_cantidad_lote` (suma o resta), `agregar_lote`, `eliminar_lote`,
   `cancelar_viaje`. Más `faltantes` y `ambiguedades`.
2. El backend, por cada operación: comprueba que el campo sea editable, convierte y valida el valor, resuelve
   catálogos, verifica la evidencia en el texto, comprueba permisos y estado del viaje, y compara el valor anterior
   mencionado (si lo hay) con el de la BD.
3. **Confirmación**: si la interpretación vino de la IA, si hay más de una operación o si alguna es destructiva
   (eliminar lote, cancelar), el sistema muestra el resumen y espera "SÍ" (parámetro `operaciones.confirmar`, D-05).
   La confirmación se resuelve sin IA.
4. Se aplican **todas o ninguna** en una transacción, con una fila de historial por campo modificado, totales
   recalculados y una notificación de corrección por suscriptor.
5. Una sola llamada a la IA por mensaje, sin importar cuántas operaciones o destinatarios haya.

## Consecuencias
- Agregar una intención nueva = nuevo tipo de operación en el backend + nueva versión de prompt y schema.
- El mismo ejecutor sirve al panel (que arma las operaciones con formularios, sin IA).
