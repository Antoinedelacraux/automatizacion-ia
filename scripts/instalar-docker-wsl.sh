#!/usr/bin/env bash
# Instala Docker Engine + Compose plugin en Ubuntu (WSL2) desde el repositorio oficial de Docker.
# Uso (dentro de Ubuntu):        bash instalar-docker-wsl.sh [usuario_linux]
# Uso desde Windows como root:   wsl -d Ubuntu-24.04 -u root -- bash instalar-docker-wsl.sh <usuario_linux>
# [usuario_linux] es quien podrá usar docker sin sudo (por defecto, el usuario actual).
# No modifica nada fuera de la distro.
set -euo pipefail

TARGET_USER="${1:-${SUDO_USER:-$USER}}"
if ! id "$TARGET_USER" >/dev/null 2>&1; then
  echo "ERROR: el usuario '$TARGET_USER' no existe en Ubuntu."
  exit 1
fi

echo "==> Verificando systemd"
if [ "$(ps -p 1 -o comm=)" != "systemd" ]; then
  echo "ERROR: systemd no está activo. Agrega a /etc/wsl.conf:"
  echo "  [boot]"
  echo "  systemd=true"
  echo "Luego, en PowerShell: wsl --shutdown, y vuelve a abrir Ubuntu."
  exit 1
fi

if command -v docker >/dev/null 2>&1; then
  echo "Docker ya está instalado: $(docker --version). Solo se asegura el grupo docker."
  sudo usermod -aG docker "$TARGET_USER"
  exit 0
fi

echo "==> Dependencias"
sudo apt-get update
sudo apt-get install -y ca-certificates curl

echo "==> Clave GPG y repositorio oficial de Docker"
sudo install -m 0755 -d /etc/apt/keyrings
sudo curl -fsSL https://download.docker.com/linux/ubuntu/gpg -o /etc/apt/keyrings/docker.asc
sudo chmod a+r /etc/apt/keyrings/docker.asc
CODENAME="$(. /etc/os-release && echo "${UBUNTU_CODENAME:-$VERSION_CODENAME}")"
echo "deb [arch=$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/docker.asc] https://download.docker.com/linux/ubuntu ${CODENAME} stable" \
  | sudo tee /etc/apt/sources.list.d/docker.list >/dev/null

echo "==> Instalando Docker Engine y Compose"
sudo apt-get update
sudo apt-get install -y docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin

echo "==> Permitir docker sin sudo para $TARGET_USER"
sudo usermod -aG docker "$TARGET_USER"

echo "==> Habilitando el servicio"
sudo systemctl enable --now docker

echo "==> Verificación"
sudo docker --version
sudo docker compose version
sudo docker run --rm hello-world

echo
echo "LISTO. Cierra esta ventana y, en PowerShell, ejecuta 'wsl --shutdown' para que el grupo docker se aplique."
