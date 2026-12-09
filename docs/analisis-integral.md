# Análisis integral de requerimientos (v2)

Fecha: 2026-12-09 · Estado: **para revisión**. Une los requerimientos de la Fase 3 con su ampliación (operaciones en
lenguaje natural, llegadas con fotos, seguimiento y cierre automático, panel web, escalabilidad). Los requerimientos
numerados están en [requerimientos/funcionales.md](requerimientos/funcionales.md) y
[requerimientos/no-funcionales.md](requerimientos/no-funcionales.md).

## 1. Entorno existente relevante (inspección de solo lectura)
| Elemento | Hallazgo | Implicancia |
|---|---|---|
| Plataforma del proyecto | n8n 3.5.5 y PostgreSQL 16 en Docker (WSL2); solo `ap__hola_mundo`; BD `core` vacía | Base lista; nada que migrar dentro del proyecto |
| Proceso actual de salidas | Libro Excel en SharePoint ("Salida de Camiones") → informe Power BI "Salida de camiones visores" | Hay datos históricos y usuarios acostumbrados a ese informe. Campos que hoy no tenemos: guía de remisión, capacidad de la unidad, número de viaje, proyección, peso, horas de cosecha |
| App "Camiones" (`project_camion`) | PWA Vue 3 + PrimeVue + Supabase (nube), desplegada en Vercel. Tabla `viajes` **una fila por lote** con `numero_viaje`, `planta`, `pallets`, `salida_at`, `llegada_at`, `estado`. Usuarios con rol y fundos | Segundo origen de datos. Si el nuevo sistema es la fuente oficial, hay que decidir si la PWA y Power BI se alimentan de él o se retiran (decisión **D-11**) |
| Conocimiento del equipo | 3 proyectos Laravel 11 (PHP 8.3), 1 PWA Vue 3 + PrimeVue + TypeScript; Node 24 instalado | La tecnología del backend y del panel debe ser una que el equipo ya mantenga ([ADR-007](adr/007-backend-api-y-panel.md)) |
| Puertos | 8090 libre (candidato para el panel); se mantienen los reservados 5678, 5433, 6380, 8081 | El panel no toca los servidores PHP locales (8000/8010) |

