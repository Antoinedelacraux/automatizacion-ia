# ADR-006 — Reglas de negocio en funciones SQL; parser y render en JS dentro de n8n

Fecha: 2026-12-09 · Estado: **Reemplazada por [ADR-007](007-backend-api-y-panel.md)** (nunca se implementó)

## Qué proponía
Reglas transaccionales en funciones PL/pgSQL; parser, verificación de evidencia y render en módulos JS incrustados
en nodos Code de n8n.

## Motivo del reemplazo
Con el panel web, las mismas reglas tienen que servir a n8n y al panel. Repartidas entre nodos de n8n y PL/pgSQL se
duplicarían o serían difíciles de probar y mantener. Las reglas pasan a un backend centralizado; PostgreSQL conserva
la integridad (restricciones, bloqueo por versión, disparadores de totales).
