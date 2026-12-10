# Reglas de negocio

Estado: **para revisión** (v2). Todas se implementan en el backend (servicios de dominio) y se prueban con datos
ficticios; los valores entre paréntesis son parámetros editables desde el panel.

## RN-0 Entrada de mensajes
| ID | Regla |
|---|---|
| RN-0.1 | Duplicado si se repite `(canal, instancia, id del proveedor)` o si la misma persona envía el mismo texto normalizado dentro de 10 min (`inbound.dedupe_ventana_min`); se responde "ya recibido" sin repetir efectos |
| RN-0.2 | Un mensaje que lleva más de 10 min en `recibido`/`procesando` (`inbound.atascado_min`) pasa a `error`, se avisa al remitente que lo reenvíe y **no** se vuelve a llamar a la IA |
| RN-0.3 | Cada pedido a la IA (`llamada_id`) acepta un solo resultado; un segundo resultado o un reenvío del mismo pedido se rechaza |
| RN-0.4 | Reconciliación: cada hora y al arrancar, n8n pide a Evolution los mensajes recibidos desde el último procesado y reenvía al backend los que falten (la idempotencia evita duplicados) |

## RN-1 Interpretación del mensaje de salida
| ID | Regla |
|---|---|
| RN-1.1 | Cada `LOTE` abre un bloque; `VARIEDAD`, `JABAS` y `PARIHUELAS` siguientes pertenecen a ese lote |
| RN-1.2 | Si un lote no indica variedad, hereda la del lote anterior; si el primero no la tiene, se pregunta (P1) |
| RN-1.3 | `GANCHO` y `COBERTOR` son del camión, no del lote (P1) |
| RN-1.4 | `FECHA` en `dd/mm/aa` o `dd/mm/aaaa`; `HORA` en 24 h (`8:59`, `08.59`); zona America/Lima |
| RN-1.5 | Etiquetas con hasta 2 errores de escritura se aceptan (`FUDO`); números sin texto adicional |
| RN-1.6 | Fundo, destino y variedad se resuelven contra el catálogo por código o alias; si no coinciden, se pregunta |
| RN-1.7 | Placa normalizada: mayúsculas sin guiones ni espacios (`F9J813`); se muestra con guion (`F9J-813`) |
| RN-1.8 | Campos obligatorios: fundo, destino, conductor, **licencia**, placa, fecha, hora y al menos un lote completo |

## RN-2 Registro de salida
| ID | Regla |
|---|---|
| RN-2.1 | El remitente necesita `viaje.registrar` sobre el fundo del mensaje |
| RN-2.2 | La fecha de salida no puede estar más de 15 min en el futuro ni más de 48 h en el pasado (advertencia, no rechazo, entre 12 h y 48 h) |
| RN-2.3 | El mismo contenido normalizado ya registrado responde "ya registrado" con el código existente |
| RN-2.4 | El conductor se vincula por licencia normalizada; si no existe se crea sin número y se avisa al administrador para vincularlo. La placa se vincula al vehículo; una placa nueva crea el vehículo y también avisa |
| RN-2.5 | Si la placa tiene un viaje abierto, ese viaje se cierra como `CERRADO_AUTOMATICAMENTE` con motivo `nueva_salida_misma_placa`, sin hora de llegada (`viaje.nueva_salida_cierra_anterior`, D-09) |
| RN-2.6 | Al registrar: estado `EN_TRANSITO`, `proximo_seguimiento_en` = salida + tiempo estimado + tolerancia |
| RN-2.7 | En la misma transacción: código desde `transporte.contadores_viaje` (sin colisiones), viaje, lotes, historial `CREAR`, confirmación al registrador y una notificación por suscriptor |

