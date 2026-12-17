#!/bin/bash
#
# installer.sh's composer step: core's packages are built into its image, so a production install or update runs no
# composer. A host that runs core from the tree (--from-source, CORE_CODE=source in .env) gets the tree's vendor/, dev
# packages included, run by the engine's core image (its PHP and extensions) with composer taken out of the small bin
# image, so no composer image of its own is pulled. The composer images earlier releases used are removed.
#
#   bash tests/scripts/installer-composer.test.sh
#
# Needs bash and coreutils; no root, no docker.

set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../../scripts" && pwd)"
W="$(mktemp -d)"
trap 'rm -rf "$W"' EXIT

: >"$W/funcs.sh"
for fn in composer_in_core_image core_runs_from_tree install_composer_dependencies remove_retired_composer_images \
    record_core_runs_from_tree; do
    sed -n "/^${fn}() {/,/^}\$/p" "$SCRIPT_DIR/installer.sh" >>"$W/funcs.sh"
done
eval "$(grep -E '^(COMPOSER_BIN_IMAGE|RETIRED_COMPOSER_IMAGES)=' "$SCRIPT_DIR/installer.sh")"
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

echo_info() { echo "info:$1"; }
echo_error() {
    echo "error:$1"
    exit 101
}

# Stub state in $W: which images the host has (images), what the run fails at (fails), every call (calls).
docker() {
    printf '%s\n' "$*" >>"$W/calls"
    case "$1" in
    image) grep -qxF -- "${*: -1}" "$W/images" ;;
    pull) [ "$(cat "$W/fails" 2>/dev/null)" != pull ] && echo "${*: -1}" >>"$W/images" ;;
    create) echo c0ffee ;;
    cp)
        [ "$(cat "$W/fails" 2>/dev/null)" != cp ] || return 1
        echo '<?php // composer' >"${*: -1}"
        ;;
    run)
        local arg
        for arg in "$@"; do
            case "$arg" in *:/usr/local/bin/composer:ro) cp "${arg%%:*}" "$W/mounted-composer" ;; esac
        done
        [ "$(cat "$W/fails" 2>/dev/null)" != run ]
        ;;
    ps) [ "$(cat "$W/fails" 2>/dev/null)" != in-use ] || echo 1234 ;;
    rm | rmi) ;;
    esac
}

fresh() {
    : >"$W/calls"
    : >"$W/images"
    rm -f "$W/fails" "$W/mounted-composer"
}

PANELALPHA_DIR="$W/opt"
mkdir -p "$PANELALPHA_DIR/shared-hosting"
ENGINE_CORE_IMAGE=ghcr.io/panelalpha/engine-core:v9.9.9
FROM_SOURCE=0

fresh
out=$(install_composer_dependencies)
check "core run from its image gets no composer run" 0 "$(grep -c '^run ' "$W/calls")"
check "  nor a composer image" 0 "$(grep -c '^pull' "$W/calls")"

fresh
echo CORE_CODE=image >"$PANELALPHA_DIR/shared-hosting/.env"
install_composer_dependencies >/dev/null
check "CORE_CODE=image is the image too" 0 "$(grep -c '^run ' "$W/calls")"

fresh
echo "CORE_CODE='source'" >"$PANELALPHA_DIR/shared-hosting/.env"
install_composer_dependencies >/dev/null
check "a host whose .env says CORE_CODE=source gets its vendor tree on every run" 1 "$(grep -c '^run ' "$W/calls")"
rm -f "$PANELALPHA_DIR/shared-hosting/.env"

