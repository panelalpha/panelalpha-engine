#!/bin/sh
# Claims Kaneo's instance for the login the engine generated into
# ~/.panelalpha/app-credentials.env. Kaneo has no accounts until the first
# visitor signs up, and that first account is promoted to instance admin
# (promoteInitialAdministrator), so with nobody registered every visitor lands
# on the instance-admin sign-up form instead of a login page. This runs the
# app's own entrypoint in a container with no published port, waits for
# /api/health and then lets panelalpha-seed.mjs do the work through the app's
# own HTTP API; the app service starts only after this exits 0, so nobody can
# register first.
set -eu
: "${KANEO_ADMIN_EMAIL:?missing}" "${KANEO_ADMIN_PASSWORD:?missing}"

# The image's own start: AUTH_SECRET/DATABASE_URL from the container's env,
# the API on 127.0.0.1:1337, nginx serving it on 5173. The seed talks to 5173,
# the same way a browser reaches the API.
/usr/local/bin/kaneo-entrypoint.sh >/tmp/panelalpha-seed-app.log 2>&1 &
APP_PID=$!
trap 'kill "$APP_PID" 2>/dev/null || true' EXIT INT TERM

i=0
until wget -q -O /dev/null http://127.0.0.1:5173/api/health 2>/dev/null; do
    i=$((i + 1))
    if [ "$i" -ge 120 ] || ! kill -0 "$APP_PID" 2>/dev/null; then
        echo "kaneo: the API never became healthy" >&2
        cat /tmp/panelalpha-seed-app.log >&2
        exit 1
    fi
    sleep 1
done

node /panelalpha-seed.mjs
