# ADR-002 — Procesamiento híbrido: parser determinista primero, IA como respaldo

Fecha: 2026-12-09 · Estado: **Aceptada** (2026-12-09, fase 3.0)

## Contexto
Los mensajes de salida siguen un formato de etiquetas casi fijo, con errores ocasionales; las operaciones en lenguaje natural son más libres. Hay que minimizar costo y
latencia y garantizar que no se inventen datos.

## Decisión
1. Clasificación por reglas (etiquetas de salida, `CORREGIR …`, `CANCELAR …`, respuestas sí/no/número, saludos cortos).
2. Parser determinista **en el backend** ([ADR-007](007-backend-api-y-panel.md)) que tolera errores leves (etiquetas con distancia de edición ≤ 2, separadores variados,
   placa y fecha en varios formatos) y lotes ilimitados.
3. Se llama a la IA **solo** si quedan líneas desconocidas, faltan campos obligatorios que podrían estar escritos de
   otra forma, o la intención no es clara.
4. El parser y la IA producen el **mismo contrato** (`Interpretacion`), validado con JSON Schema y verificación de
   evidencia.

## Alternativas
- Solo IA: más simple, pero costo y latencia por cada mensaje y más superficie de error.
- Solo parser: falla con mensajes libres y no interpreta correcciones redactadas.

## Consecuencias
- Se espera que más del 80 % de los registros de salida se procesen sin IA; las operaciones en lenguaje natural usarán IA con frecuencia (costo estimado en [ia/modelo-costos.md](../ia/modelo-costos.md)).
- El parser requiere pruebas unitarias exhaustivas y mantenimiento de alias en los catálogos.
