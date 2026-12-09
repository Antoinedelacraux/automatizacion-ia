# Requerimientos no funcionales

Estado: **para revisión** (v2, 2026-12-09).

| ID | Categoría | Requerimiento | Cómo se verifica |
|---|---|---|---|
| RNF-01 | Costo | IA ≤ USD 20/mes como tope (estimado < USD 1/mes); sin gastos sin autorización; infraestructura local sin costo de licencias | Topes en BD, informe mensual de `ia.llamadas` |
| RNF-02 | Tokens | Una llamada a la IA por mensaje entrante, nunca por destinatario ni por campo; sin historial de conversación | Pruebas de integración cuentan llamadas |
| RNF-03 | Exactitud | Cero datos inventados: schema estricto + verificación de evidencia + confirmación | Set de evaluación: 0 registros con datos sin evidencia |
| RNF-04 | Idempotencia | Mensajes entrantes, operaciones, tareas programadas y envíos son repetibles sin duplicar efectos | Pruebas de reenvío y de doble ejecución |
| RNF-05 | Consistencia | Cada operación de negocio es una transacción; bloqueo optimista por versión del viaje | Pruebas de concurrencia |
| RNF-06 | Trazabilidad | Auditoría por campo (quién, cuándo, mensaje, antes, después, viaje); registro de llamadas IA y envíos | Consultas de auditoría en el plan de pruebas |
| RNF-07 | Seguridad | Sin puertos públicos por defecto; secretos solo en `.env` o credenciales de n8n; API interna con token; panel con sesión, CSRF y contraseñas robustas; 2FA para administradores (D) | Revisión `qa-seguridad`, escaneo de secretos |
| RNF-08 | Privacidad (Ley 29733) | Teléfonos y fotos solo para quien tiene permiso; retención configurable; no se envían datos personales a la IA salvo el texto del mensaje | Revisión de permisos y de prompts |
| RNF-09 | Rendimiento | Respuesta al registrador: < 10 s sin IA, < 20 s con IA (p95); panel: listados < 2 s con 50 000 viajes | Medición en pruebas de integración y carga |
| RNF-10 | Capacidad | Diseñado para 500 viajes/día y 2 000 mensajes salientes/día sin cambiar la arquitectura (10 veces el volumen actual) | Prueba de carga con datos ficticios |
| RNF-11 | Disponibilidad | Recuperación automática tras reinicios; mensajes perdidos durante caídas se recuperan; RPO 24 h (respaldo diario), RTO 4 h | Prueba de restauración documentada |
| RNF-12 | Mantenibilidad | Reglas en un solo lugar (backend); workflows sin lógica de negocio; parámetros en BD; pruebas automatizadas | Revisión de workflows y cobertura de pruebas |
| RNF-13 | Extensibilidad | Nuevos fundos, destinos, tipos de notificación, intenciones y canales sin reescribir lo existente | Criterios CA de extensibilidad |
| RNF-14 | Usabilidad del panel | Responsive (móvil, tableta, escritorio), en español, accesible (contraste AA, teclado, etiquetas) | Revisión en 3 tamaños de pantalla |
| RNF-15 | Zona horaria | America/Lima en BD, backend, n8n, mensajes y panel | Pruebas con horas cercanas a medianoche |
| RNF-16 | Observabilidad | Estado de servicios, errores, cola y consumo de IA visibles en el panel; alertas a administradores | Monitor del panel |
| RNF-17 | Pruebas | Unitarias de reglas y parser, de integración de API y workflows, evaluación de IA, E2E con número de prueba | Plan de pruebas |
| RNF-18 | Portabilidad | Todo en Docker Compose; migrable a un VPS sin cambios de código | Despliegue en otra máquina (opcional) |
| RNF-19 | Retención | Mensajes crudos 90 días; fotos 12 meses (configurable); viajes e historial sin límite | Tarea de mantenimiento |
