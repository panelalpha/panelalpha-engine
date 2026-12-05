#!/bin/bash
#
# webserver.sh's check that the front answers on 80/443, run the way the root broker runs a proxy-server switch from
# the panel: a clean environment (the broker's PATH and HOME only), the host's network, and the broker container's own
# tools, which have curl but no `ip`. The front binds the host's addresses, not loopback, so the check has to find
# them without `ip`; it read none there and probed 127.0.0.1 alone, and every switch from the API failed and rolled
# back while the same switch from a shell worked.
#
#   bash tests/scripts/webserver-front-probe.test.sh
#
# Needs bash, coreutils, awk, grep and sed; no root, no docker, no network.

set -uo pipefail

ROOT="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../.." && pwd)"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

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
cat >"$BIN/curl" <<'EOF'
#!/bin/bash
echo "$*" >>"$CURL_LOG"
url="${*: -1}"
case " $* " in *" --noproxy * "*) ;; *) [ -n "${https_proxy:-}" ] && { printf 000; exit 7; } ;; esac
if [ "$url" = "https://$FRONT_ADDRESS/" ]; then printf 200; exit 0; fi
printf 000
exit 7
EOF
chmod +x "$BIN/curl"

# The kernel's local address table as /proc/net/fib_trie prints it: loopback, a Docker bridge and the host's address,
# each twice (the Main and Local tables).
FIB="$TMP/fib_trie"
cat >"$FIB" <<'EOF'
Main:
  +-- 0.0.0.0/0 3 0 5
     |-- 0.0.0.0
        /0 universe UNICAST
     +-- 127.0.0.0/8 2 0 2
        +-- 127.0.0.0/31 1 0 0
           |-- 127.0.0.0
              /8 host LOCAL
           |-- 127.0.0.1
              /32 host LOCAL
        |-- 127.255.255.255
           /32 link BROADCAST
     |-- 172.17.0.1
        /32 host LOCAL
     +-- 203.0.113.0/28 2 0 2
        |-- 203.0.113.0
           /28 link UNICAST
        |-- 203.0.113.7
           /32 host LOCAL
        |-- 203.0.113.15
           /32 link BROADCAST
Local:
  +-- 0.0.0.0/0 3 0 5
     |-- 127.0.0.1
        /32 host LOCAL
     |-- 172.17.0.1
        /32 host LOCAL
     |-- 203.0.113.7
        /32 host LOCAL
EOF

# The check as the broker runs it: env -i, the broker's PATH (here, its tools), HOME=/root.
as_broker() { # <front address> [extra env...]
    local front=$1
    shift
    : >"$TMP/curl.log"
    env -i PATH="$BIN" HOME=/root FIB_TRIE_FILE="$FIB" CURL_LOG="$TMP/curl.log" FRONT_ADDRESS="$front" "$@" \
        "$BIN/bash" -c "source '$ROOT/scripts/webserver.sh' >/dev/null 2>&1; front_answers"
}

echo "front_answers in the root broker's context"

check "the broker has no ip, as in its image" "" "$(env -i PATH="$BIN" "$BIN/bash" -c 'command -v ip')"

as_broker 203.0.113.7
check "a front on the host's address answers, found without ip" "0" "$?"
check "the host's addresses are probed before loopback" \
    "https://172.17.0.1/ https://203.0.113.7/" "$(awk '{print $NF}' "$TMP/curl.log" | tr '\n' ' ' | sed 's/ $//')"

as_broker 127.0.0.1
check "a front bound to every address answers on loopback last" "0" "$?"
check "after every host address" "https://127.0.0.1/" "$(tail -n1 "$TMP/curl.log" | awk '{print $NF}')"

as_broker 198.51.100.1
check "nothing answering fails the check" "1" "$?"
check "having probed each local address once" "3" "$(grep -c . "$TMP/curl.log")"

as_broker 203.0.113.7 https_proxy=http://proxy.invalid:3128 HTTPS_PROXY=http://proxy.invalid:3128
check "a proxy in the environment is not asked for the host's own address" "0" "$?"

FIB_MISSING="$TMP/none"
: >"$TMP/curl.log"
env -i PATH="$BIN" HOME=/root FIB_TRIE_FILE="$FIB_MISSING" CURL_LOG="$TMP/curl.log" FRONT_ADDRESS=127.0.0.1 \
    "$BIN/bash" -c "source '$ROOT/scripts/webserver.sh' >/dev/null 2>&1; front_answers"
check "with no address table at all, loopback is still tried" "0 https://127.0.0.1/" "$? $(awk '{print $NF}' "$TMP/curl.log")"

echo
echo "$PASS passed, $FAIL failed"
[ "$FAIL" -eq 0 ]
