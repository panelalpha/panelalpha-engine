#!/bin/bash
#
# configure-monit.sh notes whether it brought monit to the host, and deconfigure-monit.sh (run by uninstall.sh) then
# removes that monit again; a monit the host had before keeps running with only the engine's file gone.
#
#   bash tests/scripts/monit-uninstall.test.sh

set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../../scripts" && pwd)"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

BIN="$TMP/bin"
mkdir -p "$BIN" "$TMP/engine/scripts" "$TMP/etc/monit/conf.d"
cp "$SCRIPT_DIR/monit.conf.example" "$SCRIPT_DIR/monit-script.sh.example" "$TMP/engine/scripts/"
for tool in apt-get systemctl; do
    printf '#!/bin/bash\nprintf "%s %%s\\n" "$*" >>"%s/calls"\n' "$tool" "$TMP" >"$BIN/$tool"
done
printf '#!/bin/bash\n[ -f "%s/had-monit" ]\n' "$TMP" >"$BIN/dpkg"
chmod +x "$BIN"/*
export PATH="$BIN:$PATH"
export PANELALPHA_ENGINE_DIR="$TMP/engine"
export PANELALPHA_MONIT_CONF="$TMP/etc/monit/conf.d/panelalpha.conf"
export PANELALPHA_MONIT_MARKER="$TMP/etc/panelalpha/monit-installed-by-engine"
export PANELALPHA_MEMORY_LOG_DIR="$TMP/var/log/panelalpha"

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
there() { [ -e "$1" ] && echo yes || echo no; }
logged() { grep -qxF -- "$1" "$TMP/calls" 2>/dev/null && echo yes || echo no; }

echo "a host without monit"
: >"$TMP/calls"
rm -f "$TMP/had-monit"
bash "$SCRIPT_DIR/configure-monit.sh" >/dev/null 2>&1
check "the engine's monit config is in place" "yes" "$(there "$PANELALPHA_MONIT_CONF")"
check "and it is noted that the engine brought monit" "yes" "$(there "$PANELALPHA_MONIT_MARKER")"
: >"$TMP/calls"
bash "$SCRIPT_DIR/deconfigure-monit.sh" >/dev/null 2>&1
check "uninstall stops and removes that monit" "yes yes" "$(logged 'systemctl disable --now monit') $(logged 'apt-get -o DPkg::Lock::Timeout=300 purge -y monit')"
check "  and its config and the note go" "no no" "$(there "$PANELALPHA_MONIT_CONF") $(there "$PANELALPHA_MONIT_MARKER")"

echo "what memory-pressure.sh recorded"
mkdir -p "$PANELALPHA_MEMORY_LOG_DIR"
touch "$PANELALPHA_MEMORY_LOG_DIR"/{memory-pressure.log,memory-pressure-restarts,monit_psdump_2026-12-18_14-00-00.log}
bash "$SCRIPT_DIR/deconfigure-monit.sh" >/dev/null 2>&1
check "goes with the folder" "no" "$(there "$PANELALPHA_MEMORY_LOG_DIR")"
mkdir -p "$PANELALPHA_MEMORY_LOG_DIR"
touch "$PANELALPHA_MEMORY_LOG_DIR"/{memory-pressure.log,other.log}
bash "$SCRIPT_DIR/deconfigure-monit.sh" >/dev/null 2>&1
check "  a file of someone else keeps the folder" "no yes" "$(there "$PANELALPHA_MEMORY_LOG_DIR/memory-pressure.log") $(there "$PANELALPHA_MEMORY_LOG_DIR/other.log")"

echo "a re-run over the engine's own monit"
rm -f "$TMP/had-monit"
bash "$SCRIPT_DIR/configure-monit.sh" >/dev/null 2>&1
touch "$TMP/had-monit"
bash "$SCRIPT_DIR/configure-monit.sh" >/dev/null 2>&1
check "keeps the note that the engine brought it" "yes" "$(there "$PANELALPHA_MONIT_MARKER")"
bash "$SCRIPT_DIR/deconfigure-monit.sh" >/dev/null 2>&1

echo "a host that had monit"
: >"$TMP/calls"
touch "$TMP/had-monit"
bash "$SCRIPT_DIR/configure-monit.sh" >/dev/null 2>&1
check "nothing is noted" "no" "$(there "$PANELALPHA_MONIT_MARKER")"
: >"$TMP/calls"
bash "$SCRIPT_DIR/deconfigure-monit.sh" >/dev/null 2>&1
check "uninstall only drops the engine's config and restarts monit" "no yes no" \
    "$(there "$PANELALPHA_MONIT_CONF") $(logged 'systemctl restart monit') $(grep -c purge "$TMP/calls" | sed 's/^0$/no/;s/^[1-9].*/yes/')"

echo
echo "$PASS passed, $FAIL failed"
[ "$FAIL" -eq 0 ]
