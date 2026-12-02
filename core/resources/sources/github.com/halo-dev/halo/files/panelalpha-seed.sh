#!/bin/sh
# Completes Halo's first-run setup (the form at /system/setup: site title,
# administrator, external URL) with the login the engine generated into
# ~/.panelalpha/app-credentials.env. Runs Halo itself in the background in a
# container with no published port, so nobody else can reach /system/setup
# meanwhile; the app service starts only after this exits 0.
#
# A volume already set up (the marker below, or Halo answering /system/setup
# with its redirect to /console) is left alone: an administrator or a password
# changed later is never touched.
set -eu
: "${HALO_ADMIN_USERNAME:?missing}" "${HALO_ADMIN_PASSWORD:?missing}" "${HALO_EXTERNAL_URL:?missing}"
URL=http://127.0.0.1:8090
MARK=/root/.halo2/.panelalpha-setup-done

if [ -f "$MARK" ]; then
    echo "halo: already set up, leaving it as it is"
    exit 0
fi

cd /application
# shellcheck disable=SC2086
java ${JVM_OPTS:-} -XX:SharedArchiveFile=application.jsa -jar application.jar &
PID=$!
trap 'kill "$PID" 2>/dev/null; wait "$PID" 2>/dev/null || true' EXIT

for _ in $(seq 1 300); do
    curl -fs -o /dev/null "$URL/actuator/health/readiness" && break
    kill -0 "$PID" 2>/dev/null || { echo "halo: the server stopped" >&2; exit 1; }
    sleep 1
done
curl -fsS -o /dev/null "$URL/actuator/health/readiness"

# The setup page renders (200) only while no user exists; afterwards it
# redirects to /console (302).
state() { curl -s -o /dev/null -w '%{http_code}' -H 'Accept: text/html' "$URL/system/setup"; }

if [ "$(state)" = 200 ]; then
    code=$(curl -s -o /tmp/seed.out -w '%{http_code}' -H 'Accept: application/json' \
        --data-urlencode "username=$HALO_ADMIN_USERNAME" \
        --data-urlencode "password=$HALO_ADMIN_PASSWORD" \
        --data-urlencode "siteTitle=${HALO_SITE_TITLE:-Halo}" \
        --data-urlencode "language=en" \
        --data-urlencode "externalUrl=$HALO_EXTERNAL_URL" \
        "$URL/system/setup")
    echo "halo: setup answered $code for $HALO_ADMIN_USERNAME"
    [ "$code" = 204 ] || { cat /tmp/seed.out >&2; exit 1; }
else
    echo "halo: an administrator already exists, setup is closed"
fi

[ "$(state)" = 302 ] || { echo "halo: /system/setup is still open" >&2; exit 1; }
# Let the preset theme and plugins the setup installed settle before stopping.
sleep 5
touch "$MARK"
