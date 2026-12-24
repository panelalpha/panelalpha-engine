#!/bin/bash
#
# installer.sh's panel address with no --panel-url: the default route's source when it is public. Behind NAT the
# address the internet sees only when it leads back to this host (bound here, or 443 answering with this host's own
# certificate), or with --no-local-ip; else this host's own address, said, with the command that moves the panel.
#
#   bash tests/scripts/installer-panel-host-address.test.sh

set -euo pipefail

. "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/test-network.sh"

SCRIPT_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../../scripts" && pwd)"
W="$(mktemp -d)"
trap 'rm -rf "$W"' EXIT

for fn in panel_host_address route_source_ipv4 public_ipv4 address_leads_here tls_fingerprint \
    panel_move_command panel_address_note panel_default_url panel_1x_domain panel_1x_setting \
    panel_1x_certificate_file panel_1x_certificate_name panel_adopt_domain url_host is_ip_address; do
    sed -n "/^${fn}() {/,/^}\$/p" "$SCRIPT_DIR/installer.sh" >>"$W/funcs.sh"
done
# shellcheck source=/dev/null
source "$W/funcs.sh"
IMPORT_1X=''
MIGRATION_DIR="$W/migration"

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

# The host: its default route's source, its interfaces' addresses, what icanhazip answers, and the certificate each
# address answers 443 with ($W/cert-<address>; none when it does not answer).
ROUTE_SRC=''
BOUND=''
SEEN_FROM_OUTSIDE=$TN_DOCUMENTATION_3
ip() {
    case "$1" in
    route) [ -n "$ROUTE_SRC" ] && printf '%s via %s dev eth0 src %s uid 0\n' "$TN_DOCUMENTATION_1" "$TN_PRIVATE_10" "$ROUTE_SRC" ;;
    -o) for a in $TN_LOOPBACK $ROUTE_SRC $BOUND; do printf '2: eth0    inet %s/24 brd x scope global eth0\n' "$a"; done ;;
    esac
    return 0
}
curl() {
    echo curl >>"$W/asked"
    printf '%s\n' "$SEEN_FROM_OUTSIDE"
}
timeout() {
    shift
    "$@"
}
openssl() {
    case "$1" in
    s_client) local a="${3%:443}"; [ -f "$W/cert-$a" ] && cat "$W/cert-$a" ;;
    x509) local c; c=$(cat); [ -n "$c" ] && echo "sha256 Fingerprint=$c" ;;
    esac
}
CLOUD_ADDRESS=''
cloud_public_ipv4() { [ -n "$CLOUD_ADDRESS" ] && printf '%s\n' "$CLOUD_ADDRESS"; }
ipcalc() { case "$1" in 10.* | 192.168.* | 172.1[6-9].* | 172.2?.* | 172.3[01].*) echo 'Private Internet' ;; *) echo 'Public' ;; esac; }
echo_info() { printf '%s\n' "$*"; }
certs() { rm -f "$W"/cert-*; local a; for a in "$@"; do echo "this-host" >"$W/cert-$a"; done; }

echo "panel_host_address"

: >"$W/asked"
ROUTE_SRC=$TN_DOCUMENTATION_2 NO_LOCAL_IP=0
certs "$TN_LOOPBACK"
check "a public route source is used as it is" "$TN_DOCUMENTATION_2" "$(panel_host_address)"
check "  and nothing asked of the internet" "0" "$(grep -c curl "$W/asked" || true)"

ROUTE_SRC=$TN_PRIVATE_10 NO_LOCAL_IP=0
certs "$TN_LOOPBACK"
check "behind NAT, a public address that does not answer: this host's own address" "$TN_PRIVATE_10" "$(panel_host_address)"

: >"$W/asked"
CLOUD_ADDRESS=$TN_DOCUMENTATION_3
check "on a cloud, the metadata service's public address" "$TN_DOCUMENTATION_3" "$(panel_host_address)"
check "  and nothing asked of the internet" "0" "$(grep -c curl "$W/asked" || true)"
CLOUD_ADDRESS=''

echo "someone-else" >"$W/cert-$TN_DOCUMENTATION_3"
check "behind NAT, a public address another host answers on: this host's own address" "$TN_PRIVATE_10" "$(panel_host_address)"