## 2. Inconsistencias detectadas y cómo se resuelven
| # | Inconsistencia | Resolución propuesta |
|---|---|---|
| I-01 | Estados v1 (`EN_TRANSITO/LLEGADO/CERRADO/CANCELADO`) frente a los 5 estados pedidos | Máquina de estados nueva: `EN_TRANSITO → LLEGADA_PENDIENTE → LLEGADA_CONFIRMADA / CERRADO_AUTOMATICAMENTE`, y `CANCELADO` ([ADR-011](adr/011-estados-y-seguimiento.md)) |
| I-02 | "Viaje activo = 24 h en tránsito" (P2) | Activo = `EN_TRANSITO` o `LLEGADA_PENDIENTE`. Los tiempos los fija la ruta, no una ventana fija |
| I-03 | v1 decía "las correcciones no agregan ni quitan lotes" (P6) | Ahora sí: agregar, eliminar y sumar o restar cantidades son operaciones soportadas |
| I-04 | v1: correcciones con un comando estricto (`CORREGIR …`) | El lenguaje natural es el modo principal; el comando estricto sigue funcionando sin IA |
| I-05 | v1: destinatarios por regla de rol; ahora: preferencias por usuario | Suscripciones por persona (tipo × fundo), con plantillas de suscripción por rol para el alta rápida. El rol limita a qué puede suscribirse cada persona |
| I-06 | v1: parámetros globales en `core.settings`; ahora: por fundo, destino o ruta | Parámetros con alcance y resolución de lo más específico a lo general ([ADR-012](adr/012-parametros-con-alcance.md)) |
| I-07 | v1 (ADR-006): reglas en funciones SQL y parser JS dentro de n8n; ahora: panel y n8n deben aplicar las mismas reglas | **API backend centralizada**: n8n y el panel llaman a los mismos servicios; PostgreSQL garantiza la integridad ([ADR-007](adr/007-backend-api-y-panel.md)); ADR-006 queda reemplazado |
| I-08 | El conductor llega como texto libre en el mensaje de salida, pero la foto de llegada se asocia por el número del conductor | El viaje se vincula a un conductor del catálogo por **licencia**; ese conductor se vincula a una persona con su número. Sin ese vínculo la foto no se asocia sola: queda para asignación manual |
| I-09 | "Registrar la llegada" y "cerrar el viaje" parecen dos pasos | `LLEGADA_CONFIRMADA` es un estado final: la llegada cierra el viaje |
| I-10 | "Horarios de envío" frente a notificaciones en tiempo real | El horario se configura por tipo de notificación: las salidas y llegadas salen al momento; recordatorios, alertas y consolidados respetan su horario |
| I-11 | Plantillas por rol frente a preferencias por usuario | Precedencia de plantilla: audiencia específica (rol) → plantilla general del tipo. La preferencia decide **si** recibe; la plantilla, **cómo** lo recibe |
| I-12 | "Envíos de prueba" frente a la regla de no enviar mensajes reales | El envío de prueba solo va a personas `es_prueba` y obedece `WHATSAPP_MODE` (en `dry_run` queda simulado) |
| I-13 | "PostgreSQL es la fuente oficial", pero hoy existen el Excel y Supabase | Decisión **D-11**: propuesta, vistas `reporting.*` para Power BI y sincronización o retiro de la PWA tras el piloto |
| I-14 | Nombres distintos: `pallets`/`planta` (PWA) frente a `parihuelas`/`destino` | Se usa el vocabulario del mensaje (parihuelas, destino); las vistas de reportes pueden exponer alias |
| I-15 | Existe la notificación "Cancelaciones", pero no la operación de cancelar | Nueva intención `cancelar_viaje`, con permiso propio y confirmación obligatoria |
| I-16 | "Calcular tiempo de traslado" cuando el viaje se cierra sin foto | Sin evidencia no hay hora de llegada ni tiempo de traslado (`NULL`); los reportes lo distinguen |
| I-17 | "Agrega 20 jabas": el valor final (p. ej. 120) no aparece en el texto | La IA devuelve la **operación** (suma 20); el resultado lo calcula el backend. La verificación de evidencia se aplica al 20 |
| I-18 | La placa se puede corregir, pero era la clave para encontrar el viaje | Cada viaje tiene un UUID inmutable y un código legible (`PRC-261128-007`) que no depende de la placa |
| I-19 | Las correcciones desde el panel deben auditarse igual que las de WhatsApp | Un único ejecutor de operaciones en el backend; cambia solo el canal (`whatsapp` / `panel`) |
| I-20 | La misma placa puede hacer varios viajes por día | No hay restricción de unicidad por placa; si se registra una salida con un viaje anterior abierto, el anterior se cierra automáticamente **sin** llegada confirmada (D-09) |

