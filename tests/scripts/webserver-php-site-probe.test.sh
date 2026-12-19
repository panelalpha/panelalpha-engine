#!/bin/bash
#
# The PHP site a PHP webserver switch asks through nginx-proxy: a site that answers 503 on purpose (a suspended
# account, a site in maintenance mode) is never the one asked, so its page cannot fail and roll back the switch.
#
#   bash tests/scripts/webserver-php-site-probe.test.sh
#
# Needs bash and coreutils; no root, no docker, no network.

set -uo pipefail

ROOT="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../.." && pwd)"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
# shellcheck source=test-network.sh
. "$ROOT/tests/scripts/test-network.sh"
# shellcheck source=../../scripts/webserver.sh
. "$ROOT/scripts/webserver.sh" >/dev/null 2>&1

PASS=0
FAIL=0
check() {
    local what="$1" expected="$2" actual="$3"
    if [[ "$actual" == "$expected" ]]; then
        printf '  ok    %s\n' "$what"
        PASS=$((PASS + 1))
    else
        printf '  FAIL  %s\n        expected: %s\n        actual:   %s\n' "$what" "$expected" "$actual"
        FAIL=$((FAIL + 1))
    fi
}

ENGINE_DIR="$TMP/engine"
VHOSTS="$ENGINE_DIR/webserver-config/nginx-proxy/vhosts"
mkdir -p "$VHOSTS"

# A vhost as virtualHost-nginx-proxy.blade.php renders it for a PHP site; $2 is what sits before the proxy_pass.
vhost() { # <domain> <extra lines> <upstream>
    printf 'server {\n    listen %s:80;\n    server_name %s;\n%s\n    location / {\n        %s\n    }\n}\n' \
        "$TN_DOCUMENTATION_1" "$1" "$2" "$3" >"$VHOSTS/$1.conf"
}
ACCOUNT='proxy_pass http://$userhost:80;'
SHARED="proxy_pass http://$TN_LOOPBACK:8098;"
MAINTENANCE='        error_page 503 /maintenance.html;
        set $pa_maintenance_block 1;
        if ($pa_maintenance_block) {
            return 503;
        }'
SUSPENDED='        error_page 503 /account-suspended.html;
        return 503;'

# The 503 sites sort first, so a probe that took the first site would take one of them.
vhost a-maintenance.test "$MAINTENANCE" "$ACCOUNT"
vhost b-suspended.test "$SUSPENDED" "$ACCOUNT"
vhost c-live.test '' "$ACCOUNT"

echo "php_site_probe"
check "the nginx-proxy template writes the line the probe reads for maintenance mode" "2" \
    "$(grep -cF 'set $pa_maintenance_block 1;' "$ROOT/templates/virtualHost-nginx-proxy.blade.php")"
check "a site in maintenance mode is not the one asked" "c-live.test $TN_DOCUMENTATION_1" "$(php_site_probe account)"

vhost a-maintenance.test "$MAINTENANCE" "$SHARED"
vhost c-live.test '' "$SHARED"
check "  nor behind a shared PHP webserver" "c-live.test $TN_DOCUMENTATION_1" "$(php_site_probe apache)"

rm -f "$VHOSTS/c-live.test.conf"
check "only sites that answer 503 on purpose: none is asked" "" "$(php_site_probe apache)"

echo "check_php_site"
vhost c-live.test '' "$ACCOUNT"
vhost a-maintenance.test "$MAINTENANCE" "$ACCOUNT"
# The maintenance site answers 503, as it does on a real host; the live one 200.
curl() {
    local arg host=''
    for arg in "$@"; do case $arg in 'Host: '*) host=${arg#Host: } ;; esac; done
    echo "$host" >>"$TMP/asked"
    [ "$host" = a-maintenance.test ] && printf 503 || printf 200
}
sleep() { :; }
WAIT_SECONDS=4
check_php_site account 2>"$TMP/err"
check "a host with a site in maintenance mode passes the check" "0" "$?"
check "  and its maintenance page was never asked" "0" "$(grep -c '^a-maintenance.test$' "$TMP/asked")"
check "  nothing about a 503 is reported" "" "$(cat "$TMP/err")"
unset -f curl sleep

echo
echo "$PASS passed, $FAIL failed"
[ "$FAIL" -eq 0 ]
