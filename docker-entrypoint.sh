#!/usr/bin/env bash
set -euo pipefail

# ==============================================================================
# AlumniIstü Docker Entrypoint (Render.com Dynamic $PORT + Boot Migrations)
# ==============================================================================

PORT="${PORT:-80}"

# 1. Dynamically bind Apache to 0.0.0.0:$PORT (Render injects PORT=10000; local uses 80)
echo "[entrypoint] Configuring Apache to listen on 0.0.0.0:${PORT}..."
cat > /etc/apache2/ports.conf <<EOF
Listen 0.0.0.0:${PORT}
EOF

sed -ri "s/<VirtualHost \*:[0-9]+>/<VirtualHost *:${PORT}>/g" /etc/apache2/sites-available/*.conf

# 2. Ensure logs directory exists and is writable by www-data
mkdir -p /var/www/html/logs
chown -R www-data:www-data /var/www/html/logs || true

# 3. Optionally execute idempotent database migrations on startup
RUN_MIGRATIONS="$(echo "${RUN_MIGRATIONS_ON_START:-false}" | tr '[:upper:]' '[:lower:]')"
if [[ "${RUN_MIGRATIONS}" == "true" || "${RUN_MIGRATIONS}" == "1" || "${RUN_MIGRATIONS}" == "yes" ]]; then
    echo "[entrypoint] RUN_MIGRATIONS_ON_START=true — running idempotent database migrations..."
    MAX_RETRIES="${MIGRATION_MAX_RETRIES:-5}"
    RETRY_DELAY="${MIGRATION_RETRY_DELAY:-2}"
    ATTEMPT=1

    while [[ "${ATTEMPT}" -le "${MAX_RETRIES}" ]]; do
        if php /var/www/html/database/migrate.php up; then
            echo "[entrypoint] Database migrations completed cleanly."
            break
        fi

        if [[ "${ATTEMPT}" -eq "${MAX_RETRIES}" ]]; then
            echo "[entrypoint] WARNING: Database migrations did not complete after ${MAX_RETRIES} attempts; continuing startup so /api/health can report diagnostics." >&2
            break
        fi

        echo "[entrypoint] Migration attempt ${ATTEMPT}/${MAX_RETRIES} failed; retrying in ${RETRY_DELAY}s..." >&2
        sleep "${RETRY_DELAY}"
        ATTEMPT=$((ATTEMPT + 1))
    done
fi

echo "[entrypoint] Starting Apache HTTP Server on 0.0.0.0:${PORT}..."
exec "$@"
