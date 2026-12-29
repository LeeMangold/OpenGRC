#!/bin/bash
set -e

echo "Starting OpenGRC container..."

# A key generated here would be lost with the container, along with everything encrypted by it
if [ -z "$APP_KEY" ]; then
    echo "Error: APP_KEY is not set. Generate one with: echo \"base64:\$(openssl rand -base64 32)\"" >&2
    exit 1
fi

# The first administrator's password must be set, not a published default, and
# long enough.
check_admin_password() {
    case "${ADMIN_PASSWORD:-}" in
        "")
            echo "Error: ADMIN_PASSWORD is not set. It is needed to create the first administrator." >&2
            return 1
            ;;
        *[![:space:]]*) ;;
        *)
            echo "Error: ADMIN_PASSWORD contains only whitespace. Set another one." >&2
            return 1
            ;;
    esac

    case "$ADMIN_PASSWORD" in
        admin123|secure-admin-password)
            echo "Error: ADMIN_PASSWORD is a published default password. Set another one." >&2
            return 1
            ;;
    esac

    if [ "${#ADMIN_PASSWORD}" -lt 12 ]; then
        echo "Error: ADMIN_PASSWORD must be at least 12 characters." >&2
        return 1
    fi
}

# Wait for database to be ready (if using external database)
if [ -n "$DB_HOST" ]; then
    echo "Waiting for database connection..."
    max_attempts=30
    attempt=0
    while [ $attempt -lt $max_attempts ]; do
        if php -r "
            try {
                \$dsn = 'mysql:host=' . getenv('DB_HOST') . ';port=' . (getenv('DB_PORT') ?: 3306) . ';dbname=' . getenv('DB_DATABASE');
                new PDO(\$dsn, getenv('DB_USERNAME'), getenv('DB_PASSWORD'));
                echo 'ok';
            } catch (Exception \$e) {
                exit(1);
            }
        " 2>/dev/null | grep -q "ok"; then
            echo "Database connected."
            break
        fi
        attempt=$((attempt + 1))
        echo "Waiting for database... (attempt $attempt/$max_attempts)"
        sleep 2
    done
    if [ $attempt -eq $max_attempts ]; then
        echo "Warning: Could not connect to database after $max_attempts attempts. Continuing anyway..."
    fi
fi

# Run database migrations
echo "Running database migrations..."
php artisan migrate --force

# Replace any account password that is still a published default (admin123,
# or secure-admin-password from an old .env.docker.example). Prints the new
# password once per account it changes, and nothing otherwise.
php artisan opengrc:rotate-default-admin-password --password-only

# Seed and create admin user only on first run (check if users table is empty)
USER_COUNT=$(php -r "
    \$dsn = 'mysql:host=' . getenv('DB_HOST') . ';port=' . (getenv('DB_PORT') ?: 3306) . ';dbname=' . getenv('DB_DATABASE');
    \$pdo = new PDO(\$dsn, getenv('DB_USERNAME'), getenv('DB_PASSWORD'));
    echo \$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
" 2>/dev/null || echo "0")

if [ "$USER_COUNT" = "0" ]; then
    echo "First run detected - seeding database and creating admin user..."

    # Stop before anything is created if the supplied password is weak.
    check_admin_password || exit 1

    php artisan db:seed --class=SettingsSeeder --force
    php artisan opengrc:create-user --require-password-reset -- "${ADMIN_EMAIL:-admin@opengrc.local}" "$ADMIN_PASSWORD"
    php artisan db:seed --class=RolePermissionSeeder --force
    php artisan settings:set general.name "${APP_NAME:-OpenGRC}"
    php artisan settings:set general.url "${APP_URL:-http://localhost}"
    php artisan settings:set storage.driver private
    php artisan storage:link
fi

# Move uploads of internal records that older versions stored in public storage.
# Must run before the permissions of the storage directories are set below.
php artisan opengrc:secure-files \
    || echo "Warning: some uploaded files are still in public storage. To try again, run: php artisan opengrc:secure-files" >&2

# Clear and cache config for production
echo "Caching configuration..."
php artisan config:cache
php artisan route:cache
php artisan view:cache

# Ensure storage directories have correct permissions
chown -R www-data:www-data /var/www/html/storage /var/www/html/bootstrap/cache
chmod -R 770 /var/www/html/storage /var/www/html/bootstrap/cache

# Create PHP-FPM run directory if it doesn't exist
mkdir -p /run/php

# Start cron daemon
echo "Starting cron..."
service cron start

# Start PHP-FPM
echo "Starting PHP-FPM..."
service php8.4-fpm start

# Start Apache in foreground
echo "Starting Apache..."
exec apache2ctl -D FOREGROUND
