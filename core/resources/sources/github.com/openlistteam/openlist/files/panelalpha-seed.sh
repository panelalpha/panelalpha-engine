#!/bin/sh
# First start of OpenList, privately: the server runs in this container with no
# published port, creates its admin with OPENLIST_ADMIN_PASSWORD from
# ~/.panelalpha/app-credentials.env, and this script signs in through the
# app's own API and adds one Local storage on / (the openlist_files volume),
# so the admin lands on a file list instead of "storage not found; please add
# a storage first". Done once: a marker on the data volume, or any storage that
# already exists, leaves the instance alone; so does an admin whose password
# the owner changed.
set -eu
: "${OPENLIST_ADMIN_USERNAME:?missing}" "${OPENLIST_ADMIN_PASSWORD:?missing}"
DATA=/opt/openlist/data
MARKER=$DATA/.panelalpha-seeded
URL=http://127.0.0.1:5244

if [ -f "$MARKER" ]; then
    echo "openlist: already seeded"
    exit 0
fi

BODY=$(mktemp)
OUT=$(mktemp)
PID=
trap 'rm -f "$BODY" "$OUT"; [ -z "$PID" ] || kill "$PID" 2>/dev/null || true' EXIT

cd /opt/openlist
mkdir -p /opt/openlist/files
./openlist server --no-prefix >/tmp/openlist.log 2>&1 &
PID=$!
for _ in $(seq 1 60); do
    wget -q -O /dev/null "$URL/ping" 2>/dev/null && break
    sleep 1
done
wget -q -O /dev/null "$URL/ping" || { grep -iv 'password' /tmp/openlist.log >&2; exit 1; }

# printf is the shell's builtin: the password never reaches a command line.
printf '{"username":"%s","password":"%s"}' "$OPENLIST_ADMIN_USERNAME" "$OPENLIST_ADMIN_PASSWORD" > "$BODY"
wget -q -O "$OUT" --header 'Content-Type: application/json' --post-file "$BODY" "$URL/api/auth/login" || true
TOKEN=$(sed -n 's/.*"token":"\([^"]*\)".*/\1/p' "$OUT")
if [ -z "$TOKEN" ]; then
    echo "openlist: the admin does not sign in with the generated password (changed by the owner?); left alone"
    exit 0
fi

wget -q -O "$OUT" --header "Authorization: $TOKEN" "$URL/api/admin/storage/list"
if grep -q '"total":0' "$OUT"; then
    cat > "$BODY" <<'JSON'
{"mount_path":"/","order":0,"driver":"Local","cache_expiration":0,"remark":"","order_by":"name","order_direction":"asc","extract_folder":"front","web_proxy":false,"webdav_policy":"native_proxy","down_proxy_url":"","enable_sign":false,"addition":"{\"root_folder_path\":\"/opt/openlist/files\",\"thumbnail\":false,\"use_ffmpeg\":false,\"show_hidden\":true,\"mkdir_perm\":\"777\",\"recycle_bin_path\":\"delete permanently\"}"}
JSON
    wget -q -O "$OUT" --header 'Content-Type: application/json' --header "Authorization: $TOKEN" \
        --post-file "$BODY" "$URL/api/admin/storage/create"
    grep -q '"code":200' "$OUT" || { echo "openlist: adding the storage answered $(cat "$OUT")" >&2; exit 1; }
    echo "openlist: added the Local storage on / (/opt/openlist/files)"
else
    echo "openlist: storages already exist; left alone"
fi
touch "$MARKER"
