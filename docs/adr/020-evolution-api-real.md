# ADR-020 — Evolution API real: versión, instancia, webhook y recuperación de mensajes

Fecha: 2026-12-10 · Estado: **Aceptada** (fase 3.10; desarrolla ADR-014 y arquitectura §3)

## Contexto
La fase 3.10 reemplaza los payloads simulados por Evolution API real (CA-W01–W05): recibir texto e imagen, resolver
LID, ignorar mensajes propios y grupos, reconectar tras un reinicio y recuperar mensajes perdidos. El envío real
(`allowlist`/`live`) **no** forma parte de esta fase: el despachador de n8n sigue en `dry_run` y activarlo requiere tu
autorización escrita (CLAUDE.md §2.2).

## Decisión
1. **Imagen fijada por tag y digest**: `evoapicloud/evolution-api:v2.3.8@sha256:b2712c06…deb3` (2026-11-23, última
   estable; `latest` apuntaba al mismo build). La 2.4.0 (pre-release) exige una licencia del proveedor: no se usa.
   Perfil `whatsapp` de compose, `restart: unless-stopped`, puerto 8081 solo en 127.0.0.1 (administración); n8n la
   usa por la red interna (`http://evolution:8080`).
2. **Arranque protegido**: se repite el `entrypoint` de la imagen con dos guardas: sin `EVOLUTION_API_KEY` de 32+
   caracteres o sin `EVOLUTION_DB_PASSWORD` el contenedor no inicia (una Evolution sin clave quedaría abierta). Logs
   rotados (3 × 10 MB).
3. **BD propia** `evolution` con el rol `evolution` (sin superusuario, sin CREATE en la BD del dominio), creada por
   `scripts/evolution-preparar-bd.sh`. Evolution aplica sus migraciones de Prisma al iniciar, solo en su BD.
   Sin Redis (caché local: una sola instancia).
4. **Datos personales mínimos (Ley 29733)**: Evolution guarda la instancia y los mensajes nuevos (los necesitan la
   descarga de fotos por id y la recuperación), pero no contactos, chats, etiquetas, historial antiguo ni estados de
   entrega. La instancia ignora grupos y estados, no sincroniza historial, no marca leído y rechaza llamadas **sin
   aviso** (el aviso sería un WhatsApp real enviado por Evolution, fuera de la cola y de `dry_run`). Telemetría y
   Sentry desactivados.
5. **Webhook por instancia, no global**: solo `MESSAGES_UPSERT`, a `http://n8n:5678/webhook/wa/entrada`, con el token
   en el header `X-Webhook-Token` (Evolution 2.3.8 envía los `headers` de la instancia; el webhook global no admite
   headers). La credencial `Webhook Evolution` de n8n valida ese header. Evolution reintenta hasta 10 veces con espera
   creciente si n8n no responde.
6. **LID (CA-W02)**: Evolution 2.3.8 reemplaza `remoteJid` por `remoteJidAlt` (el número) cuando lo conoce; si no, el
   normalizador de `ap__wa_entrada` envía el LID con su `alt_id` y el backend lo resuelve (ADR-014). Ambos casos tienen
   prueba.
7. **Recuperación (CA-W05)**: `ap__wa_recuperar` corre cada 10 min. El backend fija la ventana
   (`recuperacion.ventana_min`, 180; se omiten los últimos `recuperacion.margen_min`, 5, donde el webhook aún entrega;
   si la ventana no es mayor que el margen, no corre y lo registra) y dice qué ids faltan
   (`POST /interno/recuperacion/faltantes`, contrato C11). Solo esos se reinyectan en el mismo webhook de entrada, de a
   uno por segundo y del más antiguo al más nuevo (orden aproximado: la entrada procesa en paralelo), hasta 200 por
   instancia y corrida; siguen el camino normal y la idempotencia por `provider_message_id` evita duplicados. Un
   mensaje que quedó en `recibido` (falló a mitad) se reinyecta solo durante 30 min: si falla siempre, no se repite.
   - **Corridas visibles**: `/ventana` abre una ejecución `recuperacion` en `core.tareas_ejecuciones` y `/faltantes`
     la cierra con cantidades (sin ids ni teléfonos); si nada la cierra (Evolution caída, ninguna instancia
     conectada, fallo del flujo), la siguiente la marca `error` («sin_cierre») y la pantalla Sistema lo muestra.
   - **Recuperados tarde (C2 `recuperado`)**: un texto recuperado cuando la persona ya escribió después (pudo
     reenviarlo, o la conversación cambió) no se procesa: queda `ignorado` («recuperado_desfasado») con un error en
     Sistema para revisarlo en Mensajes recibidos. Así no se registra dos veces una salida ni se contesta fuera de
     contexto. Las fotos sí se procesan (las evidencias se deduplican por SHA-256).
   - La ruta de imagen bloquea el mensaje y vuelve a verificar su estado, igual que la de texto: un reintento del
     webhook y una reinyección simultáneos no descargan dos veces.
   - Se apaga con `automatizacion.recuperacion.activa`. Errores del flujo: Error workflow `ap__error_handler`.
8. **Administración por script** (`scripts/evolution-instancia.sh`: crear, webhook, qr, estado, reiniciar): lo ejecuta
   el usuario; las claves se leen de `.env` y viajan en archivos 0600, nunca en la línea de comandos.

## Alternativas descartadas
- **Imagen `latest`** o la antigua `atendai/evolution-api`: no reproducible / abandonada.
- **Webhook global con token en la URL**: queda en logs de acceso y no admite headers.
- **Recuperación reprocesando todo lo de la ventana**: cada mensaje pasaría varias veces por la entrada; preguntar
  primero al backend cuesta una consulta indexada.
- **Redis para Evolution**: innecesario con una instancia; se agrega si se escala (perfil `queue`).

## Consecuencias y limitaciones aceptadas
- Una sola página de 1000 mensajes (de todo tipo, también los propios) por ventana e instancia; Evolution ordena
  del más nuevo al más antiguo. Si tenía más, o hubo más de 200 faltantes, la corrida queda con `truncado: true`; los
  más antiguos se pierden si la caída superó la ventana. Con el volumen previsto (una flota) no ocurre.
- Evolution conserva los mensajes en su BD sin purga propia: **pendiente** una purga (p. ej. a 7 días, bastante
  más que la ventana máxima de 24 h) en la tarea de mantenimiento, junto con la de `core.inbound_messages`.
- Se recuperan los mensajes de toda instancia conectada: el diseño prevé una sola; otra instancia creada a mano
  también se recuperaría (no se fija el nombre en el workflow, regla de n8n sin IDs).
- `fetchInstances` devuelve las claves de las instancias: el workflow solo propaga nombre y estado, y no guarda datos
  de ejecución.
- El envío real sigue simulado: para probar respuestas por WhatsApp hace falta una fase posterior con autorización.
- `CORS_ORIGIN: "*"` (corrección del 2026-12-10, puesta en marcha): con un origen fijo, Evolution 2.3.8 responde 500
  «Not allowed by CORS» a toda petición sin cabecera `Origin`, es decir, a n8n, a los scripts y a la salud del panel.
  CORS solo limita a los navegadores. El acceso real lo protegen el puerto publicado solo en 127.0.0.1 y la clave
  `AUTHENTICATION_API_KEY`.
