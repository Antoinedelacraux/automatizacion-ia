# ADR-001 — Docker Engine dentro de WSL2 (Ubuntu 24.04) en la unidad D:

Fecha: 2026-12-08 · Estado: **Aceptada** (elegida por el usuario)

## Resultado de la instalación (2026-12-09)
- Ubuntu 24.04 LTS (WSL2) en `D:\WSL\Ubuntu-24.04`; usuario por defecto `marchues` (grupos sudo y docker).
- Docker Engine 29.10.1, containerd 2.4.2, Buildx 0.39.1, Compose 5.8.1, del repositorio oficial de Docker.
- Servicio `docker` habilitado y activo con systemd; `hello-world` funcionó (la imagen se eliminó después).
- Disco virtual: 2,26 GB.

## Mantener WSL activo (hallazgo del 2026-12-09)
Comprobado: unos segundos después de cerrar la última sesión, WSL detiene Ubuntu y con ella Docker. Los datos
persisten en los volúmenes y los contenedores vuelven a arrancar con la siguiente llamada a `wsl`, pero mientras
tanto n8n no responde, lo que rompe los webhooks y las tareas programadas.

**Aplicado el 2026-12-09 con autorización del usuario.** Verificado: tras `wsl --shutdown` y arrancar la tarea, los
contenedores siguieron activos después de 75 s sin sesiones; WSL quedó con 7,8 GiB de RAM.
- Archivo: `%USERPROFILE%\.wslconfig`.
- Tarea programada: `WSL-Ubuntu-KeepAlive` (al iniciar sesión, usuario actual, sin privilegios elevados), que ejecuta
  `conhost.exe --headless wsl.exe -d Ubuntu-24.04 --exec sleep infinity`.
- Para revertir: `Unregister-ScheduledTask -TaskName WSL-Ubuntu-KeepAlive`, borrar `.wslconfig` y ejecutar `wsl --shutdown`.

Configuración aplicada:
1. Crear `%USERPROFILE%\.wslconfig`:
   ```
   [wsl2]
   instanceIdleTimeout=-1
   vmIdleTimeout=-1
   memory=8GB
   ```
2. Respaldo: crear una tarea programada al iniciar sesión que ejecute
   `wsl.exe -d Ubuntu-24.04 --exec sleep infinity` en segundo plano (mantiene la distro viva y arranca Docker con Windows).
3. Aplicar con `wsl --shutdown`, que cierra cualquier terminal WSL abierta.

## Contexto
- Docker no está instalado. WSL 3.0.5 está activo con WSL2 por defecto, pero sin distribuciones.
- C: tiene ~35 GB libres; D: tiene ~223 GB libres y está casi vacía.
- Docker Desktop requiere licencia paga en empresas grandes (más de 250 empleados o más de USD 10 M de ingresos).

## Decisión
- Instalar **Ubuntu 24.04 LTS** en WSL2, con el disco virtual en `D:\WSL\Ubuntu-24.04`.
- Instalar **Docker Engine + Docker Compose plugin** desde el repositorio apt oficial de Docker, sin Docker Desktop.
- Usar systemd (activo por defecto en Ubuntu 24.04 para WSL) para que el demonio de Docker arranque con la distro.
- Los volúmenes de datos (Postgres, n8n) son volúmenes de Docker y viven dentro del disco de la distro, en D:.
- Claude Code (en Windows) ejecuta Docker mediante `wsl -d Ubuntu-24.04 -- docker ...`.

## Alternativas descartadas
- Docker Desktop: posible costo de licencia y más consumo de recursos.
- Podman: menos compatible con los ejemplos de n8n y de Evolution API.
- Ubuntu 26.04: es más reciente; se prefiere 24.04 por su madurez con Docker.

## Consecuencias
- Costo $0. Sin interfaz gráfica de Docker: todo se maneja por CLI.
- Los contenedores solo corren mientras la distro WSL esté activa. Para el arranque automático con Windows hará
  falta una tarea programada; se decidirá en la Fase 7.
- Los puertos publicados en `127.0.0.1` dentro de WSL se reenvían al `localhost` de Windows (localhostForwarding
  por defecto). Se verificará en la prueba de humo.
- La instalación requiere que el usuario cree el usuario y la contraseña de Linux y ejecute `sudo`; Claude Code no
  introduce contraseñas.
