#!/usr/bin/env bash
set -euo pipefail

PORT="${PORT:-80}"

echo "[entrypoint] Configuring Apache to listen on 0.0.0.0:${PORT}..."
cat > /etc/apache2/ports.conf <<EOF
Listen 0.0.0.0:${PORT}
