# ADR-003 — Modelo de IA: Claude Haiku 5.5 sin thinking y con salida estructurada

Fecha: 2026-12-09 · Estado: **Aceptada** (2026-12-09; se confirma con la evaluación de la fase IA real)

## Contexto
La IA interpreta mensajes cortos: registros de salida en formato libre y operaciones en lenguaje natural
(correcciones múltiples, cancelaciones). El presupuesto máximo es de USD 20 al mes.

## Decisión
- `claude-haiku-5-5` (USD 0,10 / 0,50 por millón de tokens), thinking desactivado y `max_tokens` 1 000.
- Salida estructurada con el JSON Schema de `Interpretacion`; prompt de sistema estable y cacheable; una llamada por
  mensaje entrante.
- Escalado a `claude-sonnet-5-5` solo si la evaluación muestra fallos que Haiku no resuelve, y solo para esos casos.
- Costo estimado: ≈ USD 0,30 al mes (escenario realista); peor caso ≈ USD 0,85 al mes
  ([ia/modelo-costos.md](../ia/modelo-costos.md)).

## Alternativas
- Sonnet 5.5: unas 20 veces más caro por llamada, sin necesidad demostrada.
- Modelo local: ahorro menor de USD 1 al mes, menor precisión y más operación.

## Consecuencias
- Verificar que Haiku 5.5 soporta la salida estructurada (Models API) antes de activar `AI_MODE=live`.
- Los precios se guardan como parámetros (`ia.precios`) para calcular el costo de cada llamada.
