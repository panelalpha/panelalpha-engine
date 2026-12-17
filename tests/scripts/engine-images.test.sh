#!/bin/bash
#
# ensure_service_image() reads a compose service's spec before the service starts, so a spec it cannot read (no jq,
# as in the root broker) stops the caller instead of passing as a service without an image.
#
#   bash tests/scripts/engine-images.test.sh

set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../../scripts" && pwd)"
REPO_DIR="$(dirname "$SCRIPT_DIR")"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

for fn in engine_image_inputs engine_context_files engine_image_sources engine_image_built_from engine_published_sources \
    engine_retag_built_from ensure_service_image; do
    sed -n "/^${fn}() {/,/^}\$/p" "$SCRIPT_DIR/engine-images.sh" >>"$TMP/funcs.sh"
done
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

# The test's compose: `config` answers what the case put in $TMP/config.json, or fails as $CONFIG_RC says. Every call
# and every docker call is kept in $TMP/calls.
CONFIG_RC=0
compose() {
    printf 'compose %s\n' "$*" >>"$TMP/calls"
    case " $* " in
    *" config --format json "*)
        [ "$CONFIG_RC" -eq 0 ] || return "$CONFIG_RC"
        cat "$TMP/config.json"
        ;;
    esac
}

# docker: an image inspect prints the label the case sets in STUB_LABEL (empty: no such image), the registry is never
# asked, and no other tag was built from the sources.
STUB_LABEL=""
docker() {
    printf 'docker %s\n' "$*" >>"$TMP/calls"
    case "$1" in
    image)
        case " $* " in
        *" inspect "*)
            printf '%s\n' "$STUB_LABEL"
            [ -n "$STUB_LABEL" ]
            return
            ;;
        esac
        ;;
    images) return 0 ;;
    esac
    return 0
}
# timeout runs the command it is given; the test's docker answers, so there is nothing to wait 30 s for.
timeout() { shift; "$@"; }

# A context the tree builds: a Dockerfile that copies one file, so engine_image_sources() hashes something. `compose
# config` writes the build context as an absolute path, as it is the engine directory's ./dockerfiles in production.
mkdir -p "$TMP/context"
printf 'FROM scratch\nCOPY app.txt /app/app.txt\n' >"$TMP/context/Dockerfile"
printf 'app\n' >"$TMP/context/app.txt"
sources() { engine_image_sources "$TMP/context" Dockerfile; }

# One case: the spec of `sites-http`, as "<image>|<context>|<dockerfile>". Empty: the service is not in the file.
spec() { printf '%s\n' "$1" >"$TMP/config.json"; : >"$TMP/calls"; }

run() { # run <service>: stdout+stderr of the call, exit code in RC
    OUT=$(ensure_service_image "$1" 2>&1)
    RC=$?
}

# installer.sh carries the same hash, as it runs before the tree is on the host: the two must agree on every image.
for fn in engine_image_inputs engine_context_files engine_image_sources; do
    check "$fn is installer.sh's" "$(sed -n "/^${fn}() {/,/^}\$/p" "$SCRIPT_DIR/installer.sh")" \
        "$(sed -n "/^${fn}() {/,/^}\$/p" "$SCRIPT_DIR/engine-images.sh")"
done

# The broker image installs jq, the one tool ensure_service_image() reads the spec with.
check "the root broker image installs jq" "1" \
    "$(sed -n '/apt-get install -y --no-install-recommends/,/docker-ce-cli/p' "$REPO_DIR/dockerfiles/Dockerfile-root-broker" |
        awk '$1 == "jq" { n++ } END { print n + 0 }')"

# The spec of a service the tree builds, for the cases that need one.
BUILD_SPEC=$(printf '{"services":{"sites-http":{"image":"ghcr.io/panelalpha/app-nginx:v2.5.0","build":{"context":"%s","dockerfile":"Dockerfile"}}}}' "$TMP/context")
spec "$BUILD_SPEC"

# jq missing: the caller must be told, not handed an empty spec.
PATH_SAVED=$PATH
# shellcheck disable=SC2123 # a PATH without jq is the point here
PATH=/nonexistent
run sites-http
PATH=$PATH_SAVED
check "a missing jq fails the call" "1" "$RC"
check "a missing jq says so" "yes" "$([[ "$OUT" == *"jq is not installed"* ]] && echo yes)"
check "a missing jq starts nothing" "" "$(sed -n '/compose build/p;/compose up/p' "$TMP/calls")"

