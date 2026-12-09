---
name: validar-workflow-n8n
description: Valida un workflow n8n exportado (JSON) antes de entregarlo - sin credenciales, inactivo, con manejo de errores y respetando dry_run.
---
Verificar en el JSON:
1. Parsea como JSON válido.
2. "active": false.
3. Sin valores de credenciales, API keys, tokens ni teléfonos reales (buscar patrones).
4. settings.errorWorkflow está definido.
5. Los nodos HTTP tienen retryOnFail, maxTries <= 3 y timeout.
6. Ningún nodo envía WhatsApp fuera del sub-workflow de distribución, y ese sub-workflow está condicionado a WHATSAPP_MODE.
7. Hay una sola llamada a la IA por contenido (nunca dentro de un loop por destinatario).
Reportar el resultado como una lista de OK / FALLA.
