# Evolution API — puesta en marcha y operación (fase 3.10)

Decisiones en [ADR-020](adr/020-evolution-api-real.md). Todos los comandos se ejecutan **en WSL, desde la raíz del
proyecto**. Los pasos que leen `.env` los ejecuta el usuario (Claude no lee `.env`). El envío de WhatsApp sigue en
`WHATSAPP_MODE=dry_run`: el bot **recibe** mensajes reales, pero sus respuestas quedan como «simulado» en Mensajería.

## 1. Puesta en marcha (una vez)
1. **Número**: un número dedicado de prueba (D-13), nunca el corporativo, con WhatsApp instalado en un teléfono.
2. **Secretos** (agrega a `.env` solo los que falten; no imprime nada):
   `sh scripts/generar-secretos-app.sh` → `EVOLUTION_API_KEY`, `EVOLUTION_DB_PASSWORD`, `WA_WEBHOOK_TOKEN`.
   Opcional: `EVOLUTION_INSTANCE=bot-camiones` (minúsculas, números y guion).
3. **BD de Evolution** (rol y base `evolution` en el PostgreSQL del proyecto; no toca la BD del dominio):
   `sh scripts/evolution-preparar-bd.sh`
4. **Migración 009** (parámetros de la recuperación): aplicada el 2026-12-10. En una BD nueva se aplica sola; en otra
   existente: respaldo y `RESPALDO_OK=1 sh scripts/db-aplicar-migracion.sh db/migrations/009_recuperacion_whatsapp.sql`
5. **Iniciar Evolution** (descarga la imagen fijada la primera vez, ~380 MB):
   `docker compose -f infra/docker/docker-compose.yml --env-file .env --profile whatsapp up -d --no-deps evolution`
   Comprobar: `curl -s http://127.0.0.1:8081/` → `"version":"2.3.8"`.
6. **Credenciales en n8n** (Credentials → Header Auth):
   - `Evolution API`: nombre `apikey`, valor = `EVOLUTION_API_KEY`.
   - `Webhook Evolution`: nombre `X-Webhook-Token`, valor = `WA_WEBHOOK_TOKEN`.
   - `Backend interno`: nombre `Authorization`, valor = `Bearer ` + `INTERNAL_API_TOKEN`.
   - `Evolution BD` (tipo **Postgres**, para la purga diaria de `ap__tarea_programada`, ADR-021): host `postgres`,
     puerto `5432`, base `evolution`, usuario `evolution`, contraseña = `EVOLUTION_DB_PASSWORD`, SSL desactivado.
7. **Workflows**: crear y publicar `ap__wa_entrada`, `ap__medio_descargar`, `ap__wa_recuperar` (y los demás del
   catálogo) con tu autorización ([workflows-n8n.md](workflows-n8n.md)); en cada uno, Settings → Error workflow =
   `ap__error_handler`.
8. **Instancia**: `sh scripts/evolution-instancia.sh crear`
9. **Vincular**: `sh scripts/evolution-instancia.sh qr` → abrir `~/evolution-qr.png` (desde Windows:
   `\\wsl$\Ubuntu-24.04\home\<usuario>\evolution-qr.png`) y escanearlo en el teléfono: WhatsApp → Dispositivos
   vinculados → Vincular un dispositivo. El QR vence en ~40 s; si vence, repetir. Luego
   `sh scripts/evolution-instancia.sh estado` → `open` (al verlo `open`, el script borra el PNG del QR).

## 2. Verificación (CA-W01–W05)
Con personas de prueba (`es_prueba`) registradas en el panel con el número desde el que escriben:
| Criterio | Prueba | Dónde se ve |
|---|---|---|
| W01 | Enviar un texto de salida y una foto de llegada al número del bot | Monitoreo → Mensajes recibidos (texto, imagen); Viajes; foto en el viaje |
| W02 | Escribir desde una cuenta que WhatsApp identifique por LID | Mensajes recibidos: remitente reconocido, no «no autorizado» |
| W03 | Agregar el bot a un grupo y escribir ahí; enviar un mensaje desde el propio teléfono del bot | Nada nuevo en Mensajes recibidos |
| W04 | `docker restart automation-platform-evolution-1` y luego `estado` | Vuelve a `open` sin escanear |
| W05 | Detener n8n más de 1 h (Evolution agota sus reintentos), escribir al bot, iniciar n8n; esperar ≤ 10 min | El mensaje aparece en Mensajes recibidos; Sistema → «Recuperación de WhatsApp» con faltantes > 0 |
| — | Llamar al número del bot | La llamada se rechaza sin ningún mensaje de vuelta |

## 3. Operación
- **Estado**: `sh scripts/evolution-instancia.sh estado`; Sistema en el panel (Evolution y la última recuperación).
- **Se desconectó** (`close`): `reiniciar`; si sigue, `qr` y escanear de nuevo.
- **Cambiar el token del webhook**: editar `WA_WEBHOOK_TOKEN`, actualizar la credencial de n8n y ejecutar `webhook`.
- **Apagar la recuperación**: parámetro `automatizacion.recuperacion.activa` en el panel.
- **Desvincular el número**: desde el teléfono (Dispositivos vinculados). Borrar el volumen `evolution_instances`
  también desvincula, pero es destructivo y requiere autorización.
