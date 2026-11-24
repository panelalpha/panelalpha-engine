#!/bin/bash
#
# installer.sh's copy_missing: the default config it seeds fills in what a host
# lacks and keeps every file the host already has, on any cp.
#
#   bash tests/scripts/installer-config-copy.test.sh

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../../scripts" && pwd)"
W="$(mktemp -d)"
trap 'rm -rf "$W"' EXIT

sed -n "/^copy_missing() {/,/^}\$/p" "$SCRIPT_DIR/installer.sh" >"$W/funcs.sh"
# shellcheck source=/dev/null
source "$W/funcs.sh"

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

# A cp that, like coreutils 9.2-9.4 under -n, fails whenever it skips a file.
mkdir -p "$W/bin"
cat >"$W/bin/cp" <<STUB
#!/bin/bash
for a in "\$@"; do [ "\$a" = -n ] || [ "\$a" = -Rn ] && exit 1; done
exec $(command -v cp) "\$@"
STUB
chmod +x "$W/bin/cp"
PATH="$W/bin:$PATH"

T="$W/templates"
D="$W/config"
mkdir -p "$T/nginx/vhosts" "$T/fresh/deep" "$D/nginx"
echo template >"$T/nginx/nginx.conf"
echo template >"$T/nginx/mime.types"
echo template >"$T/fresh/deep/a.conf"
echo template >"$T/entrypoint.sh"
chmod 0755 "$T/entrypoint.sh"
ln -s nginx.conf "$T/nginx/default.conf"
echo operator >"$D/nginx/nginx.conf"

result=$( (copy_missing "$T" "$D" && echo done) 2>&1)
check "the copy succeeds when files are kept" done "$result"
check "a file the host has is kept" operator "$(cat "$D/nginx/nginx.conf")"
check "a file the host lacks is added beside it" template "$(cat "$D/nginx/mime.types")"
check "an empty directory is added" yes "$([ -d "$D/nginx/vhosts" ] && echo yes || echo no)"
check "a whole missing tree is added" template "$(cat "$D/fresh/deep/a.conf")"
check "a link stays a link" nginx.conf "$(readlink "$D/nginx/default.conf")"
check "an executable stays executable" yes "$([ -x "$D/entrypoint.sh" ] && echo yes || echo no)"

echo example >"$W/.env.example"
copy_missing "$W/.env.example" "$W/.env"
check "a single file is created when missing" example "$(cat "$W/.env")"
echo secret >"$W/.env"
copy_missing "$W/.env.example" "$W/.env"
check "a single file the host has is kept" secret "$(cat "$W/.env")"

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
