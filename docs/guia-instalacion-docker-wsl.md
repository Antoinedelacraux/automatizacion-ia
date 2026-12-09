# Guía: instalar Docker Engine en WSL2 (Fase 2, paso 1)

Decisión: [ADR-001](adr/001-docker-engine-en-wsl2.md). Tiempo estimado: 15–25 min. Costo: $0.
Lo ejecuta **el usuario**, porque hay que crear un usuario y una contraseña de Linux y usar `sudo`.

## Paso 1 — Instalar Ubuntu 24.04 en D: (PowerShell en Windows)
Descarga la distro desde Microsoft (~0,5–1 GB) y la guarda en `D:\WSL\Ubuntu-24.04`.
```powershell
wsl --install -d Ubuntu-24.04 --location D:\WSL\Ubuntu-24.04
```
Al terminar se abre Ubuntu y pide **crear un usuario y una contraseña de Linux**. Guárdalos en tu gestor de
contraseñas; no los compartas en el chat.

> **Incidente 2026-12-09:** la creación del usuario (OOBE) se interrumpió y la distro quedó con `root` como
> usuario por defecto. Además, el comando del paso 2 se ejecutó en PowerShell (allí `wslpath` no existe).
> Solución: crear el usuario manualmente (paso 1b) y ejecutar el script desde Windows como root (paso 2).

## Paso 1b — Si Ubuntu abre como `root`: crear tu usuario (PowerShell)
```powershell
wsl -d Ubuntu-24.04 -u root -- adduser TU_USUARIO
```
```powershell
wsl -d Ubuntu-24.04 -u root -- usermod -aG sudo TU_USUARIO
```
```powershell
wsl --manage Ubuntu-24.04 --set-default-user TU_USUARIO
```

## Paso 2 — Instalar Docker
Desde Windows, como root de la distro (no pide contraseña); lo puede ejecutar Claude Code con tu autorización:
```powershell
wsl -d Ubuntu-24.04 -u root -- bash <ruta-linux-del-script> TU_USUARIO
```
El script:
- verifica systemd;
- agrega el repositorio oficial `download.docker.com` con su clave GPG;
- instala `docker-ce`, `containerd.io`, `docker-buildx-plugin` y `docker-compose-plugin`;
- agrega tu usuario al grupo `docker`, habilita el servicio y ejecuta `hello-world`.

## Paso 3 — Reiniciar WSL (PowerShell)
```powershell
wsl --shutdown
```

## Paso 4 — Verificación (la puede hacer Claude Code)
```powershell
wsl -d Ubuntu-24.04 -- docker version
```
```powershell
wsl -d Ubuntu-24.04 -- docker compose version
```

## Opcional — Limitar los recursos de WSL
Por defecto, WSL puede usar hasta el 50 % de la RAM. Para fijar un límite, crea `%USERPROFILE%\.wslconfig` con:
```
[wsl2]
memory=8GB
processors=4
```
y ejecuta `wsl --shutdown`. (Claude Code no crea este archivo sin tu autorización.)

## Problemas frecuentes
| Síntoma | Solución |
|---|---|
| `systemd no está activo` | Agrega `[boot]` y `systemd=true` en `/etc/wsl.conf`, luego `wsl --shutdown` |
| `permission denied ... docker.sock` | No se aplicó el grupo docker: `wsl --shutdown` y vuelve a abrir |
| `--location` no reconocido | Actualiza WSL: `wsl --update` |
