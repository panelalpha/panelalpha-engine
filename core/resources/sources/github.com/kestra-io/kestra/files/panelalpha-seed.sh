#!/bin/sh
# Creates Kestra's basic-auth user from ~/.panelalpha/app-credentials.env the way
# the first-run setup page does (POST /api/v1/main/basicAuth), once: an instance
# that already has a user is left alone. Runs Kestra's webserver privately in a
# container with no published port, so nobody else can reach the setup API.
set -eu
: "${KESTRA_ADMIN_EMAIL:?missing}" "${KESTRA_ADMIN_PASSWORD:?missing}"
URL=http://127.0.0.1:8080

/app/kestra server webserver >/tmp/kestra-seed.log 2>&1 &
pid=$!
trap 'kill "$pid" 2>/dev/null || true; wait "$pid" 2>/dev/null || true' EXIT

login_config() { curl -fsS "$URL/api/v1/configs/login" 2>/dev/null; }

state=
for _ in $(seq 1 180); do
    kill -0 "$pid" 2>/dev/null || { tail -n 40 /tmp/kestra-seed.log >&2; echo "kestra: webserver exited" >&2; exit 1; }
    state=$(login_config) && break
    sleep 2
done
[ -n "$state" ] || { tail -n 40 /tmp/kestra-seed.log >&2; echo "kestra: webserver never answered" >&2; exit 1; }

case "$state" in
    *'"isBasicAuthInitialized":true'*)
        echo "kestra: a basic-auth user already exists, left alone"
        exit 0
        ;;
esac

# Both values are letters, digits and @._+- only (credentials: in panelalpha.yaml),
# so they need no JSON escaping; the body goes through stdin, not the command line.
code=$(printf '{"username":"%s","password":"%s"}' "$KESTRA_ADMIN_EMAIL" "$KESTRA_ADMIN_PASSWORD" |
    curl -sS -o /tmp/seed-answer -w '%{http_code}' -H 'Content-Type: application/json' \
        --data-binary @- "$URL/api/v1/main/basicAuth")
if [ "$code" != 204 ]; then
    echo "kestra: creating the user answered $code: $(head -c 400 /tmp/seed-answer)" >&2
    exit 1
fi

case "$(login_config)" in
    *'"isBasicAuthInitialized":true'*) echo "kestra: basic-auth user $KESTRA_ADMIN_EMAIL created" ;;
    *) echo "kestra: setup is still open" >&2; exit 1 ;;
esac
