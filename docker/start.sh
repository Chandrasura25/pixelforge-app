#!/bin/sh
set -e
php artisan config:cache
php artisan route:cache
php artisan migrate --force

# Background: submits generations (with retries) and the every-minute webhook safety net.
php artisan queue:work --sleep=1 --max-time=3600 &
php artisan schedule:work &

exec php artisan serve --host=0.0.0.0 --port="${PORT:-10000}"
