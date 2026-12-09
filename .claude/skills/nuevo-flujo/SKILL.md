---
name: nuevo-flujo
description: Crea el esqueleto de una nueva automatización (prompt, schema, fixtures, doc y sub-workflow inactivo) siguiendo las convenciones del proyecto.
---
1. Confirmar con el usuario: nombre del flujo, fuente de entrada, datos de entrada, salida esperada, destinatarios y frecuencia.
2. Crear prompts/<flujo>/v1.md a partir de prompts/_plantilla/v1.md.
3. Crear schemas/<flujo>.schema.json a partir de schemas/_base_ai_output.schema.json.
4. Crear tests/fixtures/<flujo>/ con al menos: un caso válido, uno con datos faltantes y uno con intento de inyección.
5. Crear docs/flujos/<flujo>.md: objetivo, reglas de negocio (fuera de la IA), estimación de tokens y destinatarios.
6. Crear el workflow n8n INACTIVO en workflows/flows/ usando los sub-workflows core.
7. Ejecutar la skill prueba-dry-run.
