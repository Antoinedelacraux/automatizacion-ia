# Modelo de datos (v2)

Estado: **propuesta para revisión**. DDL completa y validada en un PostgreSQL desechable:
[sql/002_control_camiones.propuesta.sql](sql/002_control_camiones.propuesta.sql). **No** está en `db/migrations/`
hasta aprobar la fase 1.

## 1. Esquemas
| Esquema | Contenido | Escribe |
|---|---|---|
| `iam` | Personas, identidades (número/LID), roles, permisos, excepciones por persona | Backend (panel) |
| `transporte` | Fundos, destinos, rutas, variedades, vehículos, conductores, viajes, lotes, operaciones, historial, evidencias | Backend |
| `notif` | Tipos de notificación, variables, plantillas y versiones, suscripciones, cola de salida | Backend |
| `ia` | Catálogo de intenciones y registro de llamadas (tokens, costo, caché) | Backend |
| `config` | Definiciones y valores de parámetros con alcance | Backend (panel) |
| `core` | Mensajes entrantes, conversaciones, auditoría, errores, ejecuciones de tareas (+ tablas de la 001 sin uso) | Backend |
| `reporting` | Vistas sin teléfonos para Power BI | — (solo lectura, usuario `bi_reader`) |
| `panel` | Usuarios del panel, sesiones (Laravel) | Laravel |
| `n8n` | Datos internos de n8n | n8n |

## 2. Entidades principales
```
iam.personas 1─* iam.identidades            iam.roles *─* iam.permisos (rol_permisos)
iam.personas 1─* iam.persona_roles (rol, fundo|todos)
iam.personas 1─* iam.persona_permisos (permitir|denegar, fundo|todos)
iam.personas 1─0..1 transporte.conductores (licencia)

transporte.fundos 1─* transporte.rutas *─1 transporte.destinos
transporte.viajes *─1 fundo, destino, ruta, vehículo, conductor
transporte.viajes 1─* viaje_lotes (baja lógica)      transporte.viajes 1─* viaje_historial (una fila por campo)
transporte.viajes 1─* operaciones (plan aplicado)    transporte.viajes 1─* evidencias (o evidencia sin viaje)

notif.tipos 1─* notif.variables     notif.tipos 1─* notif.plantillas 1─* plantilla_versiones
iam.personas 1─* notif.suscripciones (tipo, fundo|todos)     notif.mensajes_salida (cola, dedupe)
config.definiciones 1─* config.parametros (global | fundo | destino | ruta)
```

## 3. Decisiones de modelado
| Tema | Decisión |
|---|---|
| Identificador del viaje | UUID inmutable + código legible `PRC-AAMMDD-NNN`; ninguno depende de la placa |
| Estados | 5 estados con restricciones: confirmada ⇒ hay hora; cierre automático ⇒ no hay hora; llegada ≥ salida |
| Totales | Disparador sobre `viaje_lotes`: siempre consistentes, escriba quien escriba |
| Tiempo de traslado | Columna generada desde `llegada_en`; `NULL` si no hay evidencia |
| Lotes eliminados | Baja lógica (`eliminado`): el historial y las notificaciones pueden mostrarlos |
| Historial | Una fila por campo cambiado con actor, canal, mensaje (id y copia del texto), antes, después y operación |
| Operaciones | `transporte.operaciones` guarda el plan validado, su estado y resultado; `UNIQUE(mensaje_id)` evita aplicar dos veces |
| Concurrencia | `version` del viaje, incrementada por un disparador en cada cambio: una operación se aplica solo si la versión no cambió desde que se propuso |
| Un viaje abierto por vehículo | Índice único parcial: evita la carrera de dos salidas simultáneas de la misma placa |
| Código del viaje | Correlativo por fundo y fecha en `transporte.contadores_viaje` (`UPDATE … RETURNING`) |
| Varios viajes por placa | Sin unicidad por placa; índice por vehículo y fecha |
| Evidencias | Archivo en volumen, metadatos y SHA-256 en BD; la evidencia puede existir sin viaje |
| Permisos | Rol con alcance + excepciones por persona; regla: denegar > permitir > rol |
| Suscripciones | Por persona, tipo y fundo (o todos); el permiso `notif.*` filtra lo que puede recibir |
| Plantillas | Versiones inmutables; la plantilla apunta a su versión publicada; cada mensaje guarda la versión usada |
| Parámetros | Definición (tipo, rango, alcances) + valores; función `config.valor()` resuelve el más específico |
| Cola | `notif.mensajes_salida` con `dedupe_key` UNIQUE, `programado_para` (horario), estados `reintentar` / `fallido` (final) / `incierto` (sin resultado, no se reenvía solo) |
| Llamadas a la IA | Estado por llamada y un solo resultado por pedido; única por mensaje e intento |
| Mensajes entrantes | Hash del texto para detectar reenvíos de la misma persona en 10 min |
| Caché de IA | Índice único por (propósito, hash de entrada, versión de prompt, versión de schema) en llamadas válidas |
| Tablas de la 001 | Quedan sin uso; no se borran sin tu autorización |

