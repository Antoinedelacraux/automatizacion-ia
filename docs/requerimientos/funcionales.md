# Requerimientos funcionales

Estado: **para revisión** (v2, 2026-12-09). Prioridad: **M** = necesario para el piloto · **D** = deseable en la
primera versión · **F** = futuro (se contempla en el diseño, no se implementa).

## RF-ING — Recepción de mensajes
| ID | Requerimiento | Prio |
|---|---|---|
| RF-ING-01 | Recibir los mensajes de WhatsApp (texto e imagen) por el webhook de Evolution API | M |
| RF-ING-02 | Ignorar mensajes propios (`fromMe`), de grupos no habilitados, estados y ediciones | M |
| RF-ING-03 | No procesar dos veces el mismo mensaje (id del proveedor) ni el mismo contenido reenviado | M |
| RF-ING-04 | Identificar al remitente por número o LID y verificar que esté activo y autorizado | M |
| RF-ING-05 | No responder a números no registrados; registrarlos para revisión (P9) | M |
| RF-ING-06 | Guardar el mensaje original para trazabilidad (texto, remitente, hora) | M |

## RF-SAL — Registro de salidas
| ID | Requerimiento | Prio |
|---|---|---|
| RF-SAL-01 | Registrar la salida a partir del mensaje del registrador (formato estándar o texto libre) | M |
| RF-SAL-02 | Aceptar de 1 a N lotes por camión, cada uno con lote, variedad, jabas y parihuelas | M |
| RF-SAL-03 | Soportar varios fundos y destinos configurables sin cambiar workflows | M |
| RF-SAL-04 | Calcular totales de jabas y parihuelas; registrar ganchos y cobertores del camión | M |
| RF-SAL-05 | Asignar a cada viaje un identificador interno inmutable (UUID) y un código legible | M |
| RF-SAL-06 | Pedir los datos faltantes antes de registrar; nunca completar datos por suposición | M |
| RF-SAL-07 | Confirmar el registro al registrador con el código del viaje | M |
| RF-SAL-08 | Notificar la salida a los suscriptores del fundo | M |
| RF-SAL-09 | Vincular el viaje con el vehículo y con el conductor del catálogo (por licencia) | M |
| RF-SAL-10 | Permitir varios viajes por día con la misma placa | M |

## RF-NL — Operaciones en lenguaje natural
| ID | Requerimiento | Prio |
|---|---|---|
| RF-NL-01 | Interpretar instrucciones libres del registrador sin comandos memorizados | M |
| RF-NL-02 | Identificar la intención, el viaje de referencia, los campos, valores anteriores (si los menciona) y nuevos | M |
| RF-NL-03 | Editar campos del viaje: placa, conductor, licencia, marca, fundo, destino, fecha, hora, ganchos, cobertores | M |
| RF-NL-04 | Editar campos de un lote: variedad, jabas, parihuelas, código de lote | M |
| RF-NL-05 | Sumar o restar cantidades ("agrega 20 jabas al lote H8", "quita 2 parihuelas") | M |
| RF-NL-06 | Agregar un lote a un viaje y eliminar un lote de un viaje | M |
| RF-NL-07 | Varias ediciones en un mismo mensaje, interpretadas con **una sola** llamada a la IA | M |
| RF-NL-08 | La IA devuelve un JSON validable; nunca modifica la BD ni genera SQL | M |
| RF-NL-09 | El backend valida intención, permisos, valores y reglas antes de ejecutar | M |
| RF-NL-10 | Si el viaje no se identifica de forma inequívoca, preguntar antes de cambiar nada | M |
| RF-NL-11 | Pedir confirmación antes de aplicar operaciones interpretadas por IA o destructivas (D-05) | M |
| RF-NL-12 | Aplicar los cambios en una transacción, recalcular totales y notificar la corrección | M |
| RF-NL-13 | Cancelar un viaje con permiso específico y confirmación | D |
| RF-NL-14 | Consultas en lenguaje natural ("¿dónde está el camión B67-908?") | F |

## RF-CNV — Conversaciones cortas
| ID | Requerimiento | Prio |
|---|---|---|
| RF-CNV-01 | Mantener como máximo una conversación abierta por persona, con vencimiento configurable | M |
| RF-CNV-02 | Guardar solo el borrador estructurado y la pregunta pendiente, nunca el historial completo | M |
| RF-CNV-03 | Resolver sin IA las respuestas simples (sí/no, número de opción, un valor) | M |
| RF-CNV-04 | Al vencer, descartar el borrador e informar al usuario | D |

