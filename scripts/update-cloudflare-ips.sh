#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")"

# (Open)LiteSpeed get no list: they take the FIRST X-Forwarded-For address, which a visitor writes even through
# Cloudflare, so they trust no proxy at the edge (LiteSpeedTrait::withRealIpConfig).

OUT_NGINX="../webserver-config/nginx/cloudflare-realip.conf"
OUT_NGINX_PROXY="../webserver-config/nginx-proxy/cloudflare-realip.conf"
OUT_APACHE="../webserver-config/apache/cloudflare-realip.conf"

TMP_IPS="$(mktemp)"
TMP_OUT="$(mktemp)"

cleanup() {
    rm -f "$TMP_IPS" "$TMP_OUT"
}
trap cleanup EXIT

{
    curl --proto '=https' -fsSL https://www.cloudflare.com/ips-v4
    echo
    curl --proto '=https' -fsSL https://www.cloudflare.com/ips-v6
} > "$TMP_IPS"

{
    echo "# Cloudflare IP ranges - auto-generated"
    echo

    while read -r ip; do
        echo "set_real_ip_from $ip;"
    done < "$TMP_IPS"

    echo
    echo "real_ip_header CF-Connecting-IP;"
} > "$TMP_OUT"

for target in "$OUT_NGINX" "$OUT_NGINX_PROXY"; do
    if ! cmp -s "$TMP_OUT" "$target"; then
        cp -f "$TMP_OUT" "$target"
    fi
done

{
    echo "# Cloudflare IP ranges - auto-generated"
    echo

    while read -r ip; do
        echo "RemoteIPTrustedProxy $ip"
    done < "$TMP_IPS"

    echo
    echo "RemoteIPHeader CF-Connecting-IP"
} > "$TMP_OUT"

if ! cmp -s "$TMP_OUT" "$OUT_APACHE"; then
    cp -f "$TMP_OUT" "$OUT_APACHE"
fi