## 4. Datos iniciales incluidos en la migración
Roles (5), permisos (29) y matriz por defecto, tipos de notificación (14), variables por tipo, plantilla de salida
con el formato acordado, suscripciones sugeridas por rol, catálogo de intenciones y 29 definiciones de parámetros con
sus valores por defecto. Personas, números y catálogos de fundos **no** van en la migración: son fixtures ficticios
para pruebas y luego se cargan desde el panel.

## 5. Valores por defecto de los parámetros principales
| Parámetro | Defecto | Alcance |
|---|---|---|
| Tiempo estimado sin ruta | 180 min | global, fundo, destino (la ruta tiene su propio tiempo) |
| Tolerancia antes de `LLEGADA_PENDIENTE` | 30 min | hasta ruta |
| Recordatorios: intervalo / máximo | 30 min / 3 | hasta ruta |
| Alerta a responsables | 60 min en `LLEGADA_PENDIENTE` | hasta ruta |
| Cierre automático | 12 h desde la salida | hasta ruta |
| Evidencia tardía aceptada | 72 h después del cierre | global, fundo |
| Ventana de corrección por WhatsApp | 48 h desde la salida | global, fundo |
| Confirmación de operaciones | si vino de la IA, si son varias o si es destructiva | global |
| Cola: intervalo / variación / lote / reintentos | 4 s / 2 s / 10 / 3 (30 s, 2 min, 10 min) | global |
| Horario de envío (tipos que lo respetan) | 06:00–21:00 | global, fundo |
| Consolidado diario | 20:00 (desactivado al inicio) | global |
| IA: tope mensual / diario | USD 20 / USD 1 | global |

## 6. Roles de base de datos
| Rol | Uso | Acceso |
|---|---|---|
| Administrador (`POSTGRES_USER`) | Migraciones y respaldos | Todo |
| `app` | Backend y panel (fase 3.2) | Lee, inserta y actualiza el negocio; `DELETE` solo en configuración editable (permisos, suscripciones, parámetros), conversaciones y tablas con purga por retención; crea tablas solo en `panel`; auditoría e historial de solo inserción; sin acceso a `n8n` ni a las tablas de la 001 |
| `bi_reader` | Power BI | Solo lee `reporting` (sin teléfonos ni licencias) |
| `n8n_app` (propuesto) | n8n | Solo su esquema `n8n` ([propuesta](sql/usuario_n8n.propuesta.sql), pendiente de autorización) |

Solo los roles explícitos pueden conectarse a la BD (migración 003 quita `CONNECT` y `TEMPORARY` a `PUBLIC`). Los
roles se crean sin inicio de sesión; `scripts/db-activar-usuarios.sh` los activa con las contraseñas de `.env`
([operación](base-datos-operacion.md)).

## 7. Retención
| Dato | Plazo |
|---|---|
| Payload crudo de mensajes entrantes | 90 días (el texto queda copiado en el historial) |
| Fotos | 12 meses |
| Viajes, lotes, historial, operaciones, auditoría | Sin límite |
| Cola de salida | 180 días |
| Llamadas a la IA | 12 meses |
| Copia del mensaje en el historial de un viaje | Sin límite (es la prueba de auditoría pedida); se revisa en D-16 |
