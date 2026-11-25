#!/bin/bash
#
# prewarm-images.sh's background warm holds none of its caller's descriptors, so an installer lock or
# log pipe it inherits is released when the caller exits, not when the warm ends.
#
#   bash tests/scripts/prewarm-images.test.sh

set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../../scripts" && pwd)"
W="$(mktemp -d)"
trap 'rm -rf "$W"' EXIT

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

mkdir -p "$W/bin" "$W/log"
touch "$W/docker-compose.yml"
sed -e "s#/opt/panelalpha/shared-hosting/docker-compose.yml#$W/docker-compose.yml#" \
    -e "s#/opt/panelalpha/log/prewarm#$W/log#" \
    "$SCRIPT_DIR/prewarm-images.sh" >"$W/prewarm-images.sh"
cat >"$W/bin/docker" <<DOCKER
#!/bin/bash
targets=\$(for fd in /proc/\$\$/fd/*; do readlink "\$fd"; done)
grep -c "^$W/held-" <<<"\$targets" >"$W/held"
DOCKER
chmod +x "$W/bin/docker"

(
    exec 63>"$W/held-63" 200>"$W/held-200"
    PATH="$W/bin:$PATH" bash "$W/prewarm-images.sh" >/dev/null
)
for _ in $(seq 50); do
    [[ -s "$W/held" ]] && break
    sleep 0.1
done

check "the warm ran" "yes" "$([[ -s "$W/held" ]] && echo yes || echo no)"
check "the warm holds none of the caller's descriptors" "0" "$(cat "$W/held" 2>/dev/null)"

printf '\n%d passed, %d failed\n' "$PASS" "$FAIL"
[[ "$FAIL" -eq 0 ]]
