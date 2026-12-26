#!/bin/bash
#
# update-cloudflare-ips.sh writes every range Cloudflare publishes, also the last one of a list that ends without a
# line break, and changes nothing when a list did not arrive whole. curl is a stub that serves two lists.
#
#   bash tests/scripts/update-cloudflare-ips.test.sh

set -uo pipefail

. "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/test-network.sh"

SCRIPTS="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../../scripts" && pwd)"
W="$(mktemp -d)"
trap 'rm -rf "$W"' EXIT
export W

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

FIRST=$(tn_net PUBLIC)
SECOND=$(tn_net PUBLIC_2)
FIRST6=2001:db8:1::/48
LAST6=2001:db8:2::/48

mkdir -p "$W/bin" "$W/scripts" "$W"/webserver-config/{nginx,nginx-proxy,apache}
cp "$SCRIPTS/update-cloudflare-ips.sh" "$W/scripts/"
cat >"$W/bin/curl" <<'STUB'
#!/bin/bash
list="${*: -1}"
list="$W/${list##*/}"
[ -f "$list" ] && cat "$list"
STUB
chmod +x "$W/bin/curl"

refresh() { PATH="$W/bin:$PATH" bash "$W/scripts/update-cloudflare-ips.sh" 2>"$W/error"; }
ranges() { sed -nE 's/^(set_real_ip_from|RemoteIPTrustedProxy) ([^;]*);?$/\2/p' "$W/webserver-config/$1/cloudflare-realip.conf" | paste -sd' '; }
header() { tail -n 1 "$W/webserver-config/$1/cloudflare-realip.conf"; }

echo "lists that end without a line break"
printf '%s\n%s' "$FIRST" "$SECOND" >"$W/ips-v4"
printf '%s\n%s' "$FIRST6" "$LAST6" >"$W/ips-v6"
refresh
for server in nginx nginx-proxy apache; do
    check "$server trusts every range" "$FIRST $SECOND $FIRST6 $LAST6" "$(ranges "$server")"
done
check "nginx takes the visitor from Cloudflare's header" 'real_ip_header CF-Connecting-IP;' "$(header nginx)"
check "Apache too" 'RemoteIPHeader CF-Connecting-IP' "$(header apache)"

echo "lists that end with one"
printf '%s\n' "$FIRST" >"$W/ips-v4"
printf '%s\n' "$LAST6" >"$W/ips-v6"
refresh
check "leave no empty entry" "$FIRST $LAST6" "$(ranges nginx)"

echo "a list that did not arrive whole changes nothing"
kept=$(cat "$W"/webserver-config/*/cloudflare-realip.conf)
unchanged() { # <what> <expected exit code>
    refresh
    check "$1" "$2" "$?"
    check "  keeps the ranges" "$kept" "$(cat "$W"/webserver-config/*/cloudflare-realip.conf)"
}
printf '<html>Just a moment</html>' >"$W/ips-v6"
unchanged "a web page" 1
check "  and says so" 1 "$(grep -c 'something other than address ranges' "$W/error")"
: >"$W/ips-v6"
unchanged "an empty list" 1
rm "$W/ips-v6"
unchanged "a failed download" 1

echo
echo "$PASS passed, $FAIL failed"
[ "$FAIL" -eq 0 ]
