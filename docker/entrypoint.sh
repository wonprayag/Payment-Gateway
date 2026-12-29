#!/usr/bin/env bash
set -euo pipefail

cd /var/www/html

export HOME=/tmp
export PGSSLCERT=/tmp/nonexistent

PORT="${PORT:-10000}"
sed "s/__PORT__/${PORT}/g" /etc/nginx/http.d/default.conf.template > /etc/nginx/http.d/default.conf

# Normalize APP_KEY if Render's generateValue created a raw string instead of base64:...
if [ -n "${APP_KEY:-}" ] && [[ "${APP_KEY}" != base64:* ]]; then
    export APP_KEY="base64:$(php -r 'echo base64_encode(hash("sha256", getenv("APP_KEY"), true));')"
fi

# Ensure Laravel runtime directories exist and are writable by www-data
mkdir -p \
    storage/app/public \
    storage/framework/cache/data \
    storage/framework/sessions \
    storage/framework/views \
    storage/logs \
    bootstrap/cache

# If using SQLite (e.g., on a Render Persistent Disk at /var/data/database.sqlite),
# ensure the database directory and file exist with proper ownership.
if [ "${DB_CONNECTION:-}" = "sqlite" ] && [ -n "${DB_DATABASE:-}" ]; then
    mkdir -p "$(dirname "${DB_DATABASE}")"
    touch "${DB_DATABASE}"
    chown -R www-data:www-data "$(dirname "${DB_DATABASE}")"
fi

chown -R www-data:www-data storage bootstrap/cache

# Ensure .env exists for public/index.php's cPanel-style mount check (config:cache uses container env vars)
if [ ! -f .env ]; then
    touch .env
    chown www-data:www-data .env
    chmod 640 .env
fi

# Create public/storage symlink if absent
php artisan storage:link --force >/dev/null 2>&1 || true

# Clear any stale cached files before reading runtime env vars
php artisan config:clear >/dev/null 2>&1 || true
php artisan route:clear >/dev/null 2>&1 || true
php artisan view:clear >/dev/null 2>&1 || true

# Wait briefly for external/managed database to accept connections
if [ "${AUTO_MIGRATE:-true}" = "true" ]; then
    echo "[entrypoint] Waiting for database connection..."
    for i in $(seq 1 15); do
        if php -r '
            require "vendor/autoload.php";
            $app = require "bootstrap/app.php";
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            Illuminate\Support\Facades\DB::connection()->getPdo();
        ' >/dev/null 2>&1; then
            echo "[entrypoint] Database connected."
            break
        fi
        sleep 2
    done

    echo "[entrypoint] Running migrations..."
    php artisan migrate --force --no-interaction
fi

# Optionally bootstrap an initial admin account from env vars (idempotent)
if [ -n "${ADMIN_EMAIL:-}" ] && [ -n "${ADMIN_PASSWORD:-}" ]; then
    php -r '
        require "vendor/autoload.php";
        $app = require "bootstrap/app.php";
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        $email = getenv("ADMIN_EMAIL");
        $password = getenv("ADMIN_PASSWORD");
        $name = getenv("ADMIN_NAME") ?: "Admin";
        if (strlen($password) < 10) {
            fwrite(STDERR, "[entrypoint] ADMIN_PASSWORD must be at least 10 characters; skipping admin bootstrap.\n");
            exit(0);
        }
        $user = App\Models\User::firstOrCreate(
            ["email" => $email],
            ["name" => $name, "password" => $password, "role" => "admin", "is_active" => true]
        );
        if (!$user->isAdmin()) {
            $user->forceFill(["role" => "admin", "is_active" => true])->save();
        }
        if (!$user->api_key) {
            $user->regenerateApiCredentials();
        }
        echo "[entrypoint] Admin user ready: {$email}\n";
    '
fi

# Cache configuration, routes, and views for production performance
php artisan config:cache
php artisan route:cache
php artisan view:cache

echo "[entrypoint] Starting supervisord on port ${PORT}..."
exec /usr/bin/supervisord -c /etc/supervisor/conf.d/supervisord.conf
