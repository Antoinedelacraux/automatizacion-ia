# ADR-014: Entrada de mensajes, IA simulada y autenticación del webhook

- Estado: aceptada (fase 3.3, 2026-12-09)
- Relacionadas: ADR-002 (procesamiento híbrido), ADR-007 (backend), ADR-010 (plan de operaciones IA)

## Contexto
La fase 3.3 conecta WhatsApp (Evolution, aún simulado) con el backend sin costos ni envíos reales. Había que decidir
cómo autenticar el webhook, dónde viven las respuestas simuladas de la IA y cómo se prueban los workflows sin n8n.

## Decisión
1. **Webhook con autenticación por header** (`Webhook Evolution`, credencial `httpHeaderAuth` de n8n) en
   `POST /webhook/wa/entrada`. El token no va en la URL: las URLs quedan en logs de proxies y del propio n8n.
   Evolution v2 permite headers propios en la configuración del webhook.
2. **El backend arma la respuesta simulada**: en `AI_MODE=mock` el `PedidoIA` trae `fixture` y `respuesta_mock`
   (de `prompts/<flujo>/mock/`, elegido por `mapa.json` según el texto normalizado). n8n solo la devuelve. Así los
   fixtures se versionan con el prompt, las pruebas de PHP cubren el ciclo completo y n8n no necesita archivos.
   Un mensaje sin fixture recibe `desconocida`.
3. **Workflows sin rama real en la fase 3.3**: `ap__ia_interpretar` no tiene nodo de Anthropic y
   `ap__cola_despachar` no tiene nodo de Evolution; el modo de n8n está fijo (`mock`, `dry_run`). La rama real se
   agrega en 3.9 y 3.8/3.10, con autorización. Es la forma más simple de garantizar costo cero y cero envíos.
4. **Reintento de IA acotado en la estructura**: el sub-workflow encadena como máximo dos simulaciones; el backend
   acepta un solo resultado por `llamada_id` y solo crea el intento 2.
5. **Lógica de los nodos Code entre marcadores** (`const NOMBRE = \`// <marcador> …\``), extraída y ejecutada por
   `tests/workflows/workflows.test.mjs` con fixtures de Evolution ficticios (Node, sin dependencias). La misma
   prueba revisa CA-S12 (sin teléfonos, claves, IDs de negocio ni llamadas reales).
6. **Conversación por datos faltantes sin IA** (RN-4.3): la respuesta se interpreta con el parser en modo parcial
   (etiquetas sueltas) o, si falta un solo dato, se toma el texto tal cual. Un mensaje nuevo con fundo y lotes cancela
   la conversación abierta.

## Consecuencias
- Cambiar una respuesta simulada no requiere tocar n8n. Las fuentes `prompts/` y `schemas/` se montan en solo
  lectura en el contenedor `app` (`/var/www/recursos`).
- Al crear los workflows en n8n hay que elegir el sub-workflow `ap__ia_interpretar` en el nodo «Interpretar» y
  asignar `ap__error_handler` como «Error workflow» (n8n asigna los IDs; no van en la fuente).
- Las correcciones y cancelaciones por WhatsApp responden «aún no disponible» hasta la fase 3.6.
