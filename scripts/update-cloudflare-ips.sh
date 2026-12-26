#!/usr/bin/env bash
#
# Writes Cloudflare's published address ranges where nginx and Apache read them, so a site behind Cloudflare sees its
# visitor's address. The installer runs it on every install and update. A list that did not arrive whole changes nothing.
set -euo pipefail

cd "$(dirname "$0")"

# (Open)LiteSpeed get no list: they take the FIRST X-Forwarded-For address, which a visitor writes even through
# Cloudflare, so they trust no proxy at the edge (LiteSpeedTrait::withRealIpConfig).

OUT_NGINX="../webserver-config/nginx/cloudflare-realip.conf"
OUT_NGINX_PROXY="../webserver-config/nginx-proxy/cloudflare-realip.conf"
OUT_APACHE="../webserver-config/apache/cloudflare-realip.conf"

TMP_OUT="$(mktemp)"
trap 'rm -f "$TMP_OUT"' EXIT

IPV4="$(curl --proto '=https' -fsSL https://www.cloudflare.com/ips-v4)"
IPV6="$(curl --proto '=https' -fsSL https://www.cloudflare.com/ips-v6)"
# Cloudflare ends its lists without a line break, and `read` alone would skip the last range; <<< adds the break.
RANGES="$IPV4"$'\n'"$IPV6"

while read -r range; do
    if [[ ! "$range" =~ ^[0-9a-fA-F.:]+/[0-9]{1,3}$ ]]; then
        echo "Cloudflare's address list holds something other than address ranges; keeping the ranges there are" >&2
        exit 1
    fi
done <<<"$RANGES"

# One line per range: <before the range> <after it> <the header line> <target>...
write_ranges() {
    local before="$1" after="$2" header="$3" target
    shift 3
    {
        printf '# Cloudflare IP ranges - auto-generated\n\n'
        while read -r range; do
            printf '%s%s%s\n' "$before" "$range" "$after"
        done <<<"$RANGES"
        printf '\n%s\n' "$header"
    } >"$TMP_OUT"
    for target in "$@"; do
        cmp -s "$TMP_OUT" "$target" || cp -f "$TMP_OUT" "$target"
    done
}

write_ranges 'set_real_ip_from ' ';' 'real_ip_header CF-Connecting-IP;' "$OUT_NGINX" "$OUT_NGINX_PROXY"
write_ranges 'RemoteIPTrustedProxy ' '' 'RemoteIPHeader CF-Connecting-IP' "$OUT_APACHE"