## RN-3 Operaciones en lenguaje natural
| ID | Regla |
|---|---|
| RN-3.1 | Operaciones permitidas: `fijar_campo`, `fijar_campo_lote`, `ajustar_cantidad_lote`, `agregar_lote`, `eliminar_lote`, `cancelar_viaje` |
| RN-3.2 | Campos editables del viaje: placa, conductor, licencia, marca, fundo, destino, fecha y hora de salida, ganchos, cobertores. Del lote: código, variedad, jabas, parihuelas |
| RN-3.3 | Referencia al viaje, en este orden: código explícito → placa (viajes abiertos; si no hay, cerrados dentro de la ventana de corrección) → "ese viaje" = el último viaje registrado o corregido por esa persona en los últimos 30 min → si el registrador tiene un único viaje abierto, ese |
| RN-3.4 | 0 candidatos: se informa y no se cambia nada. Más de 1: se ofrecen opciones numeradas y no se cambia nada |
| RN-3.5 | Lote de referencia: por código entre los lotes vigentes; si el código se repite en el viaje, se pregunta |
| RN-3.6 | Valor anterior mencionado ("son 300 y no 400"): si no coincide con la BD, se pregunta antes de aplicar |
| RN-3.7 | `ajustar_cantidad_lote` no puede dejar cantidades negativas |
| RN-3.8 | `eliminar_lote` no puede dejar el viaje sin lotes; `agregar_lote` exige lote, variedad, jabas y parihuelas |
| RN-3.9 | Cambiar el fundo exige permiso sobre ambos fundos; el código del viaje no cambia |
| RN-3.10 | Solo se editan viajes no cancelados y dentro de la ventana de corrección (48 h); fuera de ella, solo desde el panel con `viaje.corregir` |
| RN-3.11 | Permiso: `viaje.corregir` sobre el fundo del viaje (P4: cualquier registrador del fundo puede corregir) |
| RN-3.12 | Confirmación previa si la interpretación vino de la IA (también para un **registro de salida**: se muestra lo entendido y se espera «SÍ», ADR-022), si hay varias operaciones o si alguna es destructiva (`operaciones.confirmar`); **siempre** para `ajustar_cantidad_lote` (no es idempotente). Se resuelve con "SÍ"/"NO" sin IA; la operación pasa de `esperando_confirmacion` a `aplicada` con una actualización condicional, así un "SÍ" doble no aplica dos veces |
| RN-3.13 | Todo o nada; si la versión del viaje cambió desde la propuesta, se rechaza con `conflicto` y se vuelve a mostrar el estado actual |
| RN-3.14 | Una fila de historial por campo; totales recalculados; una notificación de corrección por suscriptor con todos los cambios juntos |
| RN-3.15 | Cancelar exige `viaje.cancelar`, motivo y confirmación; solo desde `EN_TRANSITO` o `LLEGADA_PENDIENTE` |

## RN-4 Conversaciones
| ID | Regla |
|---|---|
| RN-4.1 | Una conversación abierta por persona; un mensaje nuevo con otra intención clara la cancela y avisa |
| RN-4.2 | Vence a los 30 min (`conversacion.ttl_min`): al llegar un mensaje se cierran primero las conversaciones vencidas de esa persona, y la tarea de mantenimiento cierra las demás y avisa al usuario |
| RN-4.3 | Respuestas "sí", "no", un número de opción, una placa, una hora o un número se resuelven sin IA |
| RN-4.4 | Si hace falta la IA, se envía solo: la pregunta hecha, el borrador JSON compacto y la respuesta nueva |

## RN-5 Llegadas con fotos
| ID | Regla |
|---|---|
| RN-5.1 | La foto vale como llegada si el remitente es el conductor vinculado al viaje (`llegada.registrar`) |
| RN-5.2 | Candidatos: viajes del conductor en `EN_TRANSITO` o `LLEGADA_PENDIENTE` con salida anterior a la foto |
| RN-5.3 | 1 candidato: se asocia, `llegada_en` = hora de **envío** de la foto según WhatsApp (`messageTimestamp`), estado `LLEGADA_CONFIRMADA`, acuse al conductor y notificación de llegada. Si la recepción tardó más de 10 min (`llegada.desfase_max_min`, p. ej. por una caída), la hora queda como no confiable |
| RN-5.4 | Más de 1: se pregunta al conductor con opciones (placa, destino, hora); la foto queda `pendiente_eleccion` |
| RN-5.5 | 0 candidatos y un viaje del conductor cerrado automáticamente dentro de la ventana de evidencia tardía (72 h): la foto queda `tardia` para regularización; nunca se asocia sola |
| RN-5.6 | 0 candidatos y sin cierres recientes: la foto queda `sin_asignar` y se avisa al administrador |
| RN-5.7 | Fotos siguientes del mismo conductor dentro de 15 min se suman a la misma llegada sin cambiar la hora |
| RN-5.8 | La misma foto reenviada (mismo SHA-256) se ignora |
| RN-5.9 | Remitente sin rol de conductor: la foto no se procesa como llegada (se registra) |

## RN-6 Seguimiento y cierre automático (tarea cada 5 min)
| ID | Regla |
|---|---|
| RN-6.1 | Tiempo estimado = ruta (fundo + destino) o `seguimiento.tiempo_estimado_min`; todos los parámetros se resuelven ruta → destino → fundo → global |
| RN-6.2 | `EN_TRANSITO` y ahora ≥ salida + estimado + tolerancia → `LLEGADA_PENDIENTE` y primer recordatorio |
| RN-6.3 | Recordatorios al conductor cada `recordatorio_intervalo_min`, hasta `recordatorios_max`, respetando el horario |
| RN-6.4 | Al cumplir `alerta_tras_min` en `LLEGADA_PENDIENTE`: una alerta de demora a los suscriptores |
| RN-6.5 | Ahora ≥ salida + `cierre_tras_h` → `CERRADO_AUTOMATICAMENTE`, sin hora de llegada, notificación de cierre |
| RN-6.6 | Cada acción tiene clave de idempotencia; si la tarea corre dos veces, no duplica nada |
| RN-6.7 | Sin número de conductor vinculado: no hay recordatorios, pero sí alerta y cierre |
| RN-6.8 | Con la automatización desactivada (por fundo o global) no se ejecuta ninguna acción |

