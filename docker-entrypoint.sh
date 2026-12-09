#!/usr/bin/env bash
set -euo pipefail

PORT="${PORT:-80}"

echo "[entrypoint] Configuring Apache to listen on 0.0.0.0:${PORT}..."
printf "Listen 0.0.0.0:%s\n" "${PORT}" > /etc/apache2/ports.conf

cat > /etc/apache2/sites-available/000-default.conf <<VHOST
<VirtualHost *:${PORT}>
    ServerAdmin webmaster@localhost
    DocumentRoot /var/www/html/public

    <Directory /var/www/html/public>
        Options Indexes FollowSymLinks
        AllowOverride All
        Require all granted
    </Directory>

    ErrorLog \${APACHE_LOG_DIR}/error.log
    CustomLog \${APACHE_LOG_DIR}/access.log combined
</VirtualHost>
VHOST

mkdir -p /var/www/html/logs
chown -R www-data:www-data /var/www/html/logs || true

RUN_MIGRATIONS="$(echo "${RUN_MIGRATIONS_ON_START:-false}" | tr '[:upper:]' '[:lower:]')"
if [[ "${RUN_MIGRATIONS}" == "true" || "${RUN_MIGRATIONS}" == "1" || "${RUN_MIGRATIONS}" == "yes" ]]; then
    echo "[entrypoint] Ensuring database '${DB_NAME:-alumni_istu}' exists and running migrations (host=${DB_HOST:-127.0.0.1} port=${DB_PORT:-3306} user=${DB_USER:-alumni_admin} ssl=${DB_SSL:-false})..."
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
