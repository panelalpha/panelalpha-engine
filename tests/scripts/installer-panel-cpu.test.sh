#!/bin/bash
#
# installer.sh's uncap_panel_cpu: an engine update that does not deploy the panel lifts the engine's default 0.75-core
# cap from the panel's running container, and nothing else.
#
#   bash tests/scripts/installer-panel-cpu.test.sh

set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../../scripts" && pwd)"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

sed -n '/^uncap_panel_cpu() {/,/^}$/p' "$SCRIPT_DIR/installer.sh" >"$TMP/funcs.sh"
# shellcheck source=/dev/null
source "$TMP/funcs.sh"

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

PANEL_PROJECT=panel
echo_info() { echo "info:$1"; }
panel_project_exists() { [ -f "$TMP/project" ]; }

# The host's docker exec runs the script in a shell whose docker is the stub below: the project's own Docker.
docker() {
    if [ "$1" = exec ]; then
        [ "$2" = "$PANEL_PROJECT" ] || return 1
        [ -f "$TMP/project-down" ] && return 1
        shift 2
        [ "$1" = sh ] && [ "$2" = -c ] || return 1
        PATH="$TMP/bin:$PATH" sh -c "$3"
        return
    fi
    return 1
}
mkdir -p "$TMP/bin"
cat >"$TMP/bin/docker" <<STUB
#!/bin/bash
case "\$1 \$2" in
"info --format") cat "$TMP/ncpu" ;;
"ps -q") cat "$TMP/containers" 2>/dev/null ;;
"inspect --format") cat "$TMP/nano-\${!#}" ;;
"update --cpus") echo "update \$3 \$4" >>"$TMP/calls" ;;
esac
STUB
chmod +x "$TMP/bin/docker"

setup() {
    rm -f "$TMP"/nano-* "$TMP/calls" "$TMP/containers" "$TMP/project-down"
    touch "$TMP/project" "$TMP/calls"
    echo 8 >"$TMP/ncpu"
}

setup
echo c1 >"$TMP/containers"
echo 750000000 >"$TMP/nano-c1"
out=$(uncap_panel_cpu)
check "the engine's default cap is lifted to every CPU the project's Docker has" "0|update 8 c1" "$?|$(cat "$TMP/calls")"
check "and says so" "info:The panel's 0.75-core CPU cap is lifted; it may use all 8 CPUs" "$out"

setup
echo c1 >"$TMP/containers"
echo 2000000000 >"$TMP/nano-c1"
out=$(uncap_panel_cpu)
check "a limit someone set is kept" "0||" "$?|$(cat "$TMP/calls")|$out"

setup
echo c1 >"$TMP/containers"
echo 0 >"$TMP/nano-c1"
out=$(uncap_panel_cpu)
check "an uncapped panel is left alone" "0||" "$?|$(cat "$TMP/calls")|$out"

setup
rm "$TMP/project"
out=$(uncap_panel_cpu)
check "an engine with no panel project: nothing" "0||" "$?|$(cat "$TMP/calls")|$out"

setup
echo c1 >"$TMP/containers"
echo 750000000 >"$TMP/nano-c1"
touch "$TMP/project-down"
out=$(uncap_panel_cpu)
check "a panel project that is not running does not fail the update" "0||" "$?|$(cat "$TMP/calls")|$out"

check "an update that does not deploy the panel lifts it; one that does deploys it without the cap" \
    "$(printf '%s\n' 'if [ "$ENGINE_OP" = update ] && ! have_deploy_target; then' '    uncap_panel_cpu' 'fi')" \
    "$(grep -B1 -A1 '^    uncap_panel_cpu$' "$SCRIPT_DIR/installer.sh")"

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
