#!/bin/sh
set -e

export NGINX_HTTP_PORT="${PORT:-${NGINX_HTTP_PORT:-10000}}"

cd "${APP_BASE_DIR:-/var/www/html}"

# Tulis string JSON FIREBASE_CREDENTIALS dari Render ke file lokal secara otomatis
case "$FIREBASE_CREDENTIALS" in
    \{*)
        mkdir -p storage/app/firebase
        printf '%s' "$FIREBASE_CREDENTIALS" > storage/app/firebase/firebase-credentials.json
        chown www-data:www-data storage/app/firebase/firebase-credentials.json
        chmod 600 storage/app/firebase/firebase-credentials.json
        export FIREBASE_CREDENTIALS="/var/www/html/storage/app/firebase/firebase-credentials.json"
        ;;
esac

echo "[entrypoint] NGINX listening on 0.0.0.0:${NGINX_HTTP_PORT}"

# Queue worker untuk Upstash Redis (berjalan sebagai www-data dengan jeda 10 detik)
(
    while true; do
        su -s /bin/sh www-data -c "php artisan queue:work redis --sleep=10 --tries=3 --max-time=3600" || true
        echo "[entrypoint] queue worker exited, restarting in 5s"
        sleep 5
    done
) &

# Laravel scheduler (berjalan sebagai www-data)
su -s /bin/sh www-data -c "php artisan schedule:work" &

exec docker-php-serversideup-entrypoint "$@"