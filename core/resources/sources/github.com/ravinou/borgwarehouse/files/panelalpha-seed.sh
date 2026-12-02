#!/bin/bash
# Creates BorgWarehouse's first admin through its own first-run endpoint
# (POST /api/v1/setup, the call the /setup page makes) with the login the
# engine generated into ~/.panelalpha/app-credentials.env. Runs as the entry
# point of a container with no published port, so nobody else can reach /setup
# meanwhile; the app service starts only after this exits 0.
set -euo pipefail
: "${BW_ADMIN_USERNAME:?missing}" "${BW_ADMIN_PASSWORD:?missing}"
URL=http://127.0.0.1:3000

# The image's own entrypoint (volume ownership, SSH host keys, supervisord).
./docker-bw-init.sh &

for _ in $(seq 1 120); do
    curl -fs -o /dev/null "$URL/api/v1/version" && break
    sleep 1
done
state=$(curl -fsS "$URL/api/v1/setup")

if [ "$(jq -r .setupRequired <<<"$state")" = true ]; then
    body=$(jq -n --arg u "$BW_ADMIN_USERNAME" --arg p "$BW_ADMIN_PASSWORD" '{username: $u, password: $p}')
    code=$(curl -s -o /tmp/seed.json -w '%{http_code}' -H 'Content-Type: application/json' \
        --data "$body" "$URL/api/v1/setup")
    echo "borgwarehouse: setup answered $code for $BW_ADMIN_USERNAME: $(cat /tmp/seed.json)"
    [ "$code" = 201 ] || exit 1
else
    echo "borgwarehouse: an account already exists, setup is closed"
fi

[ "$(curl -fsS "$URL/api/v1/setup" | jq -r .setupRequired)" = false ] \
    || { echo "borgwarehouse: setup is still open" >&2; exit 1; }
[ -f config/.setup_complete ] || { echo "borgwarehouse: no setup lock file" >&2; exit 1; }
