#!/bin/sh
# The install one-shot (overrides/docker-compose.override.yml): what ./cmd
# install does between `up php` and `up -d`, then the engine's login for the
# seeded admin. Every step is safe to repeat: composer keeps a matching
# vendor/, migrate skips what ran, every seeder checks before it writes, and
# the login only replaces a seeded password.
set -e
cd /var/www

# About 150 packages come from GitHub's zipball API, which now and then answers
# one of them with a 500 or 504; composer does not retry that itself, and
# what it already fetched is in the cache volume for the next try.
attempt=1
until composer install --optimize-autoloader --no-interaction --no-progress; do
    if [ "$attempt" -ge 3 ]; then
        echo "[dootask] composer install failed $attempt times" >&2
        exit 1
    fi
    attempt=$((attempt + 1))
    echo "[dootask] composer install failed, trying again ($attempt of 3)" >&2
    sleep 10
done

php artisan migrate --seed --force
php panelalpha/dootask-login.php