## 3. Riesgos
| # | Riesgo | Impacto | Mitigación |
|---|---|---|---|
| R-01 | Bloqueo del número por WhatsApp (Evolution no es oficial); los recordatorios aumentan el volumen | Alto | Número dedicado, destinatarios internos con consentimiento, cola con ritmo e intervalos, tope diario de recordatorios, horario de envío; canal abstracto para migrar a la API oficial de Meta |
| R-02 | La IA interpreta mal una edición múltiple | Alto | Plan de operaciones validado por el backend, verificación de evidencia y **confirmación del usuario** antes de aplicar lo interpretado por IA (D-05) |
| R-03 | Corrección aplicada al viaje equivocado | Alto | Resolución determinista de la referencia; ante 0 o más de 1 candidato no se modifica nada; bloqueo optimista por versión |
| R-04 | Foto asociada al viaje equivocado | Alto | Solo se asocia sola si hay exactamente un viaje pendiente del conductor; si no, se pregunta o queda para asignación manual; nunca a un viaje cerrado automáticamente sin regularización |
| R-05 | Alcance grande (panel, fotos, seguimiento, IA) | Alto | Fases pequeñas con aprobación; el panel se construye por módulos; cada fase entrega algo usable |
| R-06 | Conductores sin número registrado | Medio | Alta de conductores en el panel; el monitor muestra viajes sin conductor vinculado; los viajes cierran por tiempo |
| R-07 | Crecimiento del disco por fotos | Medio | Límite de tamaño, compresión opcional, retención configurable y respaldo separado |
| R-08 | Datos personales (teléfonos, fotos) — Ley 29733 | Medio | Acceso por permisos, URLs firmadas, retención, registro de consultas de fotos, aviso de privacidad a los usuarios |
| R-09 | Panel accesible fuera de la PC (móviles) | Medio | Decisión D-10: LAN, VPN (Tailscale) o publicación con TLS. Por defecto solo `127.0.0.1` hasta decidir |
| R-10 | Dos fuentes de verdad (Excel/Supabase y el nuevo sistema) durante la transición | Medio | Periodo de convivencia definido y vistas de reportes; D-11 |
| R-11 | Más componentes que operar (backend y panel) | Medio | Un solo contenedor para backend + panel, sin colas propias; n8n sigue siendo el programador de tareas |
| R-12 | PC de escritorio como servidor | Medio | Arranque automático, recuperación de mensajes perdidos, respaldos diarios; evaluar un VPS para producción (D-12) |
| R-13 | Plantilla mal editada rompe los mensajes | Bajo | Validación de variables, vista previa con datos reales, versiones y restauración, envío de prueba |

## 4. Dependencias
```
Modelo de datos ─► Backend API ─┬─► Ingesta WhatsApp + registro de salida ─► Correcciones en lenguaje natural
                                ├─► Motor de plantillas + cola de salida ──► Editor de plantillas (panel)
                                ├─► Panel: usuarios, permisos, catálogos, parámetros, suscripciones
                                └─► Seguimiento programado ─► Llegadas con fotos ─► Regularización
IA real (autorización) ── independiente, se evalúa con el set de pruebas
Evolution real (autorización) ── necesaria para fotos reales y para cualquier envío real
```
- Las llegadas con fotos dependen de que los conductores estén registrados con su número (panel de usuarios).
- El seguimiento depende de los tiempos por ruta (panel de parámetros).
- Las notificaciones personalizadas dependen de las suscripciones y del motor de plantillas.

## 5. Componentes reutilizables
| Componente | Lo usan |
|---|---|
| Ejecutor de operaciones (valida, aplica en transacción, audita, recalcula, notifica) | Correcciones por WhatsApp, correcciones del panel, cancelaciones, regularizaciones |
| Resolución de la referencia al viaje (placa, código, contexto de conversación, conductor) | Correcciones, cancelaciones, fotos de llegada |
| Conversación corta (estado + borrador + pregunta pendiente) | Datos faltantes, ambigüedades, confirmaciones, elección entre viajes |
| Motor de plantillas + cola de salida | Todas las notificaciones, confirmaciones, preguntas y envíos de prueba |
| Parámetros con alcance | Seguimiento, horarios, reintentos, presupuesto de IA, automatizaciones activables |
| Interpretación (parser + IA con caché, presupuesto y evidencia) | Todas las intenciones de lenguaje natural, actuales y futuras |
| Tarea programada genérica (n8n llama a un endpoint idempotente) | Seguimiento, consolidado diario, monitor de presupuesto, mantenimiento |

## 6. Decisiones pendientes
Están en [decisiones-pendientes.md](decisiones-pendientes.md), cada una con una propuesta por defecto.
