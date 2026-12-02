#!/bin/bash
# Registers Kavita's first user, its admin, from ~/.panelalpha/app-credentials.env
# (KAVITA_ADMIN_USERNAME / KAVITA_ADMIN_EMAIL / KAVITA_ADMIN_PASSWORD). Runs the
# image's own server in a container with no published port and posts the app's
# own first-user registration, POST /api/account/register, the call the
# /registration/register screen a bare deploy sends every visitor to makes, then
# signs in with it (POST /api/account/login).
#
# Kavita refuses that registration once an admin exists, so on an install that
# already has one this only signs in and says so. A password the owner changed
# afterwards is not overwritten and does not fail the deploy.
set -eu
: "${KAVITA_ADMIN_USERNAME:?missing}" "${KAVITA_ADMIN_EMAIL:?missing}" "${KAVITA_ADMIN_PASSWORD:?missing}"
URL=http://127.0.0.1:5000

# The values never reach a command line: the JSON goes to curl on stdin.
json() {
    printf '{"username":"%s","email":"%s","password":"%s"}' \
        "$KAVITA_ADMIN_USERNAME" "$KAVITA_ADMIN_EMAIL" "$KAVITA_ADMIN_PASSWORD"
}
post() {
    json | curl -s -o "$2" -w '%{http_code}' -X POST \
        -H 'Content-Type: application/json' --data-binary @- "$URL$1"
}
admin_exists() {
    [ "$(curl -fsS "$URL/api/admin/exists" | tr -d '[:space:]')" = "true" ]
}

cd /kavita
./Kavita >/tmp/kavita-seed.log 2>&1 &
PID=$!

for _ in $(seq 1 180); do
    curl -fs -o /dev/null "$URL/api/health" && break
    sleep 1
done
if ! curl -fsS -o /dev/null "$URL/api/health"; then
    echo "kavita: the server did not answer /api/health within 180 s" >&2
    tail -n 30 /tmp/kavita-seed.log >&2
    exit 1
fi

registered=0
if admin_exists; then
    echo "kavita: an admin already exists"
else
    code=$(post /api/account/register /tmp/kavita-register.json)
    echo "kavita: first-user registration answered $code for $KAVITA_ADMIN_USERNAME"
    if [ "$code" != "200" ]; then
        head -c 400 /tmp/kavita-register.json >&2; echo >&2
        tail -n 30 /tmp/kavita-seed.log >&2
        exit 1
    fi
    registered=1
fi

code=$(post /api/account/login /tmp/kavita-login.json)
if [ "$code" != "200" ]; then
    if [ "$registered" = "1" ]; then
        echo "kavita: sign-in as $KAVITA_ADMIN_USERNAME answered $code" >&2
        head -c 400 /tmp/kavita-login.json >&2; echo >&2
        exit 1
    fi
    echo "kavita: $KAVITA_ADMIN_USERNAME exists with another password; left as it is"
    exit 0
fi
admin_exists || { echo "kavita: no admin after registration" >&2; exit 1; }
echo "kavita: $KAVITA_ADMIN_USERNAME signs in; first-user registration is closed"

# Stop the server the way a container stop would, so SQLite is flushed before
# the app service opens the same database.
kill -TERM "$PID" 2>/dev/null || true
for _ in $(seq 1 30); do
    kill -0 "$PID" 2>/dev/null || break
    sleep 1
done
kill -KILL "$PID" 2>/dev/null || true
wait "$PID" 2>/dev/null || true
exit 0
