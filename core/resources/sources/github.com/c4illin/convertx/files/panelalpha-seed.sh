#!/bin/bash
# Creates ConvertX's first account through the app's own first-run form
# (POST /register, open only while the database has no user) with the login
# the engine generated into ~/.panelalpha/app-credentials.env, and proves it
# signs in through POST /login. Runs the image's server in a container with no
# published port, so nobody else can reach /setup first; the app service
# starts only after this exits 0. A database that already has a user is left
# alone, so a password the owner changed later is kept.
set -euo pipefail
: "${CONVERTX_ADMIN_EMAIL:?missing}" "${CONVERTX_ADMIN_PASSWORD:?missing}"
URL=http://127.0.0.1:3000
PW=$(mktemp)
PID=
trap 'rm -f "$PW"; [ -z "$PID" ] || kill "$PID" 2>/dev/null || true' EXIT

cd /app
/app/convertx >/tmp/convertx.log 2>&1 &
PID=$!
for _ in $(seq 1 90); do
    curl -fs -o /dev/null "$URL/healthcheck" && break
    sleep 1
done
curl -fsS -o /dev/null "$URL/healthcheck" || { cat /tmp/convertx.log >&2; exit 1; }

# /setup renders the first-run form (200) only while there is no user;
# afterwards it redirects to /login.
code() { curl -s -o /dev/null -w '%{http_code} %{redirect_url}' "$@"; }
case "$(code "$URL/setup")" in
    "200 ") ;;
    "302 $URL/login")
        echo "convertx: an account already exists; left alone"
        exit 0 ;;
    *) echo "convertx: /setup answered $(code "$URL/setup")" >&2; exit 1 ;;
esac

# printf is bash's builtin: the password reaches curl through a file, never
# its command line.
printf '%s' "$CONVERTX_ADMIN_PASSWORD" > "$PW"
answer=$(code --data-urlencode "email=$CONVERTX_ADMIN_EMAIL" --data-urlencode "password@$PW" "$URL/register")
case "$answer" in
    "302 $URL/") echo "convertx: created the account $CONVERTX_ADMIN_EMAIL" ;;
    *) echo "convertx: /register answered $answer" >&2; exit 1 ;;
esac

answer=$(code --data-urlencode "email=$CONVERTX_ADMIN_EMAIL" --data-urlencode "password@$PW" "$URL/login")
case "$answer" in
    "302 $URL/") echo "convertx: $CONVERTX_ADMIN_EMAIL signs in" ;;
    *) echo "convertx: /login answered $answer" >&2; exit 1 ;;
esac
