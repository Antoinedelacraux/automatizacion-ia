# ADR-012 — Parámetros operativos con alcance (global, fundo, destino, ruta)

Fecha: 2026-12-09 · Estado: **Aceptada** (2026-12-09, fase 3.0)

## Contexto
Tiempos de traslado, recordatorios, horarios, intervalos, reintentos, automatizaciones y topes de IA deben editarse
en el panel y pueden variar por fundo, destino o ruta. Nada de valores fijos en los workflows.

## Decisión
- `config.definiciones`: clave, tipo (`entero`, `decimal`, `booleano`, `texto`, `hora`, `json`), unidad (min, h, ms,
  USD…), mínimo, máximo, valor por defecto, alcances permitidos y descripción. El backend valida tipo, rango y alcance
  al guardar. El panel genera el formulario a partir de esta tabla.
- `config.parametros`: valor por clave y alcance (`fundo_id`, `destino_id`, `ruta_id`, todos opcionales).
- Resolución: **ruta → destino → fundo → global → valor por defecto**. Una sola función en el backend (y su
  equivalente SQL para reportes).
- Todo cambio queda en `core.audit_log` con el valor anterior y el nuevo.
- Las automatizaciones se activan o desactivan con parámetros booleanos (`automatizacion.seguimiento.activa`, …) que
  el backend consulta en cada tarea programada.

## Consecuencias
- Agregar un parámetro nuevo es una fila en `config.definiciones`, sin pantalla nueva.
- Sustituye a `core.settings` de la propuesta v1.