certs "$TN_LOOPBACK" "$TN_DOCUMENTATION_3"
check "behind a 1:1 NAT or a forward of 443: the public address, which answers with this host's certificate" \
    "$TN_DOCUMENTATION_3" "$(panel_host_address)"

certs
BOUND=$TN_DOCUMENTATION_3
check "a public address bound on an interface is this host's" "$TN_DOCUMENTATION_3" "$(panel_host_address)"
BOUND=''

certs "$TN_LOOPBACK"
NO_LOCAL_IP=1
check "with --no-local-ip: the address the internet sees, unasked" "$TN_DOCUMENTATION_3" "$(panel_host_address)"
NO_LOCAL_IP=0

certs
check "with no certificate on this host's own 443 nothing is taken as leading here" "$TN_PRIVATE_10" "$(panel_host_address)"

ROUTE_SRC=''
check "no default route: the address the internet sees" "$TN_DOCUMENTATION_3" "$(panel_host_address)"
SEEN_FROM_OUTSIDE=''
check "no address at all: empty (the engine's default_ipv4 is used)" "" "$(panel_host_address)"
SEEN_FROM_OUTSIDE=$TN_DOCUMENTATION_3

echo "panel_address_note"
DEPLOY_EDITION=single-server-community DEPLOY_IMAGE=ghcr.io/panelalpha/single-server-community DEPLOY_IMAGE_TAG=e2e

ROUTE_SRC=$TN_PRIVATE_10
out=$(panel_address_note "$TN_PRIVATE_10")
check "behind NAT on its own address: says the public one does not lead here" "1" \
    "$(grep -c "The panel answers on ${TN_PRIVATE_10}, this host's own address: ${TN_DOCUMENTATION_3}, the address its network is seen at from the internet, does not lead back to this host" <<<"$out")"
check "  and the exact command that moves it" \
    "To move it to a name or address others reach, run: curl --proto '=https' -fsSL https://get.panelalpha.com/single-server-community | sh -s -- --panel-url https://<name or address>" \
    "$(tail -n1 <<<"$out")"

out=$(panel_address_note "$TN_DOCUMENTATION_3")
check "behind NAT on the public address: says it is the address the host is reached at" \
    "The panel answers on ${TN_DOCUMENTATION_3}, the public address this host is reached at (its own is ${TN_PRIVATE_10})." "$out"

ROUTE_SRC=$TN_DOCUMENTATION_2
check "a public route source needs no note" "" "$(panel_address_note "$TN_DOCUMENTATION_2")"
check "no address, no note" "" "$(panel_address_note '')"

DEPLOY_EDITION=''
check "an image with no edition: the installer re-run" \
    "installer.sh --image ghcr.io/panelalpha/single-server-community --image-tag e2e --panel-url https://x" "$(panel_move_command https://x)"

check "the deploy says which address it chose" "1" \
    "$(grep -A2 'host_address=$(panel_host_address)' "$SCRIPT_DIR/installer.sh" | grep -c 'panel_address_note "$host_address"')"

echo "panel_default_url"
# A redeploy behind NAT (443 forwarded, no hairpin) keeps APP_URL on the public address, not the private one.
RUNNING_URL=''
panel_running_url() { printf '%s' "$RUNNING_URL"; }
DEPLOY_EDITION=single-server-business
ROUTE_SRC=$TN_PRIVATE_10 NO_LOCAL_IP=0
certs "$TN_LOOPBACK"

RUNNING_URL="https://${TN_DOCUMENTATION_3}"
: >"$W/asked"
PANEL_URL=''
panel_default_url >"$W/out"
check "a redeploy keeps the running panel's APP_URL" "https://${TN_DOCUMENTATION_3}" "$PANEL_URL"
check "  and asks the internet nothing" "0" "$(grep -c curl "$W/asked" || true)"
check "  and says so, with the command that moves it" \
    "The panel keeps its address https://${TN_DOCUMENTATION_3}. To move it, run: curl --proto '=https' -fsSL https://get.panelalpha.com/single-server-business | sh -s -- --panel-url https://<name or address>" \
    "$(cat "$W/out")"

