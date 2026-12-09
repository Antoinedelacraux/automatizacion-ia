# Decisiones pendientes

| # | Decisión | Opciones | Recomendación |
|---|---|---|---|
| D1 | ~~Runtime de contenedores~~ | **RESUELTA 2026-12-08:** Docker Engine en WSL2, Ubuntu 24.04 en D: | Ver [ADR-001](adr/001-docker-engine-en-wsl2.md) |
| D2 | Ubicación del proyecto | Carpeta temporal actual · `Documents\Projects\<nombre>` · otra unidad | `Documents\Projects\automatizacion-ia` (o una unidad con más espacio) |
| D3 | Hosting final | PC local · VPS (Hetzner/Contabo/DO) · servidor de la empresa | Local para desarrollo; decidir en la Fase 7 |
| D4 | Gateway de WhatsApp | Evolution API (no oficial, gratis, riesgo de bloqueo) · WhatsApp Cloud API oficial (Meta, plantillas con costo por conversación) | Evolution para pruebas internas; evaluar Cloud API si es masivo o hacia clientes externos |
| D5 | Número de WhatsApp | Número dedicado de pruebas · número corporativo | Número dedicado (nunca el corporativo principal en pruebas) |
| D6 | Modelo de IA por defecto | Haiku · Sonnet | Haiku; escalar por evidencia |
| D7 | Presupuesto mensual de IA | Monto tope y alerta | Definir un tope (p.ej. USD 5–10/mes en pruebas) |
| D8 | Primer caso de uso | Fuente de datos, salida, destinatarios, frecuencia | **Requerido para la Fase 3** |
| D9 | Repositorio remoto | GitHub/GitLab privado · solo local | Privado |
| D10 | Redis | Ahora · solo cuando haga falta | Solo cuando haga falta (modo cola o rate limit distribuido) |
| D11 | Retención de datos | Días de retención de payloads y teléfonos | 14 días de ejecuciones n8n; payloads 90 días |