FROM_SOURCE=1
fresh
out=$(install_composer_dependencies)
run=$(grep '^run ' "$W/calls")
has() { [[ " $run " == *" $1 "* ]] && echo yes || echo no; }
check "composer runs in the engine's core image, by its PHP" yes "$(has "--entrypoint php ghcr.io/panelalpha/engine-core:v9.9.9 /usr/local/bin/composer install")"
check "on core's tree" yes "$(has "-v $PANELALPHA_DIR/shared-hosting/core:/app")"
check "with the dev packages" no "$(has --no-dev)"
check "it optimises the autoloader" yes "$(has --optimize-autoloader)"
check "composer is the bin image's one file" "<?php // composer" "$(cat "$W/mounted-composer")"
check "the bin image is pulled when the host lacks it" 1 "$(grep -c "^pull -q composer/composer:2.9-bin$" "$W/calls")"
check "no other composer image is pulled" 0 "$(grep -c 'pull.*engine-composer' "$W/calls")"
check "the container it was copied from is removed" 1 "$(grep -c '^rm -f c0ffee$' "$W/calls")"

fresh
echo composer/composer:2.9-bin >"$W/images"
install_composer_dependencies >/dev/null
check "a host that has the bin image does not pull it" 0 "$(grep -c '^pull' "$W/calls")"

fresh
printf '%s\n' "${RETIRED_COMPOSER_IMAGES[@]}" >"$W/images"
out=$(install_composer_dependencies)
check "the composer images earlier releases used are removed" 2 "$(grep -c '^rmi ' "$W/calls")"
check "  and it says so" 2 "$(grep -c "^info:Removed .*, which composer no longer runs in$" <<<"$out")"

fresh
printf '%s\n' "${RETIRED_COMPOSER_IMAGES[@]}" >"$W/images"
echo in-use >"$W/fails"
install_composer_dependencies >/dev/null
check "one a container still uses stays" 0 "$(grep -c '^rmi ' "$W/calls")"

for step in pull cp run; do
    fresh
    echo "$step" >"$W/fails"
    out=$(install_composer_dependencies)
    check "a failed $step stops the install with the reason" "error:composer install failed; core has no vendor tree" "$(tail -n1 <<<"$out")"
done

fresh
out=$(ENGINE_CORE_IMAGE='' install_composer_dependencies)
check "with no core image known it stops before running anything" "error:The engine's core image is not known, so composer cannot run|0" \
    "$(tail -n1 <<<"$out")|$(grep -c '^run ' "$W/calls")"

env="$W/env"
printf 'A=1\n#CORE_CODE=image' >"$env"
FROM_SOURCE=0 record_core_runs_from_tree "$env"
check "without --from-source the .env is left alone" $'A=1\n#CORE_CODE=image' "$(cat "$env")"
record_core_runs_from_tree "$env"
check "--from-source records CORE_CODE=source in place of the example's line" $'A=1\nCORE_CODE=source' "$(cat "$env")"
record_core_runs_from_tree "$env"
check "  once" $'A=1\nCORE_CODE=source' "$(cat "$env")"
printf 'CORE_CODE=image\n' >"$env"
record_core_runs_from_tree "$env"
check "  over an image host's own choice" "CORE_CODE=source" "$(cat "$env")"

check "the core image is the one prepare_engine_images made current" 1 \
    "$(sed -n '/^prepare_engine_images() {/,/^}$/p' "$SCRIPT_DIR/installer.sh" | grep -cF '$1 == "core" { print $2 }')"
main=$(sed -n '/^resolve_engine_version$/,$p' "$SCRIPT_DIR/installer.sh")
check "which runs before composer, which runs once the tree is in place" \
    "prepare_engine_images unzip_panelalpha_engine install_composer_dependencies" \
    "$(grep -oxE ' *(prepare_engine_images|unzip_panelalpha_engine|install_composer_dependencies)' <<<"$main" | tr -d ' ' | tr '\n' ' ' | sed 's/ $//')"
check "--from-source is recorded right after the .env is made" 1 \
    "$(grep -A1 'copy_missing /opt/panelalpha/shared-hosting/.env.example /opt/panelalpha/shared-hosting/.env' "$SCRIPT_DIR/installer.sh" | grep -c 'record_core_runs_from_tree /opt/panelalpha/shared-hosting/.env')"

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
