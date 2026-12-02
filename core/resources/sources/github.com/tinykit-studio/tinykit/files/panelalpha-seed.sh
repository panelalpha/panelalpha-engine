#!/bin/bash
# Completes tinykit's own first-run setup (POST /api/setup: PocketBase
# superuser, the first `users` record, public registration closed,
# pocketbase/pb_data/.setup_complete) with the login from
# ~/.panelalpha/app-credentials.env. Runs in the built image, in a container
# with no published port, before the app service starts: nobody else can reach
# /setup. On a volume that is already set up it only says so.
set -eu
: "${TINYKIT_ADMIN_EMAIL:?missing}" "${TINYKIT_ADMIN_PASSWORD:?missing}"
cd /app
mkdir -p pocketbase/pb_data
# The postinstall's chmod races its unzip: some builds leave the binary 0644.
# start.sh does the same before it runs it.
chmod +x ./pocketbase/pocketbase

if [ -f pocketbase/pb_data/.setup_complete ]; then
    echo "tinykit: setup already complete"
    exit 0
fi

PB_PID= NODE_PID=
trap 'kill $PB_PID $NODE_PID 2>/dev/null || true' EXIT

./pocketbase/pocketbase serve --http=127.0.0.1:8091 >/tmp/pocketbase.log 2>&1 &
PB_PID=$!
for _ in $(seq 1 60); do
    curl -fs -o /dev/null http://127.0.0.1:8091/api/health && break
    sleep 1
done
curl -fsS -o /dev/null http://127.0.0.1:8091/api/health || { cat /tmp/pocketbase.log >&2; exit 1; }

HOST=127.0.0.1 PORT=3000 node build/index.js >/tmp/node.log 2>&1 &
NODE_PID=$!
URL=http://127.0.0.1:3000/api/setup
for _ in $(seq 1 60); do
    curl -fs -o /dev/null "$URL" && break
    sleep 1
done

# The values never reach a command line: node builds the JSON from the env.
answer=$(node -e 'process.stdout.write(JSON.stringify({email: process.env.TINYKIT_ADMIN_EMAIL, password: process.env.TINYKIT_ADMIN_PASSWORD}))' \
    | curl -sS -X POST -H 'Content-Type: application/json' --data-binary @- "$URL")
case "$answer" in
    *'"success":true'*) echo "tinykit: setup completed for $TINYKIT_ADMIN_EMAIL" ;;
    *) echo "tinykit: setup answered $answer" >&2; cat /tmp/node.log >&2; exit 1 ;;
esac

case "$(curl -fsS "$URL")" in
    *'"needs_setup":false'*) echo "tinykit: /api/setup is closed" ;;
    *) echo "tinykit: /api/setup still asks for setup" >&2; exit 1 ;;
esac
