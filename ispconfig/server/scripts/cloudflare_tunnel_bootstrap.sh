#!/usr/bin/env bash
#
# Bootstrap script for the ISPConfig Cloudflare Tunnel module.
# Installs the cloudflared binary and writes the systemd service.
#
# Usage: bash /usr/local/ispconfig/server/scripts/cloudflare_tunnel_bootstrap.sh

set -e

ARCH="$(uname -m)"
case "$ARCH" in
	x86_64|amd64) CLOUDFLARED_ARCH="amd64" ;;
	aarch64|arm64) CLOUDFLARED_ARCH="arm64" ;;
	*) echo "Unsupported architecture: $ARCH"; exit 1 ;;
esac

BINARY="/usr/local/bin/cloudflared"
VERSION="2024.12.2"

echo ">> Installing cloudflared (${CLOUDFLARED_ARCH})..."
if ! command -v cloudflared >/dev/null 2>&1 && [ ! -f "$BINARY" ]; then
	curl -fsSL -o "$BINARY" "https://github.com/cloudflare/cloudflared/releases/latest/download/cloudflared-linux-${CLOUDFLARED_ARCH}"
	chmod +x "$BINARY"
fi
if [ ! -x "$BINARY" ]; then
	echo ">> cloudflared installation failed, binary not executable."
	exit 1
fi

echo ">> cloudflared version: $($BINARY --version)"

echo ">> Writing systemd service..."
cat > /etc/systemd/system/cloudflared.service <<'EOF'
[Unit]
Description=Cloudflare Tunnel
After=network-online.target
Wants=network-online.target

[Service]
Type=simple
ExecStart=/usr/local/bin/cloudflared tunnel run
Restart=on-failure
RestartSec=5
NoNewPrivileges=yes

[Install]
WantedBy=multi-user.target
EOF

systemctl daemon-reload
systemctl enable cloudflared >/dev/null 2>&1 || true
echo ">> Done. The service is started automatically once a tunnel token is saved in the panel (Tunnel Settings)."
