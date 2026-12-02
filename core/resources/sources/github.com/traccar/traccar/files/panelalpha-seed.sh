#!/bin/sh
# Closes Traccar's first run (the first account registered becomes the
# administrator) by creating that account through the app's own REST API,
# POST /api/users, with the login the engine generated into
# ~/.panelalpha/app-credentials.env, then proves it signs in through
# POST /api/session. Runs in a container with no published port, so nobody
# else can register first; the app service starts only after this exits 0.
#
# A redeploy restarts this one-shot service while the previous app is still
# running, and Traccar's embedded H2 database is locked by it. The marker the
# seed leaves on the data volume skips the work then; a volume that predates
# this recipe (no marker, accounts already in it) is recognised by the server
# failing to open the locked database and is left alone, never overwritten.
set -eu
: "${TRACCAR_ADMIN_EMAIL:?missing}" "${TRACCAR_ADMIN_PASSWORD:?missing}"

cd /opt/traccar
DATA=/opt/traccar/data
MARKER=$DATA/.panelalpha-seeded
URL=http://127.0.0.1:8082
TMP=$(mktemp -d)
umask 077
pid=
trap 'if [ -n "$pid" ]; then kill "$pid" 2>/dev/null || true; wait "$pid" 2>/dev/null || true; fi; rm -rf "$TMP"' EXIT

if [ -f "$MARKER" ]; then
    echo "traccar: this volume already holds the seeded account, leaving it alone"
    exit 0
fi

had_db=0
if [ -s "$DATA/database.mv.db" ] || [ -s "$DATA/database.h2.db" ]; then
    had_db=1
fi

# The image's own start (ENTRYPOINT is its JRE, CMD the jar), here in the
# background so the seed can talk to it. It is stopped before the app's own
# container may start: both use the same embedded H2 database file.
/opt/traccar/jre/bin/java -XX:+ExitOnOutOfMemoryError -jar tracker-server.jar conf/traccar.xml &
pid=$!

up=0
for _ in $(seq 1 180); do
    if wget -q -O /dev/null "$URL/api/health" 2>/dev/null; then
        up=1
        break
    fi
    if ! kill -0 "$pid" 2>/dev/null; then
        if [ "$had_db" = 1 ]; then
            # The database existed before this seed ran and its owner holds the
            # lock: an install we did not create. Leave its accounts alone.
            : > "$MARKER"
            echo "traccar: the data volume is in use by a running install (accounts exist), leaving it alone"
            exit 0
        fi
        echo "traccar: the server exited before answering /api/health" >&2
        exit 1
    fi
    sleep 1
done
if [ "$up" != 1 ]; then
    echo "traccar: the server never answered /api/health" >&2
    exit 1
fi

# Anonymous /api/server answers "newServer":true only while no account exists,
# which is also when the web UI opens on /register instead of /login.
created=0
case "$(wget -q -O - "$URL/api/server")" in
    *'"newServer":true'*)
        printf '{"name":"Administrator","email":"%s","password":"%s"}' \
            "$TRACCAR_ADMIN_EMAIL" "$TRACCAR_ADMIN_PASSWORD" > "$TMP/user.json"
        if wget -q -O "$TMP/created.json" --header 'Content-Type: application/json' \
                --post-file "$TMP/user.json" "$URL/api/users"; then
            created=1
            echo "traccar: created the first account $TRACCAR_ADMIN_EMAIL (administrator)"
        else
            echo "traccar: POST /api/users failed: $(cat "$TMP/created.json")" >&2
            exit 1
        fi
        ;;
    *)
        echo "traccar: accounts already exist, leaving them alone"
        ;;
esac

if [ "$created" = 1 ]; then
    printf 'email=%s&password=%s' \
        "$TRACCAR_ADMIN_EMAIL" "$TRACCAR_ADMIN_PASSWORD" > "$TMP/session.txt"
    if wget -q -O "$TMP/session.json" --header 'Content-Type: application/x-www-form-urlencoded' \
            --post-file "$TMP/session.txt" "$URL/api/session"; then
        echo "traccar: $TRACCAR_ADMIN_EMAIL signs in"
    else
        echo "traccar: the new account does not sign in: $(cat "$TMP/session.json")" >&2
        exit 1
    fi
fi

: > "$MARKER"