## RN-7 Regularización
| ID | Regla |
|---|---|
| RN-7.1 | Solo desde el panel con `viaje.regularizar`, sobre viajes `CERRADO_AUTOMATICAMENTE` |
| RN-7.2 | Requiere elegir una evidencia (tardía o sin asignar) o registrar un motivo sin evidencia |
| RN-7.3 | Con evidencia: `llegada_en` = hora de envío de la foto, `llegada_fuente = regularizacion`, `llegada_confiable = false` salvo que quien regulariza indique una hora verificada |
| RN-7.4 | Pasa a `LLEGADA_CONFIRMADA` con `regularizado = true`; historial y notificación de llegada (marcada como regularizada) |
| RN-7.5 | Los promedios de tiempo de traslado usan solo llegadas confiables |

## RN-8 Notificaciones
| ID | Regla |
|---|---|
| RN-8.1 | Destinatarios de un tipo con suscripción: personas activas con suscripción activa para el tipo y el fundo (o todos), con permiso `notif.*` sobre el fundo y una identidad de destino activa |
| RN-8.2 | Tipos al actor (confirmación, preguntas, recordatorio, acuse) van a quien originó el evento, sin requerir permiso `notif.*`; las copias a suscriptores sí lo requieren |
| RN-8.3 | El autor de una operación no recibe además la notificación de difusión de esa misma operación |
| RN-8.4 | `dedupe_key` = tipo + referencia + persona. Formatos de referencia: salida/corrección/cancelación `viaje:<id>:v<versión>`; llegada (foto o regularización, una por viaje) `viaje:<id>:llegada`; recordatorio `viaje:<id>:recordatorio:<n>`; alerta `viaje:<id>:alerta_demora`; cierre `viaje:<id>:cierre`; mensajes al actor `mensaje:<id entrante>:<tipo>`; consolidado `consolidado:<fecha>:<fundo o todos>`; reenvío desde el panel `reenvio:<id de auditoría>` |
| RN-8.5 | Tipos que respetan horario: fuera de él se programan para el inicio del siguiente horario |
| RN-8.6 | Plantilla: la de la audiencia (rol) del destinatario si existe; si no, la general del tipo |
| RN-8.7 | Modos: `dry_run` → estado `simulado`; `allowlist` → solo personas `es_prueba` (el resto `cancelado`); `live` → todos. n8n aplica **el modo más restrictivo** entre su propio `WHATSAPP_MODE`/`AI_MODE` y el que recibe del backend, y en `allowlist` rechaza todo mensaje sin `es_prueba` |
| RN-8.8 | Hasta 4 intentos (esperas de 30 s, 2 min y 10 min, estado `reintentar`); luego `fallido` (final) y alerta operativa. Un mensaje reservado (`enviando`) cuyo resultado no llegó en 120 s pasa a `incierto`: no se reenvía solo, se revisa en el panel |

## RN-9 IA y presupuesto
| ID | Regla |
|---|---|
| RN-9.1 | Se llama a la IA solo si el parser no resuelve el mensaje y la intención no es una respuesta simple |
| RN-9.2 | Antes de llamar: caché por hash; si el gasto del día o del mes alcanza el tope, no se llama y se pide al usuario el formato estándar |
| RN-9.3 | Salida inválida: 1 reintento con el error; si vuelve a fallar, se pide al usuario que reformule |
| RN-9.4 | Todo valor nuevo debe aparecer en el texto del mensaje (o en la respuesta de la conversación); si no, se anula y se pregunta |
| RN-9.5 | Al 50, 80 y 100 % del tope mensual se alerta; al 100 % se desactiva `automatizacion.ia.activa`, que se reactiva sola el día 1 (`ia.reactivar_cada_mes`) si la apagó el tope y nadie la tocó después; antes, solo subiendo el tope (ADR-021) |
| RN-9.6 | Máximo 30 llamadas a la IA por persona y día (`ia.max_llamadas_persona_dia`); superado, se pide el formato estándar |
| RN-9.7 | Un registro en texto libre con más de 12 lotes no va a la IA: se pide el formato estándar. `max_tokens` = mín(3 000, 800 + 120 × lotes detectados) |
| RN-9.8 | Dos mensajes idénticos simultáneos comparten la caché: el backend toma un bloqueo por `input_hash` antes de pedir la llamada |

## RN-10 Panel: asignación de roles y permisos
| ID | Regla |
|---|---|
| RN-10.1 | Nadie puede modificar sus propios roles, permisos ni suscripciones a alertas operativas |
| RN-10.2 | Solo se concede lo que uno mismo tiene, y dentro de sus fundos |
| RN-10.3 | Asignar el rol ADMIN, conceder permisos que uno no tiene o editar la matriz de roles exige `panel.roles.admin` |
| RN-10.4 | Debe existir siempre al menos un administrador activo; todo cambio de roles y permisos queda auditado |
