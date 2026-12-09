# Catálogo de notificaciones

Estado: **para revisión** (v2). Tabla `notif.tipos`; plantillas editables desde el panel
([ADR-009](adr/009-motor-de-plantillas.md)). Todas se generan sin IA.

## 1. Tipos
| Código | Nombre | Destinatarios | Cuándo | Horario | Prioridad |
|---|---|---|---|---|---|
| `viaje.salida` | Salida de camión | Suscriptores del fundo | Al registrar | Inmediato | 5 |
| `viaje.llegada` | Llegada de camión | Suscriptores del fundo | Llegada confirmada o regularizada | Inmediato | 5 |
| `viaje.correccion` | Corrección | Suscriptores del fundo | Operación aplicada | Inmediato | 5 |
| `viaje.cancelacion` | Cancelación | Suscriptores del fundo | Viaje cancelado | Inmediato | 5 |
| `viaje.alerta_demora` | Alerta por demora | Suscriptores del fundo (responsables) | Umbral en `LLEGADA_PENDIENTE` | Respeta | 3 |
| `viaje.recordatorio` | Recordatorio de llegada | **Conductor** + copia a suscriptores | Seguimiento | Respeta | 4 |
| `viaje.cierre_automatico` | Cierre automático | Suscriptores del fundo | Tiempo máximo vencido | Respeta | 5 |
| `reporte.consolidado` | Consolidado diario | Suscriptores (por fundo o todos) | Hora configurada | Respeta | 6 |
| `sistema.alerta` | Alerta operativa | Suscriptores (administradores) | Errores, cola detenida, tope de IA, servicio caído | Inmediato | 2 |
| `registro.confirmacion` | Confirmación al registrador | Actor | Viaje registrado / duplicado | Inmediato | 1 |
| `conversacion.pregunta` | Pregunta | Actor | Faltan datos, viaje o lote ambiguo | Inmediato | 1 |
| `operacion.confirmar` | Pedido de confirmación | Actor | Operación interpretada por IA, múltiple o destructiva | Inmediato | 1 |
| `operacion.resultado` | Resultado | Actor | Aplicada, rechazada, conflicto | Inmediato | 1 |
| `llegada.acuse` | Acuse al conductor | Actor | Foto asociada | Inmediato | 2 |

## 2. Ejemplos de configuración por persona (suscripciones)
| Persona (ficticia) | Suscripciones |
|---|---|
| Jefe A de PROCOM | `viaje.salida` · PROCOM |
| Jefe B de AGRITAC | `viaje.salida`, `viaje.llegada` · AGRITAC |
| Gerente | `reporte.consolidado` · todos los fundos |
| Administrador | `sistema.alerta`, `viaje.cierre_automatico` · todos |
| Jefe C de PROCOM | `viaje.salida`, `viaje.llegada`, `viaje.correccion` · solo PROCOM |
| Gerente general | `viaje.salida`, `viaje.llegada`, `reporte.consolidado` · todos los fundos |
Una persona solo puede suscribirse a los fundos y tipos para los que tiene permiso `notif.*`.

## 3. Variables
Comunes a los tipos de viaje: `codigo_viaje`, `placa`, `marca`, `conductor`, `licencia`, `fundo`, `destino`,
`fecha_salida`, `hora_salida`, `detalle_lotes`, `lotes` (lista), `total_jabas`, `total_parihuelas`, `total_ganchos`,
`total_cobertores`, `estado_viaje`. Campos de cada lote (en `{{#lotes}}` y en el fragmento): `lote`, `variedad`,
`jabas`, `parihuelas`. Específicas:

| Tipo | Variables adicionales |
|---|---|
| `viaje.llegada` | `fecha_llegada`, `hora_llegada`, `tiempo_traslado`, `cantidad_fotos`, `regularizado` |
| `viaje.correccion` | `detalle_cambios`, `cambios` (lista: campo, antes, despues), `corregido_por` |
| `viaje.cancelacion` | `motivo`, `cancelado_por` |
| `viaje.alerta_demora` | `minutos_demora` |
| `viaje.recordatorio` | `numero_recordatorio` |
| `viaje.cierre_automatico` | `horas_sin_evidencia`, `cierre_motivo` (tiempo máximo o nueva salida de la misma placa) |
| `operacion.confirmar`, `operacion.resultado`, `conversacion.pregunta` | `codigo_viaje`, `placa`, `destino`, `cambios` (lista: numero, campo, lote, antes, despues), `opciones` (lista: numero, texto), `pregunta`, `resultado` |
| `reporte.consolidado` | `fecha`, `total_viajes`, `total_jabas`, `fundos` (lista) |
| `sistema.alerta` | `titulo`, `detalle` |

## 4. Plantilla por defecto de salida (formato acordado)
```
🚛 SALIDA DE CAMIÓN
📅 Fecha: {{fecha_salida}}
🕒 Hora: {{hora_salida}}
🏡 Fundo: {{fundo}}
📍 Destino: {{destino}}
🚘 Placa: {{placa}}
Marca: {{marca}}
👤 Conductor: {{conductor}}
Licencia: {{licencia}}
🍇 Detalle de carga
{{detalle_lotes}}
📊 TOTALES
Jabas: {{total_jabas}}
Parihuelas: {{total_parihuelas}}
Ganchos: {{total_ganchos}}
Cobertores: {{total_cobertores}}
```
Fragmento de lote (para `{{detalle_lotes}}`): `Lote: {{lote}}` / `Variedad: {{variedad}}` / `Jabas: {{jabas}}` /
`Parihuelas: {{parihuelas}}`. Con los datos del ejemplo produce exactamente el mensaje de los requerimientos.

Propuestas iniciales para los demás tipos (editables):
```
✅ LLEGADA DE CAMIÓN                      ✏️ CORRECCIÓN DE VIAJE {{codigo_viaje}}
🚘 {{placa}} · {{fundo}} → {{destino}}     🚘 {{placa}} · {{fundo}} → {{destino}}
🕒 Salida: {{hora_salida}}                 {{detalle_cambios}}
🏁 Llegada: {{hora_llegada}}               📊 Jabas: {{total_jabas}} · Parihuelas: {{total_parihuelas}}
⏱️ Traslado: {{tiempo_traslado}}           👤 Corrigió: {{corregido_por}}
```

## 5. Reglas de envío
Ver [reglas-negocio.md §RN-8](reglas-negocio.md): destinatarios, horario, plantilla por audiencia, deduplicación,
modos `dry_run` / `allowlist` / `live` y reintentos.