# The compose configuration itself cannot be read (a link to a file that is gone, docker compose failing).
CONFIG_RC=1
run sites-http
CONFIG_RC=0
check "an unreadable compose configuration fails the call" "1" "$RC"
check "an unreadable compose configuration says so" "yes" \
    "$([[ "$OUT" == *"compose configuration could not be read"* ]] && echo yes)"

# jq is there but the configuration is not JSON: still read as unreadable, not as a service without an image.
spec 'not json'
run sites-http
check "a specification jq cannot read fails the call" "1" "$RC"
check "a specification jq cannot read says so" "yes" \
    "$([[ "$OUT" == *"specification could not be read"* ]] && echo yes)"
check "a specification jq cannot read starts nothing" "" "$(sed -n '/compose build/p;/compose up/p' "$TMP/calls")"

# The service is not in the file at all (the wrong host-state link): that is not a service without an image either.
spec '{"services":{"other":{"image":"img"}}}'
run sites-http
check "a service the file does not name fails the call" "1" "$RC"
check "a service the file does not name says so" "yes" \
    "$([[ "$OUT" == *"names no image for the sites-http service"* ]] && echo yes)"

# The image was built from this tree's sources: current, build nothing, say nothing.
spec "$BUILD_SPEC"
STUB_LABEL=$(sources)
run sites-http
check "an image built from these sources passes" "0" "$RC"
check "an image built from these sources says nothing" "" "$OUT"
check "an image built from these sources is not built again" "" "$(sed -n '/compose build/p' "$TMP/calls")"

# An image built from other sources is rebuilt from this tree, with the hash as its label.
spec "$BUILD_SPEC"
STUB_LABEL=other
run sites-http
check "an image from other sources builds" "0" "$RC"
check "an image from other sources is built with the hash" "yes" \
    "$([[ "$(sed -n '/compose build/p' "$TMP/calls")" == *"--build-arg PANELALPHA_SOURCES=$(sources)"* ]] && echo yes)"
check "an image from other sources says it is rebuilt" "yes" \
    "$([[ "$OUT" == *"was built from other sources"* ]] && echo yes)"

# A named context (additional_contexts) the Dockerfile copies from counts in the hash, as installer.sh counts it.
mkdir -p "$TMP/named"
printf 'named\n' >"$TMP/named/n.txt"
printf 'FROM scratch\nCOPY app.txt /app/app.txt\nCOPY --from=extra n.txt /app/n.txt\n' >"$TMP/context/Dockerfile.named"
spec "$(printf '{"services":{"sites-http":{"image":"ghcr.io/panelalpha/app-nginx:v2.5.0","build":{"context":"%s","dockerfile":"Dockerfile.named","additional_contexts":{"extra":"%s"}}}}}' "$TMP/context" "$TMP/named")"
STUB_LABEL=$(engine_image_sources "$TMP/context" Dockerfile.named "extra=$TMP/named")
run sites-http
check "an image built from these sources and its named context passes" "0|" "$RC|$(sed -n '/compose build/p' "$TMP/calls")"
check "  and its hash is not the one without the context" "yes" \
    "$([ "$STUB_LABEL" != "$(engine_image_sources "$TMP/context" Dockerfile.named)" ] && echo yes)"
printf 'changed\n' >"$TMP/named/n.txt"
run sites-http
check "a change in the named context rebuilds" "0|yes" "$RC|$([[ -n "$(sed -n '/compose build/p' "$TMP/calls")" ]] && echo yes)"

# A pull-only service (no build context) still passes on an image the host has, and pulls when it does not.
spec '{"services":{"sites-http":{"image":"ghcr.io/panelalpha/app-nginx:v2.5.0"}}}'
STUB_LABEL=present
run sites-http
check "a pulled image the host has passes" "0" "$RC"
check "a pulled image the host has is not pulled" "" "$(sed -n '/compose pull/p' "$TMP/calls")"
STUB_LABEL=""
run sites-http
check "a pulled image the host lacks is pulled" "yes" "$([[ -n "$(sed -n '/compose pull/p' "$TMP/calls")" ]] && echo yes)"

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
