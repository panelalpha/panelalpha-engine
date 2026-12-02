#!/bin/sh
# Sets ddns-go's login to the one the engine generated into
# ~/.panelalpha/app-credentials.env (DDNS_GO_USERNAME / DDNS_GO_PASSWORD).
# With no login in its settings file ddns-go saves whatever the first sign-in
# on /login types; this runs the image's own binary privately (a container
# with no published port), makes that first sign-in through its endpoint and
# exits. The app service starts only after this exits 0. A settings file that
# already holds a login (seeded before, or changed by its owner) is left alone.
set -eu
: "${DDNS_GO_USERNAME:?missing}" "${DDNS_GO_PASSWORD:?missing}"
CONF=/root/.ddns_go_config.yaml
URL=http://127.0.0.1:9876

if [ -s "$CONF" ] && grep -Eq '^ *password: *[^ "]' "$CONF"; then
    echo "ddns-go: a login is already set, left alone"
    exit 0
fi

/app/ddns-go -l 127.0.0.1:9876 -f 300 -c "$CONF" &
pid=$!
for _ in $(seq 1 60); do
    curl -fs -o /dev/null "$URL/login" && break
    sleep 1
done

# JSON built without a shell-quoted command line; the generated values are
# letters and digits.
body=$(printf '{"Username":"%s","Password":"%s"}' "$DDNS_GO_USERNAME" "$DDNS_GO_PASSWORD")
answer=$(printf '%s' "$body" | curl -fsS -H 'Content-Type: application/json' \
    -H "Referer: ${PA_PUBLIC_URL:-https://localhost}/login" --data-binary @- "$URL/loginFunc")
kill "$pid" 2>/dev/null || true
# The answer carries a session token in Data: print only its code and message.
echo "ddns-go: first sign-in answered: $(printf '%s' "$answer" | grep -o '"Code":[0-9]*,"Msg":"[^"]*"')"
printf '%s' "$answer" | grep -q '"Code":200' || exit 1
grep -Eq '^ *password: *[^ "]' "$CONF" || { echo "ddns-go: no login in $CONF" >&2; exit 1; }
echo "ddns-go: login set for $DDNS_GO_USERNAME"
