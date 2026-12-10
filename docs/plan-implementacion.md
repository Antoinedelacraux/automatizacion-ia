# Plan de implementación por fases (v2)

Cada fase termina con sus criterios de aceptación cumplidos, la documentación actualizada, la revisión del agente
`qa-seguridad`, un commit y **tu aprobación explícita** antes de empezar la siguiente. Hasta la fase 3.8 todo usa
datos ficticios, `AI_MODE=mock` y `WHATSAPP_MODE=dry_run`: **costo USD 0 y ningún mensaje real**.

## Resumen
| Fase | Estado | Objetivo |
|---|---|---|
| 1. Diagnóstico y base | ✅ | Inspección, estructura, reglas, arquitectura inicial |
| 2. Infraestructura local | ✅ | Docker en WSL2, PostgreSQL, n8n, MCP, Git |
| **3. Control de camiones** | ✅ 3.0, 3.1 y 3.2 completas (2026-12-09); 3.3 implementada (falta crear sus workflows en n8n); 3.4, 3.5 y 3.6 implementadas (2026-12-09); 3.7 implementada (2026-12-10) | Sistema integral: registro, operaciones en lenguaje natural, llegadas, seguimiento, panel |
| 4. Producción y hosting | Pendiente | Hosting definitivo, respaldos, exposición segura, monitoreo externo (D-12) |

## Fase 3 — subfases
| Fase | Objetivo | Entregables | Aceptación (ver [plan-pruebas.md](plan-pruebas.md)) | Requiere autorización |
|---|---|---|---|---|
| **3.0** | Aprobar la arquitectura v2 | Respuestas a [decisiones-pendientes.md](decisiones-pendientes.md) | Documentación aprobada | — |
| **3.1** ✅ | Base de datos | Migraciones 002 y 003 en `db/migrations/`; usuarios `app` y `bi_reader`; fixtures ficticios; pruebas SQL de integridad | CA-B01–B06 | Autorizada y aplicada el 2026-12-09 |
| **3.2** ✅ | Backend base | Contenedor `app` (Laravel + Filament, puerto 127.0.0.1:8090); acceso al panel; API interna con token; servicios de identidad y permisos, parámetros, motor de plantillas y cola; pruebas automatizadas | CA-K01–K08 | **Sí**: nuevo contenedor y descarga de dependencias de Composer |
| **3.3** 🟡 | Registro de salida de punta a punta (simulado) | Parser y registro en el backend; `ap__wa_entrada`, `ap__ia_interpretar` (mock), `ap__cola_despachar` (dry_run), `ap__error_handler`; webhook probado con payloads ficticios de Evolution | CA-S01–S12 | — |
| **3.4** 🟡 | Panel I: administración | Personas, números, roles, permisos, suscripciones, catálogos (fundos, destinos, rutas, variedades, vehículos, conductores), parámetros | CA-P01–P11 | ADR-015; falta la revisión visual de CA-P10 |
| **3.5** 🟡 | Panel II: plantillas | Editor con validación, vista previa, versiones y restauración, envío de prueba (simulado) | CA-T01–T08 | ADR-016; falta la revisión visual en el navegador |
| **3.6** ✅ | Operaciones en lenguaje natural (confirmación de registros de la IA: ADR-022, migración 011 aplicada) | Catálogo de intenciones, prompt v2 y schema v2, ejecutor de operaciones, resolución de referencias, conversaciones, confirmación, cancelación, correcciones desde el panel; set de evaluación con respuestas simuladas | CA-N01–N19 | ADR-017 (commit 57bd64e); falta la revisión visual |
| **3.7** 🟡 | Llegadas y seguimiento | Evidencias, asociación al viaje, `ap__medio_descargar`, tarea de seguimiento, recordatorios, alertas, cierre automático, regularización en el panel | CA-L01–L10, CA-G01–G09 | ADR-018 (commit c581ed9); migraciones 006 y 007 aplicadas; retención de fotos: ADR-023, migración 012 aplicada; falta crear los workflows en n8n (credenciales) |
| **3.8** 🟡 | Monitor y reportes | Monitor de viajes, evidencias, mensajería, IA y sistema; consolidado diario; vistas `reporting` y usuario `bi_reader` | CA-M01–M07 | ADR-019 (commit 30281dc); migración 008 aplicada; falta crear el workflow en n8n |
| **3.9** | IA real acotada | Credencial de Anthropic en n8n; evaluación ≈ 150 llamadas con Haiku (≈ USD 0,07); informe; decisión de modelo | CA-I01–I05 | **Sí**: clave, presupuesto y ejecución |
| **3.10** 🟡 | Evolution API real | Contenedor (versión fijada), instancia, vinculación del número de prueba, recepción de texto e imagen, verificación de LID | CA-W01–W05 | ADR-020; implementada y probada con Evolution desechable; commit 3e6ad1f; migración 009 aplicada; falta tu puesta en marcha (BD, contenedor, credenciales, workflows, vincular el número) y la verificación real ([evolution-operacion.md](evolution-operacion.md)). Tareas de mantenimiento y presupuesto (ADR-021) implementadas; migración 010 aplicada |
| **3.11** | Envío controlado | `WHATSAPP_MODE=allowlist`: envíos reales solo a personas de prueba | CA-W06–W08 | **Sí**: primer envío real |
| **3.12** | Piloto | Panel expuesto según D-10; respaldos verificados; 1 fundo, 1 registrador, 2 conductores, 2 destinatarios internos durante 2 semanas; ajustes; luego `live` | CA-X01–X05 | **Sí**: pasar a producción |

## Dependencias y orden
```
3.0 → 3.1 → 3.2 → 3.3 ─┬→ 3.4 → 3.5 ─┐
                       └→ 3.6 ────────┼→ 3.7 → 3.8 ─┐
                                      │              ├→ 3.11 → 3.12
3.9 (después de 3.6) ─────────────────┘   3.10 (después de 3.3) ┘
```
- 3.4 y 3.6 pueden avanzar en paralelo tras 3.3; 3.7 necesita conductores (3.4) y el ejecutor (3.6).
- 3.9 y 3.10 son independientes entre sí y requieren tu autorización.

## Criterios de "listo" de cualquier fase
- Pruebas de la fase en verde y criterios de aceptación cumplidos.
- Revisión `qa-seguridad` sin hallazgos críticos; sin secretos en Git; sin envíos reales ni costos no aprobados.
- Documentación y [estado-actual.md](estado-actual.md) actualizados; decisiones nuevas como ADR.

## Historial de las fases 1 y 2
- Docker Engine 29.10.1 + Compose 5.8.1 en WSL2 Ubuntu 24.04 (D:), WSL siempre activo ([ADR-001](adr/001-docker-engine-en-wsl2.md)).
- PostgreSQL 16.16 y n8n 3.5.5 en `127.0.0.1`; esquemas `core` (migración 001) y `n8n`.
- MCP de n8n activo; `ap__hola_mundo` probado. Proyecto en `Documents\Projects\automatizacion-ia` con Git.