## RF-LLE — Llegadas con fotografías
| ID | Requerimiento | Prio |
|---|---|---|
| RF-LLE-01 | Recibir fotos del conductor por WhatsApp e identificarlo por su número | M |
| RF-LLE-02 | Asociar la foto al único viaje pendiente del conductor; si hay más de uno, preguntar | M |
| RF-LLE-03 | Guardar la evidencia (archivo, hash, tamaño, hora de recepción) | M |
| RF-LLE-04 | Registrar la llegada con la hora de envío (según WhatsApp) de la primera foto válida | M |
| RF-LLE-05 | Calcular el tiempo de traslado solo con una hora de llegada válida | M |
| RF-LLE-06 | Cerrar el viaje como `LLEGADA_CONFIRMADA` y notificar | M |
| RF-LLE-07 | Agregar al mismo viaje las fotos siguientes recibidas dentro de una ventana corta | D |
| RF-LLE-08 | Sin análisis de imagen con IA (solo si aparece una necesidad operativa concreta) | M |

## RF-SEG — Seguimiento y cierre automático
| ID | Requerimiento | Prio |
|---|---|---|
| RF-SEG-01 | Pasar a `LLEGADA_PENDIENTE` al vencer el tiempo estimado de la ruta más la tolerancia | M |
| RF-SEG-02 | Enviar recordatorios al conductor con intervalo y cantidad máxima configurables | M |
| RF-SEG-03 | Alertar a los responsables al superar el umbral de demora | M |
| RF-SEG-04 | Cerrar como `CERRADO_AUTOMATICAMENTE` al superar el tiempo máximo, sin hora de llegada | M |
| RF-SEG-05 | Recibir evidencias tardías y dejarlas para regularización, sin asociarlas solas a otro viaje | M |
| RF-SEG-06 | Regularizar manualmente (panel) un viaje cerrado automáticamente, con auditoría | M |
| RF-SEG-07 | Tiempos configurables por fundo, destino o ruta, desde el panel | M |
| RF-SEG-08 | Ejecutarse de forma programada en n8n, sin conversaciones con IA ni ejecuciones abiertas | M |

## RF-NOT — Notificaciones
| ID | Requerimiento | Prio |
|---|---|---|
| RF-NOT-01 | Tipos: salida, llegada, corrección, cancelación, alerta de demora, recordatorio, cierre automático, consolidado diario, alerta operativa | M |
| RF-NOT-02 | Preferencias por usuario: qué tipos recibe y de qué fundos | M |
| RF-NOT-03 | Envío por cola con intervalos, reintentos, horarios y sin duplicados | M |
| RF-NOT-04 | Un mensaje por destinatario y evento, generado con plantilla y sin IA | M |
| RF-NOT-05 | Registrar el resultado de cada envío | M |
| RF-NOT-06 | Consolidado diario a la hora configurada | D |

## RF-PLA — Plantillas de mensajes
| ID | Requerimiento | Prio |
|---|---|---|
| RF-PLA-01 | Editor por tipo de notificación y, opcionalmente, por rol o grupo | M |
| RF-PLA-02 | Variables dinámicas (`{{placa}}`, `{{detalle_lotes}}`, …) validadas contra un catálogo | M |
| RF-PLA-03 | Vista previa con datos de ejemplo o de un viaje real | M |
| RF-PLA-04 | Versiones con restauración de una versión anterior | M |
| RF-PLA-05 | Envío de prueba autorizado solo a personas de prueba | M |
| RF-PLA-06 | Plantillas en la BD, leídas en cada envío | M |

## RF-ADM — Panel de administración
| ID | Requerimiento | Prio |
|---|---|---|
| RF-ADM-01 | Acceso con autenticación; diseño responsive | M |
| RF-ADM-02 | Personas: alta, edición, activación, números, roles, fundos, permisos, historial de actividad | M |
| RF-ADM-03 | Permisos configurables (matriz rol × permiso y excepciones por persona) | M |
| RF-ADM-04 | Suscripciones de notificación con controles visuales | M |
| RF-ADM-05 | Catálogos: fundos, destinos, rutas, variedades, vehículos, conductores | M |
| RF-ADM-06 | Parámetros operativos: tiempos, recordatorios, horarios, intervalos, reintentos, automatizaciones, límites de IA | M |
| RF-ADM-07 | Monitor: viajes por estado, correcciones, fotos, mensajes (enviados, pendientes, con error), servicios, consumo de IA | M |
| RF-ADM-08 | Filtros por placa, conductor, fundo, destino, estado y rango de fechas | M |
| RF-ADM-09 | Correcciones y regularizaciones administrativas con la misma auditoría que WhatsApp | M |
| RF-ADM-10 | Asignar manualmente evidencias sin viaje | M |
| RF-ADM-11 | Reintentar o cancelar mensajes con error | D |

## RF-REP — Reportes
| ID | Requerimiento | Prio |
|---|---|---|
| RF-REP-01 | Vistas de solo lectura para Power BI, sin teléfonos | D |
| RF-REP-02 | Exportación de viajes filtrados (CSV/Excel) desde el panel | D |

## Fuera de alcance por ahora (F)
Consultas en lenguaje natural, Telegram, análisis visual de fotos, OCR de guías de remisión, integración con la
PWA existente (según D-11), aplicación móvil propia.
