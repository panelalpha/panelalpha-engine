#!/bin/sh
# Creates Wallos's first account — the instance admin — from
# ~/.panelalpha/app-credentials.env, through the app's own first-run
# registration form. Runs in the one-shot `seed` service: the database and
# migrations the image's startup performs are done here, the app is served on
# 127.0.0.1 only (no published port), and the container exits with this
# script's status, so the registration form is never open to a visitor.
set -eu

: "${WALLOS_ADMIN_USERNAME:?missing}" "${WALLOS_ADMIN_EMAIL:?missing}" "${WALLOS_ADMIN_PASSWORD:?missing}"

cd /var/www/html
php endpoints/cronjobs/createdatabase.php
php endpoints/db/migrate.php
chmod -R 755 db
mkdir -p images/uploads/logos/avatars
chmod -R 755 images/uploads/logos

URL=http://127.0.0.1:8099
JAR=/tmp/wallos-seed-cookies.txt
: >"$JAR"

php -S 127.0.0.1:8099 -t /var/www/html >/tmp/wallos-seed-server.log 2>&1 &
SERVER=$!
cleanup() {
    kill "$SERVER" 2>/dev/null || true
    rm -f "$JAR" /tmp/wallos-seed-page.html
}
trap cleanup EXIT

code() { curl -s -o /tmp/wallos-seed-page.html -w '%{http_code}' -b "$JAR" -c "$JAR" "$@"; }

for _ in $(seq 1 120); do
    curl -fs -o /dev/null "$URL/health.php" && break
    sleep 1
done
curl -fsS -o /dev/null "$URL/health.php"

# With an empty user table login.php redirects to registration.php (302) and
# the first-run form is open; with an account it renders the sign-in page (200).
first_run=0
case "$(code "$URL/login.php")" in
    302) first_run=1 ;;
    200) ;;
    *)
        echo "wallos: login.php answered $(cat /tmp/wallos-seed-page.html | head -c 200)" >&2
        exit 1
        ;;
esac

if [ "$first_run" = 1 ]; then
    posted=$(code \
        --data-urlencode "username=$WALLOS_ADMIN_USERNAME" \
        --data-urlencode "firstname=Admin" \
        --data-urlencode "lastname=Admin" \
        --data-urlencode "email=$WALLOS_ADMIN_EMAIL" \
        --data-urlencode "password=$WALLOS_ADMIN_PASSWORD" \
        --data-urlencode "confirm_password=$WALLOS_ADMIN_PASSWORD" \
        --data-urlencode "main_currency=EUR" \
        --data-urlencode "language=en" \
        "$URL/registration.php")
    echo "wallos: registration answered $posted for $WALLOS_ADMIN_USERNAME"
    if [ "$posted" != 302 ]; then
        echo "wallos: the registration form refused the generated account" >&2
        exit 1
    fi
fi

# login.php answers 302 on success and renders itself (200) on a wrong password.
signin=$(code \
    --data-urlencode "username=$WALLOS_ADMIN_USERNAME" \
    --data-urlencode "password=$WALLOS_ADMIN_PASSWORD" \
    "$URL/login.php")
if [ "$signin" != 302 ]; then
    if [ "$first_run" = 1 ]; then
        echo "wallos: the generated login does not sign in (login.php answered $signin)" >&2
        exit 1
    fi
    # An account that existed before this deploy: its owner may have changed
    # the password, which is not ours to overwrite.
    echo "wallos: the stored login does not sign in; leaving the existing account alone"
    exit 0
fi

home=$(code "$URL/subscriptions.php")
if [ "$home" != 200 ]; then
    echo "wallos: signed in, but subscriptions.php answered $home" >&2
    exit 1
fi

echo "wallos: signed in as $WALLOS_ADMIN_USERNAME; subscriptions.php answered 200"
