#!/bin/bash
set -e

echo "Starting OpenGRC container..."

# Refuse an operator-supplied ADMIN_PASSWORD that is a published default or
# too short. An empty ADMIN_PASSWORD is fine: one is generated.
check_admin_password() {
    if [ -z "${ADMIN_PASSWORD:-}" ]; then
        return 0
    fi

    case "$ADMIN_PASSWORD" in
        admin123|secure-admin-password)
            echo "Error: ADMIN_PASSWORD is a published default password. Set another one, or leave it empty to have one generated." >&2
            return 1
            ;;
    esac

    if [ "${#ADMIN_PASSWORD}" -lt 12 ]; then
        echo "Error: ADMIN_PASSWORD must be at least 12 characters. Set a longer one, or leave it empty to have one generated." >&2
        return 1
    fi
}

# Create the first admin user. With no ADMIN_PASSWORD set, generate a random one
# and print it once, before the account is created, so an interrupted start
# cannot lose it. A password the operator supplied is never printed. Either way
# the admin must change the password at first sign-in.
create_admin_user() {
    admin_email="${ADMIN_EMAIL:-admin@opengrc.local}"
    admin_password="${ADMIN_PASSWORD:-}"

    if [ -z "$admin_password" ]; then
        admin_password=$(php -r 'echo bin2hex(random_bytes(12));')
        if [ -z "$admin_password" ]; then
            echo "Error: could not generate an admin password." >&2
            return 1
        fi

        echo "=================================================================="
        echo " OpenGRC admin account"
        echo ""
        echo "   Email:    $admin_email"
        echo "   Password: $admin_password"
        echo ""
        echo " Sign in with this password. You will be asked to change it at"
        echo " first sign-in. It is shown only this once. If this first start"
        echo " fails, the next start generates a new one."
        echo "=================================================================="
    fi

    php artisan opengrc:create-user --require-password-reset -- "$admin_email" "$admin_password"

    unset admin_password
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
php artisan opengrc:rotate-default-admin-password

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

    # Generate APP_KEY if not set
    if [ -z "$APP_KEY" ]; then
        echo "Generating application key..."
        php artisan key:generate --force
    fi

    php artisan db:seed --class=SettingsSeeder --force
    create_admin_user
    php artisan db:seed --class=RolePermissionSeeder --force
    php artisan settings:set general.name "${APP_NAME:-OpenGRC}"
    php artisan settings:set general.url "${APP_URL:-http://localhost}"
    php artisan settings:set storage.driver private
    php artisan storage:link
fi

# Clear and cache config for production
echo "Caching configuration..."
php artisan config:cache
php artisan route:cache
php artisan view:cache

# Ensure storage directories have correct permissions
chown -R www-data:www-data /var/www/html/storage /var/www/html/bootstrap/cache
chmod -R 775 /var/www/html/storage /var/www/html/bootstrap/cache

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
