#!/bin/sh
# Gives Casdoor's built-in/admin the password the engine generated into
# ~/.panelalpha/app-credentials.env. Casdoor creates that admin without a
# password and its welcome page lets the first visitor set one; this runs the
# server privately (no published port) with initAdminPassword, which Casdoor
# uses when it creates the database, and for a database that already exists
# with the admin still waiting sets it through Casdoor's own
# POST /api/init-admin-password. The app service starts only after this exits 0.
set -eu
: "${CASDOOR_ADMIN_USERNAME:?missing}" "${CASDOOR_ADMIN_PASSWORD:?missing}"
api=http://127.0.0.1:8000/api

initAdminPassword="$CASDOOR_ADMIN_PASSWORD" /server &
pid=$!

up=0
i=0
while [ $i -lt 180 ]; do
    if curl -fsS -o /dev/null "$api/health" 2>/dev/null; then up=1; break; fi
    kill -0 "$pid" 2>/dev/null || break
    sleep 1
    i=$((i + 1))
done
if [ $up -ne 1 ]; then
    echo "casdoor: the server never became healthy" >&2
    exit 1
fi

# Casdoor answers indented JSON; the checks below read it without whitespace.
status="$(curl -fsS "$api/get-init-admin-status" | tr -d '[:space:]')"
case "$status" in
    *'"data":true'*)
        # The database is older than the login: the admin still waits for its
        # first password. The password goes over stdin, not the command line.
        answer="$(printf '%s' "$CASDOOR_ADMIN_PASSWORD" | curl -fsS -X POST --data-urlencode 'password@-' "$api/init-admin-password" | tr -d '[:space:]')"
        case "$answer" in
            *'"status":"ok"'*) echo "casdoor: set the first password of built-in/admin" ;;
            *) echo "casdoor: init-admin-password answered: $answer" >&2; kill "$pid"; exit 1 ;;
        esac
        ;;
    *'"data":false'*) ;;
    *) echo "casdoor: get-init-admin-status answered: $status" >&2; kill "$pid"; exit 1 ;;
esac

# Prove the login works; a password the owner changed later is not touched.
login="$(printf '{"application":"app-built-in","organization":"built-in","username":"%s","password":"%s","type":"login","signinMethod":"Password"}' \
    "$CASDOOR_ADMIN_USERNAME" "$CASDOOR_ADMIN_PASSWORD" | curl -fsS -X POST -H 'Content-Type: application/json' --data-binary @- "$api/login" | tr -d '[:space:]')"
case "$login" in
    *'"status":"ok"'*) echo "casdoor: built-in/$CASDOOR_ADMIN_USERNAME signs in" ;;
    *) echo "casdoor: built-in/$CASDOOR_ADMIN_USERNAME does not sign in with the generated password (changed by the owner?); left as it is" ;;
esac

kill "$pid"
wait "$pid" 2>/dev/null || true
exit 0
