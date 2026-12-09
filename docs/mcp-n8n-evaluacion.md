# Evaluación — MCP oficial de n8n

Fecha: 2026-12-08 · Estado: **evaluación documental** (n8n aún no está instalado, no se pudo probar en vivo).

## Qué es
n8n ofrece dos mecanismos MCP oficiales distintos:

| Mecanismo | Para qué sirve | Uso en este proyecto |
|---|---|---|
| **Instance-level MCP** (Settings → Instance-level MCP) | Expone la instancia a clientes MCP (Claude Code): buscar workflows, ver detalles, ejecutarlos y, en versiones recientes, construirlos | **Sí**: desarrollo asistido desde Claude Code |
| **Nodo MCP Server Trigger** | Publica un workflow concreto como herramienta MCP | Opcional, más adelante |
| Nodo MCP Client Tool | Un agente dentro de n8n consume MCP externos | No por ahora (encarece tokens) |

Según la documentación oficial:
- Se habilita en **Settings → Instance-level MCP → Enable MCP access** (requiere rol owner/admin).
- Doble opt-in: se habilita la instancia y luego **cada workflow individualmente**. Esto encaja con la regla de
  no exponer workflows existentes sin autorización.
- Endpoint: `https://<host>/mcp-server/http`; autenticación por **OAuth2** o **token de acceso personal**.
- En self-hosted también puede configurarse con variables de entorno.
- La función se anunció como beta; las herramientas para construir workflows llegaron en versiones 2.x
  recientes → **verificar la versión instalada** y la lista de herramientas en la referencia oficial.
- La documentación incluye un ejemplo específico para conectar **Claude Code**.

Fuentes: docs.n8n.io/connect/connect-to-n8n-mcp-server · docs.n8n.io/connect/connect-to-n8n-mcp-server/mcp-server-tools-reference ·
community.n8n.io "Introducing Instance-level MCP access in n8n (Beta)".

## Estado (2026-12-09)
- `.mcp.json` del proyecto creado: servidor `n8n` (HTTP) en `http://localhost:5678/mcp-server/http`, con el token
  tomado de la variable de entorno `N8N_MCP_TOKEN` (`${N8N_MCP_TOKEN}`). El token nunca se guarda en el repo.
- Verificación del 2026-12-09: owner de n8n **no creado** (`isInstanceOwnerSetUp=false`), endpoint MCP → 404
  (MCP desactivado) y `N8N_MCP_TOKEN` ausente. Pendiente del usuario.
- Segunda verificación (2026-12-09): owner creado (`isInstanceOwnerSetUp=true`), `mcp.access.enabled=true`
  (el endpoint responde 401 sin token, como se esperaba). `N8N_MCP_TOKEN` sigue sin guardarse: el token se pegó
  dentro del comando y quedó en el historial de PowerShell, así que hay que **rotarlo** (regenerarlo en n8n).
- **Conexión verificada (2026-12-09):** token válido; servidor "n8n MCP Server 1.2.0"; ~60 herramientas
  (búsqueda/ejecución/prueba de workflows, creación desde código SDK, data tables, agentes, skills, historial).
- **Prueba de humo OK:** `ap__hola_mundo` (id `BBlqik5RUqOPXSDN`) creado por MCP, **inactivo** (`not_published`);
  `test_workflow` → ejecución 1 `success`, salida `{"mensaje":"hola mundo", ...}`.
- **No verificado:** que un workflow sin `availableInMCP` quede oculto (solo existe un workflow en la instancia).
  Verificarlo cuando haya un workflow creado desde la UI.
- Al definir la variable de usuario hay que **abrir una sesión nueva** de Claude Code para que la herede.

## Configuración alternativa por CLI (referencia)
```powershell
# Token guardado como variable de entorno de usuario, nunca en el repo
claude mcp add --transport http n8n http://localhost:5678/mcp-server/http --header "Authorization: Bearer $env:N8N_MCP_TOKEN"
```
(Confirmar la sintaxis exacta con la página "MCP client examples" de la doc de n8n al momento de instalar.)

## Recomendación
- **Adoptar** el MCP oficial de instancia para desarrollo local, con un token de alcance mínimo.
- Habilitar MCP **solo** en los workflows del proyecto (prefijo de nombre `ap__`), nunca en workflows ajenos.
- No usar MCP para activar workflows ni para ejecutar envíos reales: eso sigue requiriendo autorización explícita.
- Servidores MCP comunitarios de terceros (p.ej. "n8n-mcp") quedan como alternativa solo si el oficial no
  cubre una necesidad; requieren revisión de seguridad antes de instalarse.

## Pruebas a realizar en la Fase 2
1. `claude mcp list` muestra n8n conectado.
2. Buscar workflows → solo aparecen los habilitados.
3. Ejecutar un workflow de prueba "hola mundo" (sin IA ni WhatsApp).
4. Verificar que un workflow no habilitado sea inaccesible.
