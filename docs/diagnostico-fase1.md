# Diagnóstico del entorno — Fase 1

Fecha: 2026-12-08 · Modo: **solo lectura** (no se instaló, detuvo ni modificó nada del sistema).

## 1. Sistema
| Elemento | Resultado |
|---|---|
| SO | Windows 11 Pro 10.0.26300 |
| CPU / RAM | 12 hilos lógicos · 31,7 GB RAM (suficiente para n8n + Postgres + Evolution) |
| Disco C: libre | ~37 GB (**justo**: Docker Desktop + WSL + imágenes ≈ 10–15 GB) |
| Hipervisor | Presente (`HypervisorPresent=True`) → virtualización utilizable |

## 2. Herramientas
| Herramienta | Estado | Versión |
|---|---|---|
| Claude Code | En uso vía app de escritorio (Agent SDK 0.3.335, app 18.35363.2) | CLI `claude` **no** está en el PATH |
| Node.js | ✅ Instalado | v24.19.0 (npm 11.17.0) |
| Git | ✅ Instalado | 2.55.0.windows.3 · **sin** `user.name` global configurado |
| Python | ✅ Instalado | 3.13 |
| Docker / Docker Compose | ❌ **No instalado** | — |
| WSL | Habilitado, **sin distribuciones** | — |
| n8n | ❌ No instalado (ni global npm, ni `~/.n8n`) | — |
| PostgreSQL / psql | ❌ No instalado | — |
| Redis | ❌ No instalado | — |
| Evolution API | ❌ No existe | — |
| npm globales | appium 3.8.0, newman 6.2.3 | — |

## 3. Servicios existentes (NO tocar)
| Puerto | Proceso | Observación |
|---|---|---|
| 1434 (::1) | sqlservr — servicio `MSSQLSERVER` (automático) | SQL Server local |
| 3306 / 33060 | mysqld | MySQL local |
| 8000 (127.0.0.1) | php -S (proyecto con `public/`) | Servidor de desarrollo PHP |
| 8010 (127.0.0.1) | php artisan serve — `Documents\Projects\system_pl_mejorado` | Proyecto Laravel |
| 7070 | AnyDesk | Acceso remoto |
| 135/139/445/5040/7680 | Windows | Sistema |

## 4. Puertos propuestos para el proyecto (sin conflicto)
| Servicio | Puerto host | Libre |
|---|---|---|
| n8n | 5678 | ✅ |
| PostgreSQL | 5433 (interno 5432) | ✅ (5432 también libre; se usa 5433 por prudencia) |
| Redis | 6380 (interno 6379) | ✅ |
| Evolution API | 8081 (interno 8080) | ✅ |

Todos publicados solo en `127.0.0.1`.

## 5. Bloqueantes para la Fase 2
1. ~~**Docker no instalado**~~ → **Resuelto el 2026-12-09** con Docker Engine en WSL2 (ADR-001). Texto original:
   **Docker Desktop no instalado** (requiere instalación con privilegios de administrador y reinicio; la licencia
   de Docker Desktop es gratuita para uso personal/empresas pequeñas — verificar si la empresa supera
   250 empleados o USD 10 M de ingresos, caso en que requiere suscripción paga). Alternativas sin costo:
   Docker Engine dentro de una distro WSL2 (Ubuntu) o Podman.
2. **Espacio en disco** ~37 GB libres: recomendable liberar espacio o ubicar los datos de WSL/Docker en otra unidad.
3. **Claude API key** inexistente en el entorno: necesaria para la Fase 3 (genera costo por uso).
4. Git sin identidad global configurada.
5. Ubicación del proyecto: hoy está en una carpeta temporal de esta sesión; conviene moverlo, por ejemplo, a
   `Documents\Projects\` y crear el repositorio Git ahí.
