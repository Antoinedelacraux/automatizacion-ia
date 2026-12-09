---
name: prueba-dry-run
description: Ejecuta una prueba de punta a punta de un flujo en modo dry_run con fixtures, sin enviar WhatsApp real y con costo de IA acotado.
---
1. Confirmar que WHATSAPP_MODE=dry_run en el entorno.
2. Pedir autorización al usuario si la prueba invoca la Claude API real (indicar número de llamadas y modelo).
3. Ejecutar con cada fixture de tests/fixtures/<flujo>/.
4. Verificar: executions registrada, ai_results con tokens, outbox con status=simulated.
5. Re-ejecutar el mismo evento: debe deduplicarse (sin nueva llamada a la IA ni mensajes nuevos).
6. Reportar los resultados y los tokens consumidos.
