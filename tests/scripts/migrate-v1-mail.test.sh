#!/bin/bash
# scripts/migrate-v1/exim-bridge.sh: a rollback points Engine 1.0's Exim at Docker's bridge as it is now, and the move
# takes away a redirect of port 25 added by hand. docker, iptables, ip and ss are stubs.
set -euo pipefail

SCRIPTS="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../scripts/migrate-v1" && pwd)"
WORK_DIR="$(mktemp -d)"
trap 'rm -rf "$WORK_DIR"' EXIT
LOG="$WORK_DIR/calls.log"
mkdir -p "$WORK_DIR/bin"

GATEWAY=172.20.0.1 NAT='' LISTENING=''
export LOG
docker() { [ -n "$GATEWAY" ] && echo "$GATEWAY"; }
ip() { echo "ip $*" >>"$LOG"; }
ss() { printf 'LISTEN 0 20 %s 0.0.0.0:*\n' $LISTENING; }
sleep() { :; }
# A command, not a function: the rules reach it through xargs.
cat >"$WORK_DIR/bin/iptables" <<'STUB'
#!/bin/bash
case "$*" in
*-S) [ "$NAT" != fails ] || exit 4; printf '%s\n' "$NAT" ;;
*) printf 'iptables'; printf ' [%s]' "$@"; echo ;;
esac | if [ "${*: -1}" = -S ]; then cat; else cat >>"$LOG"; fi
STUB
chmod +x "$WORK_DIR/bin/iptables"
PATH="$WORK_DIR/bin:$PATH"

# shellcheck source=../../scripts/migrate-v1/exim-bridge.sh
. "$SCRIPTS/exim-bridge.sh"

failures=0
expect() {
    if [ "$2" = "$3" ]; then echo "PASS: $1"; else
        echo "FAIL: $1 -- expected '$2', got '$3'"
        failures=$((failures + 1))
    fi
}

ENGINE="$WORK_DIR/engine"
FILES="config/exim/update-exim4.conf.conf templates/config/exim-update-conf.blade.php templates/config/exim/update-exim4.conf.conf"
config() { # <listen addresses>
    local f
    for f in $FILES; do
        mkdir -p "$ENGINE/$(dirname "$f")"
        printf "dc_smarthost=''\ndc_local_interfaces='%s'\ndc_relay_nets='127.0.0.0/8 ; 172.16.0.0/12'" "$1" >"$ENGINE/$f"
    done
}
listens() { for f in $FILES; do sed -n "s/^dc_local_interfaces='\(.*\)'/\1/p" "$ENGINE/$f"; done | sort -u; }

config '127.0.0.1 ; 172.17.0.1'
point_exim_at_bridge "$ENGINE"
expect "Exim follows the bridge, in its config and both templates" '127.0.0.1 ; 172.20.0.1' "$(listens)"
expect "the other lines stay" "dc_smarthost='' dc_relay_nets='127.0.0.0/8 ; 172.16.0.0/12'" \
    "$(grep -v ^dc_local "$ENGINE/config/exim/update-exim4.conf.conf" | paste -sd' ')"
point_exim_at_bridge "$ENGINE"
expect "a second rollback changes nothing" '127.0.0.1 ; 172.20.0.1' "$(listens)"
GATEWAY=172.17.0.1
point_exim_at_bridge "$ENGINE"
expect "back on Docker's own address, Exim follows it back" '127.0.0.1 ; 172.17.0.1' "$(listens)"
GATEWAY=10.200.0.1
config '127.0.0.1 ; 172.17.0.1 ; 172.20.0.1 ; 172.17.0.10'
point_exim_at_bridge "$ENGINE"
expect "both old addresses go, an address of the operator's stays" '127.0.0.1 ; 172.17.0.10 ; 10.200.0.1' "$(listens)"
config ''
point_exim_at_bridge "$ENGINE"
expect "an Exim that listens everywhere is left alone" '' "$(listens)"
GATEWAY=''
config '127.0.0.1 ; 172.17.0.1'
point_exim_at_bridge "$ENGINE"
expect "an unknown bridge changes nothing" '127.0.0.1 ; 172.17.0.1' "$(listens)"

export NAT='-P PREROUTING ACCEPT
-A PREROUTING -d 172.20.0.1/32 -p tcp -m tcp --dport 25 -m comment --comment "mail fix" -j DNAT --to-destination 172.17.0.1:25
-A PREROUTING -d 172.20.0.1/32 -p tcp -m tcp --dport 2525 -j DNAT --to-destination 172.17.0.1:25
-A DOCKER ! -i docker0 -p tcp -m tcp --dport 25 -j DNAT --to-destination 172.17.0.5:25'
GATEWAY=172.20.0.1
: >"$LOG"
remove_exim_redirect
expect "only the redirect of port 25 to the old address goes, a quoted comment whole" \
    '[-D] [PREROUTING] [-d] [172.20.0.1/32] [-p] [tcp] [-m] [tcp] [--dport] [25] [-m] [comment] [--comment] [mail fix] [-j] [DNAT] [--to-destination] [172.17.0.1:25]' \
    "$(grep -o '\[-D\].*' "$LOG")"
expect "and the old address leaves docker0" 'ip addr del 172.17.0.1/32 dev docker0' "$(grep '^ip ' "$LOG")"
: >"$LOG"
GATEWAY=172.17.0.1
remove_exim_redirect
expect "a bridge on Docker's own address is left alone" '' "$(cat "$LOG")"
GATEWAY=172.20.0.1 NAT=fails
remove_exim_redirect
expect "a host whose rules cannot be read goes on" 0 $?

LISTENING='127.0.0.1:25 172.20.0.1:25'
exim_answers && r=0 || r=$?
expect "Exim on the bridge answers" 0 "$r"
LISTENING='127.0.0.1:25 172.20.0.1:2525'
exim_answers && r=0 || r=$?
expect "Exim on loopback alone does not" 1 "$r"

order=$(grep -nE '^(remove_exim_redirect|point_exim_at_bridge|say "Starting Engine 1.0"|exim_answers)|^    systemctl restart docker' "$SCRIPTS/rollback-v1.sh" |
    sed 's/^[0-9]*: *//; s/ .*//' | paste -sd' ')
expect "the rollback does it between Docker's restart and Engine 1.0's start" \
    'systemctl remove_exim_redirect point_exim_at_bridge say exim_answers' "$order"
expect "the import writes the whole mail configuration, the relay included" 1 \
    "$(grep -cE '^artisan system:exim:rebuild( \|\||$)' "$SCRIPTS/import-v2.sh")"

[ "$failures" -eq 0 ] || exit 1
