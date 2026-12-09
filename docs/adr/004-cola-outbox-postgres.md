# ADR-004 — Cola de envíos en PostgreSQL (patrón outbox), sin Redis en v1

Fecha: 2026-12-09 · Estado: **Aceptada** (2026-12-09, fase 3.0)

## Contexto
Se envían de 30 a 100 notificaciones por día, con intervalos configurables, reintentos limitados y sin duplicados.

## Decisión
- Tabla `notif.mensajes_salida` con `dedupe_key` UNIQUE, estado, intentos, `proximo_intento`, `bloqueado_hasta`, `programado_para` (horario de envío) y la versión de plantilla usada.
- Los mensajes de un evento de viaje se encolan **en la misma transacción** que lo registra o corrige: no hay viaje
  sin notificación ni notificación de viaje huérfana. Consolidados y alertas del sistema se encolan desde sus tareas.
- El workflow `ap__cola_despachar` (cada 15 s) pide al backend un lote reclamado con `FOR UPDATE SKIP LOCKED`, envía
  con intervalo y variación, e informa cada resultado; el backend aplica la espera de 30 s / 2 min / 10 min hasta 3
  intentos. Intervalos y reintentos son parámetros (`cola.*`).

## Alternativas
- Redis (o el modo cola de n8n): más piezas que operar y respaldar, innecesario para este volumen.
- Enviar directamente desde el workflow: sin reintentos ni control de ritmo, y con riesgo de duplicados.

## Consecuencias
- Un solo almacén transaccional, fácil de auditar y de consultar desde Power BI.
- Se reevaluará Redis si se superan ~10 000 mensajes por día o si n8n pasa al modo cola con varios workers.
