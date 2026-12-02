#!/bin/sh
# Creates Memos's first account (the first user becomes the instance's admin)
# through its own API, POST /api/users, with the login the engine generated
# into ~/.panelalpha/app-credentials.env, and proves it signs in. Runs under
# the image's entrypoint (non-root) in a container with no published port and
# with the server bound to 127.0.0.1, so nobody else can sign up first; the app
# service starts only after this exits 0. An instance that already has a user
# is left alone: a password the owner changed later is not touched.
set -eu
: "${MEMOS_ADMIN_USERNAME:?missing}" "${MEMOS_ADMIN_PASSWORD:?missing}"
URL=http://127.0.0.1:5230
BODY=$(mktemp)
MEMOS_PID=
trap 'rm -f "$BODY"; [ -z "$MEMOS_PID" ] || kill "$MEMOS_PID" 2>/dev/null || true' EXIT

MEMOS_ADDR=127.0.0.1 /usr/local/memos/memos &
MEMOS_PID=$!
for _ in $(seq 1 120); do
    wget -q -O /dev/null "$URL/healthz" 2>/dev/null && break
    sleep 1
done
wget -q -O /dev/null "$URL/healthz"

needs_setup() { wget -q -O - "$URL/api/instance/profile" | grep -q '"needsSetup": *true'; }

if ! needs_setup; then
    echo "memos: the instance already has a user; left alone"
    exit 0
fi

# printf is the shell's builtin: the values never reach a command line. The
# generated username and password are letters and digits, safe in JSON.
printf '{"username":"%s","password":"%s"}' "$MEMOS_ADMIN_USERNAME" "$MEMOS_ADMIN_PASSWORD" > "$BODY"
wget -q -O /dev/null --header 'Content-Type: application/json' --post-file "$BODY" "$URL/api/users"
echo "memos: created the admin $MEMOS_ADMIN_USERNAME"

printf '{"passwordCredentials":{"username":"%s","password":"%s"}}' "$MEMOS_ADMIN_USERNAME" "$MEMOS_ADMIN_PASSWORD" > "$BODY"
wget -q -O /dev/null --header 'Content-Type: application/json' --post-file "$BODY" "$URL/api/auth/signin"
echo "memos: $MEMOS_ADMIN_USERNAME signs in"

if needs_setup; then
    echo "memos: the instance still asks for setup" >&2
    exit 1
fi
echo "memos: setup is closed"
