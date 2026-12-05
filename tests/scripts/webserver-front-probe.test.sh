#!/bin/bash
#
# webserver.sh's check that the front answers on 80/443, run the way the root broker runs a proxy-server switch from
# the panel: a clean environment (the broker's PATH and HOME only), the host's network, and the broker container's own
# tools, which have curl but no `ip`. The front binds the host's addresses, not loopback, so the check has to find
# them without `ip`; it read none there and probed loopback alone, and every switch from the API failed and rolled
# back while the same switch from a shell worked.
#
#   bash tests/scripts/webserver-front-probe.test.sh
#
# Needs bash, coreutils, awk, grep and sed; no root, no docker, no network.

set -uo pipefail

ROOT="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../.." && pwd)"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
# shellcheck source=test-network.sh
. "$ROOT/tests/scripts/test-network.sh"

HOST=$TN_DOCUMENTATION_3
HOST_NET=$(tn_prefix "$HOST" 28)
HOST_NET=${HOST_NET%/*}
ELSEWHERE=$TN_DOCUMENTATION_2
FORGED=$TN_DOCUMENTATION_1
BRIDGE=$TN_DOCKER_BRIDGE_GATEWAY
LOOPBACK_NET=${TN_LOOPBACK_CIDR%/*}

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

# The broker container's tools: everything the script needs, curl, and no `ip`.
BIN="$TMP/broker-bin"
mkdir -p "$BIN"
for tool in bash sh env cat cut head tail sort uniq tr dirname basename readlink mkdir rm ln date sleep timeout \
    awk gawk mawk grep sed flock; do
    found=$(command -v "$tool" 2>/dev/null) && ln -sf "$found" "$BIN/$tool"
done

# curl answers 200 on the address the front binds and nothing (000) anywhere else, loopback included.
cat >"$BIN/curl" <<'STUB'
#!/bin/bash
echo "$*" >>"$CURL_LOG"
url="${*: -1}"
case " $* " in *" --noproxy * "*) ;; *) [ -n "${https_proxy:-}" ] && { printf 000; exit 7; } ;; esac
if [ "$url" = "https://$FRONT_ADDRESS/" ]; then printf 200; exit 0; fi
printf 000
exit 7
STUB
chmod +x "$BIN/curl"

# The kernel's local address table as /proc/net/fib_trie prints it: loopback, a Docker bridge and the host's address,
# each twice (the Main and Local tables).
FIB="$TMP/fib_trie"
cat >"$FIB" <<TABLE
Main:
  +-- $TN_ANY_CIDR 3 0 5
     |-- $TN_ANY
        /0 universe UNICAST
     +-- $TN_LOOPBACK_CIDR 2 0 2
        +-- $LOOPBACK_NET/31 1 0 0
           |-- $LOOPBACK_NET
              /8 host LOCAL
           |-- $TN_LOOPBACK
              /32 host LOCAL
        |-- $(tn_add "$LOOPBACK_NET" 16777215)
           /32 link BROADCAST
     |-- $BRIDGE
        /32 host LOCAL
     +-- $HOST_NET/28 2 0 2
        |-- $HOST_NET
           /28 link UNICAST
        |-- $HOST
           /32 host LOCAL
        |-- $(tn_add "$HOST_NET" 15)
           /32 link BROADCAST
Local:
  +-- $TN_ANY_CIDR 3 0 5
     |-- $TN_LOOPBACK
        /32 host LOCAL
     |-- $BRIDGE
        /32 host LOCAL
     |-- $HOST
        /32 host LOCAL
TABLE

# The check as the broker runs it: env -i, the broker's PATH (here, its tools), HOME=/root.
as_broker() { # <front address> [extra env...]
    local front=$1
    shift
    : >"$TMP/curl.log"
    env -i PATH="$BIN" HOME=/root FIB_TRIE_FILE="$FIB" CURL_LOG="$TMP/curl.log" FRONT_ADDRESS="$front" "$@" \
        "$BIN/bash" -c "source '$ROOT/scripts/webserver.sh' >/dev/null 2>&1; front_answers"
}
probed() { awk '{print $NF}' "$TMP/curl.log" | tr '\n' ' ' | sed 's/ $//'; }

echo "front_answers in the root broker's context"

check "the broker has no ip, as in its image" "" "$(env -i PATH="$BIN" "$BIN/bash" -c 'command -v ip')"

as_broker "$HOST"
check "a front on the host's address answers, found without ip" "0" "$?"
check "the host's addresses are probed before loopback" "https://$BRIDGE/ https://$HOST/" "$(probed)"

as_broker "$TN_LOOPBACK"
check "a front bound to every address answers on loopback last" "0" "$?"
check "after every host address" "https://$TN_LOOPBACK/" "$(tail -n1 "$TMP/curl.log" | awk '{print $NF}')"

as_broker "$ELSEWHERE"
check "nothing answering fails the check" "1" "$?"
check "having probed each local address once" "3" "$(grep -c . "$TMP/curl.log")"
check "  and never the address a client might claim" "0" "$(grep -c "$FORGED" "$TMP/curl.log")"

as_broker "$HOST" https_proxy=http://proxy.invalid:3128 HTTPS_PROXY=http://proxy.invalid:3128
check "a proxy in the environment is not asked for the host's own address" "0" "$?"

: >"$TMP/curl.log"
env -i PATH="$BIN" HOME=/root FIB_TRIE_FILE="$TMP/none" CURL_LOG="$TMP/curl.log" FRONT_ADDRESS="$TN_LOOPBACK" \
    "$BIN/bash" -c "source '$ROOT/scripts/webserver.sh' >/dev/null 2>&1; front_answers"
check "with no address table at all, loopback is still tried" "0 https://$TN_LOOPBACK/" "$? $(probed)"

echo
echo "$PASS passed, $FAIL failed"
[ "$FAIL" -eq 0 ]
