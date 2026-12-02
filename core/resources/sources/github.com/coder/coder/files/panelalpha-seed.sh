#!/bin/bash
# Creates Coder's first user, its Owner (the /setup page's call,
# POST /api/v2/users/first), with the login the engine generated into
# ~/.panelalpha/app-credentials.env. Runs `coder server` in the background in
# a container with no published port, so nobody else can reach /setup
# meanwhile; the app service starts only after this exits 0. A deployment
# that already has its first user is left alone (GET /api/v2/users/first
# answers 200 then), and a password changed later is never touched.
set -euo pipefail
: "${CODER_ADMIN_USERNAME:?missing}" "${CODER_ADMIN_EMAIL:?missing}" "${CODER_ADMIN_PASSWORD:?missing}"
URL=http://127.0.0.1:7080

/opt/coder server &
PID=$!
trap 'kill "$PID" 2>/dev/null; wait "$PID" 2>/dev/null || true' EXIT

for _ in $(seq 1 180); do
    curl -fs -o /dev/null "$URL/healthz" && break
    kill -0 "$PID" 2>/dev/null || { echo "coder: the server stopped" >&2; exit 1; }
    sleep 1
done
curl -fsS -o /dev/null "$URL/healthz"

first() { curl -s -o /dev/null -w '%{http_code}' "$URL/api/v2/users/first"; }

if [ "$(first)" = 404 ]; then
    # The values are the engine's: a username, an e-mail and letters/digits.
    code=$(printf '{"email":"%s","username":"%s","name":"Admin","password":"%s","trial":false}' \
            "$CODER_ADMIN_EMAIL" "$CODER_ADMIN_USERNAME" "$CODER_ADMIN_PASSWORD" \
        | curl -s -o /tmp/seed.json -w '%{http_code}' -H 'Content-Type: application/json' \
            --data-binary @- "$URL/api/v2/users/first")
    echo "coder: first user answered $code for $CODER_ADMIN_USERNAME"
    [ "$code" = 201 ] || { cat /tmp/seed.json >&2; exit 1; }
else
    echo "coder: the first user already exists, setup is closed"
fi

[ "$(first)" = 200 ] || { echo "coder: /setup is still open" >&2; exit 1; }
