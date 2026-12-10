# Decisiones pendientes

Actualizado: 2026-12-10 (D-11b, D-12 y D-17 resueltas). El 2026-12-09 aprobaste la arquitectura v2 (fase 3.0) con los valores por defecto de D-01 a D-18.
Quedan abiertas solo las que dependen de un momento posterior.

## Abiertas
| # | Decisión | Cuándo | Propuesta |
|---|---|---|---|
| D-19 | ¿n8n pasa a un usuario de BD propio (`n8n_app`), sin acceso al negocio? | Cuando lo autorices; requiere reiniciar n8n y una contraseña nueva en `.env` | Sí, antes del piloto ([propuesta probada](sql/usuario_n8n.propuesta.sql)) |

## Resueltas el 2026-12-10
| # | Decisión | Resolución |
|---|---|---|
| D-11b | Campos extra del Excel (guía de remisión, número de viaje, capacidad, peso, horas de cosecha) | **No**: se registra solo lo de la plantilla del mensaje de salida, que ya está modelado |
| D-12 | Hosting de producción | **Esta PC** por ahora (también para el piloto). Alternativa futura: el VPS propio (Ferozo, DonWeb); la arquitectura no cambia |
| D-17 | Repositorio remoto | **GitHub privado** en la cuenta del usuario: [Antoinedelacraux/automatizacion-ia](https://github.com/Antoinedelacraux/automatizacion-ia) (desde el 2026-12-10; autor de los commits con el correo personal); se sube todo el historial, sin `.env` ni secretos |

## Aprobadas el 2026-12-09 (fase 3.0)
| # | Decisión | Resolución |
|---|---|---|
| D-01 | Tecnología del backend y del panel | **Laravel + Filament** ([ADR-007](adr/007-backend-api-y-panel.md)) |
| D-02 | Reglas de lectura del mensaje (P1) | Variedad heredada del lote anterior; ganchos y cobertores del camión; hora de 24 h |
| D-03 | Chat del registrador (P3) | Chat directo con el bot |
| D-04 | Quién corrige (P4) | Cualquier persona con `viaje.corregir` sobre el fundo |
| D-05 | Confirmación antes de aplicar operaciones | Si vino de la IA, son varias o es destructiva; siempre para sumas y restas (parámetro editable) |
| D-06 | Ventana para corregir por WhatsApp (P5) | 48 h desde la salida; después, solo desde el panel |
| D-07 | Catálogo oficial de lotes por fundo (P7) | No en esta versión: el lote es texto normalizado |
| D-08 | Mensajes de números no registrados (P9) | Silencio y registro para revisión |
| D-09 | Nueva salida de una placa con viaje abierto | Cerrar el anterior como `CERRADO_AUTOMATICAMENTE` (motivo "nueva salida"), sin hora de llegada, con alerta |
| D-10 | Acceso al panel | Solo esta PC durante el desarrollo; VPN privada para el piloto |
| D-11 | Convivencia con el Excel, Power BI y la PWA | En paralelo durante el piloto; luego Power BI lee `reporting.viaje_lotes` y se decide la PWA (campos extra: D-11b) |
| D-13 | Gateway y número de WhatsApp (D4, D5, P10) | Evolution con un número dedicado nuevo, nunca el corporativo; canal abstracto para migrar |
| D-14 | Tiempos de seguimiento iniciales | Tolerancia 30 min; 3 recordatorios cada 30 min; alerta a 60 min; cierre a 12 h de la salida (editables por ruta) |
| D-15 | Hora de llegada | Hora de envío de la primera foto según WhatsApp; no confiable si llegó con más de 10 min de retraso |
| D-16 | Retención y privacidad (P11) | Mensajes crudos 90 días; fotos 12 meses; cola 180 días; llamadas a la IA 12 meses; viajes e historial sin límite. Power BI ve el nombre del conductor, no su licencia ni teléfonos |
| D-18 | ¿El registrador puede cancelar viajes? | Sí, con motivo y confirmación (permiso `viaje.cancelar`, editable) |

## Resueltas antes
| # | Decisión | Resolución |
|---|---|---|
| D1 | Runtime de contenedores | Docker Engine en WSL2 ([ADR-001](adr/001-docker-engine-en-wsl2.md)) |
| D2 | Ubicación del proyecto | `Documents\Projects\automatizacion-ia` |
| D6 | Modelo de IA | Haiku 5.5, escalar por evidencia ([ADR-003](adr/003-modelo-ia-haiku.md)) |
| D7 | Presupuesto de IA | USD 20/mes provisional, sin gastos sin autorización; topes en BD |
| D8 | Primer caso de uso | Control de camiones |
| D10 (antigua) | Redis | Solo cuando haga falta ([ADR-004](adr/004-cola-outbox-postgres.md)) |
| P2 | Viaje activo | Reemplazada por la máquina de estados ([ADR-011](adr/011-estados-y-seguimiento.md)) |
| P6 | Agregar o quitar lotes | Ahora es requerimiento |
| P8 | ¿Conductores reciben salidas? | Se configura por suscripción; por defecto no |