RUNNING_URL='https://panel.example.test'
PANEL_URL=''
panel_default_url >/dev/null
check "a name the operator gave is kept too" "https://panel.example.test" "$PANEL_URL"

RUNNING_URL=''
PANEL_URL=''
panel_default_url >"$W/out"
check "a first install (no running panel): this host's own address" "https://${TN_PRIVATE_10}" "$PANEL_URL"
check "  with the note on which address and why" "1" "$(grep -c "The panel answers on ${TN_PRIVATE_10}, this host's own address" "$W/out")"

check "the deploy asks panel_default_url only when no --panel-url was given" "1" \
    "$(grep -c '^    \[ -n "\$PANEL_URL" \] || panel_default_url$' "$SCRIPT_DIR/installer.sh")"

echo "panel_1x_domain"
# The names that resolve here: the old panel's, to a proxy in front of the server.
getent() { case "$2" in panel.example.test | app.example.test) echo "$TN_DOCUMENTATION_3 STREAM $2" ;; *) return 2 ;; esac; }
mkdir -p "$MIGRATION_DIR/panel-1x/tables"
# The setting as the panel 1.x's export writes it, between two others.
old_url() {
    printf '%s\n' '{"id": 1, "name": "userapp.name", "value": "https://name.example.test"}' \
        "{\"id\": 2, \"name\": \"userapp.url\", \"value\": \"$1\", \"created_at\": null, \"updated_at\": null}" \
        '{"id": 3, "name": "adminapp.url", "value": "https://app.example.test:8443"}' \
        >"$MIGRATION_DIR/panel-1x/tables/system_settings.jsonl"
}
moved_to() { # <running url>
    RUNNING_URL="$1" PANEL_URL='' PANEL_DOMAIN='' PANEL_HOST=''
    panel_default_url >"$W/out"
}
own="https://${TN_PRIVATE_10}"

IMPORT_1X=local
old_url 'https://panel.example.test'
moved_to ''
check "a panel 1.x moved on this host keeps its domain" "https://panel.example.test panel.example.test" "$PANEL_URL $PANEL_DOMAIN"
check "  and says so" "1" "$(grep -c "^The panel keeps the panel 1.x's domain panel.example.test. To move it, run: " "$W/out")"
moved_to "https://${TN_DOCUMENTATION_3}"
check "  also when an earlier try left a panel on the address" "https://panel.example.test" "$PANEL_URL"
moved_to 'https://named.example.test'
check "  but not over a name the running panel has" "https://named.example.test" "$PANEL_URL"

old_url 'https:\/\/Panel.Example.test:8444\/login'
moved_to ''
check "escaped slashes, capitals, a port and a path are taken off" "https://panel.example.test" "$PANEL_URL"

old_url "https://${TN_DOCUMENTATION_2}"
sed -i 's/app.example.test:8443/APP.example.test:8443/' "$MIGRATION_DIR/panel-1x/tables/system_settings.jsonl"
moved_to ''
check "the Client Area on the address 1.x was installed with: the Admin Area's domain" "https://app.example.test" "$PANEL_URL"
drop_admin_url() { sed -i '/adminapp.url/d' "$MIGRATION_DIR/panel-1x/tables/system_settings.jsonl"; }

for url in 'https://gone.example.test' "https://${TN_DOCUMENTATION_2}" 'https://[::1]' 'http://localhost' 'https://a;b.example.test' ''; do
    old_url "$url"
    drop_admin_url
    moved_to ''
    check "old address '${url}': this host's own address" "$own" "$PANEL_URL"
done
rm "$MIGRATION_DIR/panel-1x/tables/system_settings.jsonl"
moved_to ''
check "an export without settings: this host's own address" "$own" "$PANEL_URL"

old_url 'https://panel.example.test'
IMPORT_1X=''
moved_to ''
check "an export left by an earlier move is not read without --import-1x" "$own" "$PANEL_URL"
IMPORT_1X=old.example.test
moved_to ''
check "a panel 1.x on another host keeps its domain there" "$own" "$PANEL_URL"

echo
echo "$PASS passed, $FAIL failed"
[ "$FAIL" -eq 0 ]
