# ADR-011 — Máquina de estados del viaje y seguimiento programado sin ejecuciones abiertas

Fecha: 2026-12-09 · Estado: **Aceptada** (2026-12-09, fase 3.0)

## Contexto
No todos los conductores enviarán la foto de llegada; los viajes no pueden quedar abiertos para siempre y un cierre
automático no es una llegada confirmada.

## Decisión
```
EN_TRANSITO ──(vence tiempo estimado + tolerancia)──► LLEGADA_PENDIENTE ──(vence tiempo máximo)──► CERRADO_AUTOMATICAMENTE
     │                                                     │                                              │
     └────────────(foto válida)───────────────┬────────────┘                         (regularización en el panel)
                                              ▼                                                           │
                                     LLEGADA_CONFIRMADA ◄─────────────────────────────────────────────────┘
EN_TRANSITO / LLEGADA_PENDIENTE ──(cancelación con permiso)──► CANCELADO
```
- Estados finales: `LLEGADA_CONFIRMADA`, `CERRADO_AUTOMATICAMENTE` (salvo regularización) y `CANCELADO`.
- Cada viaje guarda `proximo_seguimiento_en` y `recordatorios_enviados`. La tarea programada (n8n cada 5 min) busca
  los viajes con `proximo_seguimiento_en <= now()` y ejecuta el paso que toca. No hay ejecuciones esperando ni
  conversaciones con IA.
- Cada acción tiene clave de idempotencia (`viaje:<id>:recordatorio:<n>`, `viaje:<id>:alerta_demora`,
  `viaje:<id>:cierre`; formatos en RN-8.4), así que repetir la tarea no duplica nada.
- Todo estado final guarda `cierre_motivo`; la versión del viaje la incrementa un disparador en cada cambio.
- Tiempos por ruta → destino → fundo → global ([ADR-012](012-parametros-con-alcance.md)).
- Una regularización registra quién la hizo, la evidencia usada y si la hora es confiable. Su tiempo de traslado
  queda marcado como **no confiable** por defecto y se excluye de los promedios.

## Consecuencias
- Los reportes distinguen llegada confirmada de cierre automático.
- Nunca se inventa una hora de llegada.
