#!/bin/bash
#
# installer.sh's install and update count every image the release builds only when built from the clone's sources.
#
#   bash tests/scripts/installer-engine-images.test.sh

set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../../scripts" && pwd)"
REPO_DIR="$(dirname "$SCRIPT_DIR")"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

for fn in engine_image_inputs engine_context_files engine_image_sources engine_image_built_from engine_built_images \
    core_runs_from_tree engine_published_sources engine_retag_built_from ensure_engine_image ensure_engine_image_now engine_image_id \
    engine_image_wants_pull engine_image_keep_or_build ensure_engine_images_at_once prepare_engine_images engine_image_present prepare_kept_webserver_images remove_stale_engine_image_tags \
    without_deferred_services engine_stock_images pull_stock_images; do
    sed -n "/^${fn}() {/,/^}\$/p" "$SCRIPT_DIR/installer.sh" >>"$TMP/funcs.sh"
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

echo_error() {
    echo "error:$1"
    exit 101
}
echo_warning() { echo "warning:$1"; }
echo_info() { echo "info:$1"; }
ENGINE_IMAGES_CHANGED=0
ENGINE_IMAGE_BUILD_RETRY_DELAY=0

INSTALL_DIR="$TMP/install"
PANELALPHA_DIR="$TMP/opt"
SRC="$INSTALL_DIR/src"

# The services the stub compose file builds: service <TAB> Dockerfile. sites-db and core-db share one image.
SERVICES=$'core\tDockerfile-core\nroot-broker\tDockerfile-root-broker\nmail\tDockerfile-exim\nsites-db\tDockerfile-database\ncore-db\tDockerfile-database'
# A webserver variant's stub file reads "variant <name>": it adds sites-http, built from Dockerfile-<name>.
variant() { sed -n 's/^variant //p' "$SRC/docker-compose.yml-webserver" 2>/dev/null; }
image_of() {
    case "$1" in
    sites-db | core-db) echo image-database ;;
    sites-http) echo "image-$(variant)" ;;
    *) echo "image-$1" ;;
    esac
}

# Stub state in $TMP: local/<image>, registry/<image>, unbuildable, unreadable (the registry cannot be asked), slow
# (each registry answer takes a second) and slow-stock (a stock image pull takes two).
docker() {
    local args=("$@") service image
    case "$1" in
    compose)
        echo "${args[*]}" >>"$TMP/calls"
        [ -f "$SRC/docker-compose.yml-webserver" ] || return 1
        service="${!#}"
        image=$(image_of "$service")
        case " ${args[*]} " in
        *" config --format json "*)
            cp "$SRC/docker-compose.yml-webserver" "$TMP/webserver-read"
            while IFS=$'\t' read -r s f; do
                printf '"%s":{"image":"%s","build":{"context":"%s","dockerfile":"%s"%s}}\n' "$s" "$(image_of "$s")" "$SRC/dockerfiles" "$f" \
                    "$([ "$s" = core ] && printf ',"additional_contexts":{"core":"%s"}' "$SRC/core")"
            done < <(printf '%s\n' "$SERVICES"; [ -n "$(variant)" ] && printf 'sites-http\tDockerfile-%s\n' "$(variant)") | paste -sd, | sed 's/^/{"name":"shared-hosting","services":{"sites-dns-plain":{"image":"x"},/; s/$/}}/'
            ;;
        *" pull "*)
            # Every service named after the options, as one compose call pulls several.
            for service in $(sed -E 's/.* pull (--policy [a-z]+ |--[a-z-]+ )*//' <<<"${args[*]}"); do
                image=$(image_of "$service")
                [ -f "$TMP/local/$image" ] && [[ " ${args[*]} " != *" --policy always "* ]] && continue
                [ -f "$TMP/registry/$image" ] && cp "$TMP/registry/$image" "$TMP/local/$image"
            done
            true
            ;;
        *" build "*)
            grep -qx "$service" "$TMP/unbuildable" && return 1
            if grep -qx "$service" "$TMP/flaky"; then
                grep -vx "$service" "$TMP/flaky" >"$TMP/flaky.new"
                mv "$TMP/flaky.new" "$TMP/flaky"
                return 1
            fi
            printf '%s' "${args[*]}" | sed -n 's/.* --build-arg PANELALPHA_SOURCES=\([^ ]*\) .*/\1/p' >"$TMP/local/$image"
            ;;
        esac
        ;;
    buildx)
        [ "$2 $3 $4 $5" = 'imagetools inspect --format {{ index .Image.Config.Labels "panelalpha.sources.sha256" }}' ] || return 2
        echo "registry-asked ${!#}" >>"$TMP/calls"
        [ -f "$TMP/unreadable" ] && return 1
        [ -f "$TMP/slow" ] && sleep 1
        [ -f "$TMP/registry/${!#}" ] && cat "$TMP/registry/${!#}"
        ;;
    pull)
        echo "stock-pull ${!#}" >>"$TMP/calls"
        [ -f "$TMP/slow-stock" ] && sleep 2
        true
        ;;
    image)
        if [ "$#" = 3 ] && [ "$2" = inspect ]; then
            [ -f "$TMP/local/$3" ]
            return
        fi
        if [ "$2 $3 $4" = 'inspect --format {{.Id}}' ]; then
            [ -f "$TMP/local/${!#}" ] && printf 'sha256:%s' "$(cat "$TMP/local/${!#}")"
            return
        fi
        [ "$2 $3 $4" = 'inspect --format {{ index .Config.Labels "panelalpha.sources.sha256" }}' ] || return 2
        [ -f "$TMP/local/${!#}" ] && cat "$TMP/local/${!#}"
        ;;
    images)
        if [ "$2" = --format ]; then
            cat "$TMP/tags" 2>/dev/null
            return 0
        fi
        local label="${3#label=panelalpha.sources.sha256=}" f
        for f in "$TMP"/old/"${!#}":*; do
            [ -f "$f" ] && [ "$(cat "$f")" = "$label" ] && basename "$f"
        done
        true
        ;;
    ps) grep -qx -- "${4#ancestor=}" "$TMP/running" 2>/dev/null && echo running-id; return 0 ;;
    rmi) echo "rmi $2" >>"$TMP/calls" ;;
    tag)
        echo "tag $2 $3" >>"$TMP/calls"
        cp "$TMP/old/$2" "$TMP/local/$3"
        ;;
    esac
}

# core/ as the named context `core` gives it to Dockerfile-core: code, what .dockerignore leaves out, and one file a
# negated pattern takes back.
put() { mkdir -p "$(dirname "$1")" && printf '%s\n' "$2" >"$1"; }
release() {
    rm -rf "$SRC"
    mkdir -p "$SRC"
    cp -R "$REPO_DIR/dockerfiles" "$SRC/"
    put "$SRC/core/composer.json" '{}'
    put "$SRC/core/composer.lock" '{}'
    put "$SRC/core/app/Engine.php" 'engine v1'
    put "$SRC/core/vendor/pkg/a.php" 'a host vendor'
    put "$SRC/core/storage/logs/laravel.log" 'a log'
    put "$SRC/core/app/deep/debug.log" 'a log'
    put "$SRC/core/bootstrap/cache/packages.php" 'a cache'
    put "$SRC/core/bootstrap/cache/.keep" 'kept'
    printf '%s\n' '# what stays out' vendor /storage/ '**/*.log' 'app/*.tmp' 'bootstrap/cache/*' '!bootstrap/cache/.keep' \
        .dockerignore >"$SRC/core/.dockerignore"
    echo 'include: [docker-compose.yml-webserver]' >"$SRC/docker-compose.yml"
    echo 'nginx-proxy' >"$SRC/docker-compose.yml-nginx-proxy"
}
release
CORE=$(engine_image_sources "$SRC/dockerfiles" Dockerfile-core "core=$SRC/core")
BROKER=$(engine_image_sources "$SRC/dockerfiles" Dockerfile-root-broker)
MAIL=$(engine_image_sources "$SRC/dockerfiles" Dockerfile-exim)
DB=$(engine_image_sources "$SRC/dockerfiles" Dockerfile-database)

host() {
    rm -rf "$PANELALPHA_DIR" "$TMP/local" "$TMP/registry" "$TMP/old" "$TMP/unreadable" "$TMP/slow"
    mkdir -p "$PANELALPHA_DIR/shared-hosting" "$TMP/local" "$TMP/registry" "$TMP/old"
    echo 'apache' >"$PANELALPHA_DIR/shared-hosting/docker-compose.yml-webserver"
    echo 'COMPOSE_PROFILES=full' >"$PANELALPHA_DIR/shared-hosting/.env"
    : >"$TMP/unbuildable"
    : >"$TMP/flaky"
    : >"$TMP/calls"
    rm -f "$TMP/tags" "$TMP/running"
    ENGINE_IMAGES_CHANGED=0
}
local_image() { printf '%s' "$2" >"$TMP/local/$(image_of "$1")"; }
published() { printf '%s' "$2" >"$TMP/registry/$(image_of "$1")"; }
all_local() { local_image core "$CORE"; local_image root-broker "$BROKER"; local_image mail "$MAIL"; local_image sites-db "$DB"; }
all_published() { published core "$CORE"; published root-broker "$BROKER"; published mail "$MAIL"; published sites-db "$DB"; }
old_tag() { printf '%s' "$3" >"$TMP/old/$(image_of "$1"):$2"; }
label() { cat "$TMP/local/$(image_of "$1")" 2>/dev/null; }
tags() { grep -o '^tag .*' "$TMP/calls" | tr '\n' ' ' | sed 's/ $//'; }
builds() { grep -o ' build .*' "$TMP/calls" | sed 's/ --build-arg [^ ]*//; s/^ build //' | tr '\n' ' ' | sed 's/ $//'; }
pull_calls() { grep -c ' pull ' "$TMP/calls"; }
pulls() { grep -o ' pull .*' "$TMP/calls" | sed -E 's/^ pull (--policy [a-z]+ |--[a-z-]+ )*//' | tr '\n' ' ' | sed 's/ $//'; }

check "the images hash differently" "yes" \
    "$([ -n "$CORE" ] && [ "$CORE" != "$BROKER" ] && [ "$MAIL" != "$CORE" ] && [ "$DB" != "$MAIL" ] && echo yes)"

host
touch "$SRC/docker-compose.yml-webserver"
check "every service with a build section, once per image, sorted by image" \
    "core image-core $SRC/dockerfiles Dockerfile-core core=$SRC/core|sites-db image-database $SRC/dockerfiles Dockerfile-database|mail image-mail $SRC/dockerfiles Dockerfile-exim|root-broker image-root-broker $SRC/dockerfiles Dockerfile-root-broker" \
    "$(engine_built_images docker compose | tr '\t' ' ' | paste -sd'|')"
rm "$SRC/docker-compose.yml-webserver"

host
all_local
touch "$TMP/unreadable"
out=$(prepare_engine_images)
check "a host holding every image, with the registry out of reach, neither pulls nor builds" "0||" "$?|$(pulls)|$(builds)"

host
all_local
all_published
FIRST_BOOT=1
out=$(prepare_engine_images)
check "a prepared image's first boot uses the images it holds: the registry is not asked, nothing is pulled or built" \
    "0|0||" "$?|$(grep -c '^registry-asked' "$TMP/calls")|$(pulls)|$(builds)"
FIRST_BOOT=0

host
all_local
all_published
out=$(prepare_engine_images)
check "published images from these sources are pulled even when the host has them, to take a rebuild" \
    "0|core sites-db mail root-broker|" "$?|$(pulls)|$(builds)"
check "  all in one compose call, which pulls them concurrently" "1" "$(pull_calls)"
check "  and an image pulled unchanged is not counted" "info:Engine images: nothing to rebuild" "$(grep '^info:Engine images' <<<"$out")"

host
all_published
touch "$TMP/slow"
SECONDS=0
out=$(prepare_engine_images)
check "the registry is asked about every image at once, not one after another (a second each here)" "0|yes" \
    "$?|$([ "$SECONDS" -lt 3 ] && echo yes || echo "no, ${SECONDS}s")"

host
all_local
local_image core 'a local build of the same tag'
published core "$CORE"
published mail 'another release'
local_image mail 'an older release'
out=$(prepare_engine_images)
check "only the images published from these sources are pulled, in that one call; one from other sources is built" \
    "0|1|core|mail|$CORE|$MAIL" "$?|$(pull_calls)|$(pulls)|$(builds)|$(label core)|$(label mail)"
check "  and both changed images are counted" "info:Engine images: 2 rebuilt or pulled" "$(grep '^info:Engine images' <<<"$out")"

host
all_published
local_image core 'a local build of the same tag'
local_image root-broker "$BROKER"; local_image mail "$MAIL"; local_image sites-db "$DB"
out=$(prepare_engine_images)
check "a local copy of the tag from other sources is pulled over, as the services only pull what is missing" \
    "0||$CORE" "$?|$(builds)|$(label core)"

host
all_local
published core 'a release'
published mail 'a release'
out=$(prepare_engine_images)
check "published images from other sources are not pulled over the host's, as on a develop host" "0||" "$?|$(pulls)|$(builds)"

host
out=$(prepare_engine_images)
check "a host with no image and nothing published: done" "0" "$?"
check "each image is looked for in the registry" "core sites-db mail root-broker" "$(pulls)"
check "and built" "core sites-db mail root-broker" "$(builds)"
check "each labelled with the hash of its sources" "$CORE $BROKER $MAIL $DB" "$(label core) $(label root-broker) $(label mail) $(label core-db)"
check "from the clone's compose file, with the host's .env" \
    "compose --project-directory $SRC -f $SRC/docker-compose.yml --env-file $PANELALPHA_DIR/shared-hosting/.env build --build-arg PANELALPHA_SOURCES=$BROKER root-broker" \
    "$(grep ' build ' "$TMP/calls" | tail -n1)"
check "the webserver include leaves the clone again" "no" "$([ -e "$SRC/docker-compose.yml-webserver" ] && echo yes || echo no)"

host
all_published
out=$(prepare_engine_images)
check "published images from these sources are pulled" "0|core sites-db mail root-broker" "$?|$(pulls)"
check "and nothing is built" "" "$(builds)"

host
published mail 'another release'
local_image mail 'an older release'
local_image core "$CORE"; local_image root-broker "$BROKER"; local_image sites-db "$DB"
out=$(prepare_engine_images)
check "an image published from other sources is not pulled, the host's older one is built over" "|mail|$MAIL" "$(pulls)|$(builds)|$(label mail)"

host
all_local
local_image mail ''
touch "$TMP/unreadable"
out=$(prepare_engine_images)
check "with the registry out of reach, an unlabelled image is looked for, then built" "mail|mail" "$(pulls)|$(builds)"

host
old_tag core v2.3.0-20261105 "$CORE"
old_tag root-broker v2.3.0-20261105 'an older release'
local_image mail "$MAIL"; local_image sites-db "$DB"
touch "$TMP/unreadable"
out=$(prepare_engine_images)
check "the previous release's image from the same sources is tagged, not built; one from other sources is not" \
    "tag image-core:v2.3.0-20261105 image-core|root-broker|$CORE" "$(tags)|$(builds)|$(label core)"

host
echo mail >"$TMP/unbuildable"
out=$(prepare_engine_images)
check "a failed build stops the update" "101" "$?"
check "and says which" "error:Could not build the mail image; the engine was not changed" "$(grep error <<<"$out")"
check "after trying the build twice" "2" "$(grep -c ' build .* mail$' "$TMP/calls")"
check "  with the images before it built, and none after it" "core sites-db mail mail" "$(builds)"

host
echo mail >"$TMP/flaky"
out=$(prepare_engine_images)
check "a build that fails once (a dropped download) is tried again and the update goes on" "0|$MAIL" "$?|$(label mail)"
check "and the retry is said" "warning:Building the mail image failed; trying once more" "$(grep warning <<<"$out")"

host
rm "$PANELALPHA_DIR/shared-hosting/.env"
echo 'COMPOSE_PROFILES=full' >"$SRC/.env.example"
out=$(prepare_engine_images)
check "a fresh install, with no .env yet, reads the release's .env.example it will start from" \
    "0|compose --project-directory $SRC -f $SRC/docker-compose.yml --env-file $SRC/.env.example build --build-arg PANELALPHA_SOURCES=$BROKER root-broker" \
    "$?|$(grep ' build ' "$TMP/calls" | tail -n1)"
rm "$SRC/.env.example"

host
all_published
rm "$PANELALPHA_DIR/shared-hosting/docker-compose.yml-webserver"
out=$(prepare_engine_images)
check "a host without its webserver file uses the default one" "0" "$?"

host
rm "$SRC/dockerfiles/Dockerfile-exim"
out=$(prepare_engine_images 2>/dev/null)
check "a release missing a Dockerfile stops the update" "101|error:Could not read the mail image's sources from the new release" "$?|$out"
check "  before any image is pulled or built" "0|" "$(pull_calls)|$(builds)"
release

host
all_local
mkdir -p "$SRC/scripts"
cp "$SCRIPT_DIR/refresh-webserver-image.sh" "$SRC/scripts/"
printf '%s\n' 'services:' '  sites-http:' '    image: ghcr.io/panelalpha/app-nginx:v2.4.0' '    labels:' '      - com.panelalpha.webserver=nginx-proxy' >"$SRC/docker-compose.yml-nginx-proxy"
printf '%s\n' 'services:' '  sites-http:' '    image: ghcr.io/panelalpha/app-nginx:v2.3.1' '    labels:' '      - com.panelalpha.webserver=nginx-proxy' >"$PANELALPHA_DIR/shared-hosting/docker-compose.yml-webserver"
out=$(prepare_engine_images)
check "the webserver image is prepared under the release's tag, not the one the host's copy still names" \
    "0|    image: ghcr.io/panelalpha/app-nginx:v2.4.0" "$?|$(grep '^    image:' "$TMP/webserver-read")"
check "and the host's copy is left for the update to refresh" "    image: ghcr.io/panelalpha/app-nginx:v2.3.1" \
    "$(grep '^    image:' "$PANELALPHA_DIR/shared-hosting/docker-compose.yml-webserver")"
release

variants() { local v; for v in apache nginx openlitespeed litespeed; do echo "variant $v" >"$SRC/docker-compose.yml-$v"; done; }
OLS=$(engine_image_sources "$SRC/dockerfiles" Dockerfile-openlitespeed)
NGINX=$(engine_image_sources "$SRC/dockerfiles" Dockerfile-nginx)

host
all_local
variants
printf '%s' 'an older release' >"$TMP/local/image-openlitespeed"
printf '%s' "$NGINX" >"$TMP/local/image-nginx"
touch "$TMP/unreadable"
out=$(prepare_engine_images)
check "a webserver image the host keeps but does not run is rebuilt from this release; a current one and a missing one are not" \
    "0|sites-http|$OLS|no|no" \
    "$?|$(builds)|$(cat "$TMP/local/image-openlitespeed")|$([ -e "$TMP/local/image-apache" ] && echo yes || echo no)|$([ -e "$TMP/local/image-litespeed" ] && echo yes || echo no)"
check "the active images are prepared once, not again per variant; the stale one is looked for in the registry first" \
    "sites-http" "$(pulls)"

host
all_local
variants
printf '%s' 'an older release' >"$TMP/local/image-openlitespeed"
printf '%s' "$OLS" >"$TMP/registry/image-openlitespeed"
echo sites-http >"$TMP/unbuildable"
out=$(prepare_engine_images)
check "a kept webserver image built from this release's sources and published is pulled" "0||$OLS" "$?|$(builds)|$(cat "$TMP/local/image-openlitespeed")"

host
all_local
variants
printf '%s' 'an older release' >"$TMP/local/image-openlitespeed"
touch "$TMP/unreadable"
echo sites-http >"$TMP/unbuildable"
out=$(prepare_engine_images)
check "a kept webserver image that fails to build only warns: the switch to it builds it" \
    "0|warning:Building the sites-http image failed; trying once more|warning:Could not rebuild the sites-http image image-openlitespeed; a switch to openlitespeed builds it" \
    "$?|$(grep warning <<<"$out" | paste -sd'|')"
release

host
all_local
touch "$TMP/unreadable"
out=$(prepare_engine_images)
check "an update with every image current says there was nothing to rebuild" "info:Engine images: nothing to rebuild" "$(grep '^info:Engine images' <<<"$out")"

host
all_local
local_image mail 'an older release'
touch "$TMP/unreadable"
out=$(prepare_engine_images)
check "and says how many it rebuilt" "info:Engine images: 1 rebuilt or pulled" "$(grep '^info:Engine images' <<<"$out")"

host
all_local
touch "$TMP/unreadable"
printf '%s\n' 'ghcr.io/panelalpha/engine-openlitespeed:v2.5.0-prev' 'ghcr.io/panelalpha/engine-nginx:v2.5.0-prev' \
    'ghcr.io/panelalpha/engine-nginx:v2.5.0' 'ghcr.io/other/app:v1-prev' >"$TMP/tags"
echo 'ghcr.io/panelalpha/engine-nginx:v2.5.0-prev' >"$TMP/running"
out=$(prepare_engine_images)
check "a leftover engine -prev tag no container runs is removed; one a container runs, another image's and a release tag are not" \
    "rmi ghcr.io/panelalpha/engine-openlitespeed:v2.5.0-prev" "$(grep '^rmi' "$TMP/calls")"
check "  and said" "1" "$(grep -c 'info:Removed the leftover image tag ghcr.io/panelalpha/engine-openlitespeed:v2.5.0-prev' <<<"$out")"

moved() { # <file under dockerfiles> -- whether each image's hash moves when the file changes, "<core> <broker>"
    local core broker
    echo '# changed' >>"$SRC/dockerfiles/$1"
    core=$(engine_image_sources "$SRC/dockerfiles" Dockerfile-core "core=$SRC/core")
    broker=$(engine_image_sources "$SRC/dockerfiles" Dockerfile-root-broker)
    release
    printf '%s %s' "$([ "$core" = "$CORE" ] && echo same || echo moved)" "$([ "$broker" = "$BROKER" ] && echo same || echo moved)"
}
check "the broker's code is mounted, so a change to it moves neither hash" "same same" "$(moved root-broker/rootbroker/server.py)"
check "nor does a change to the client core runs" "same same" "$(moved root-broker/rootbroker/client.py)"
check "nor to a broker program" "same same" "$(moved root-broker/pa-root-broker)"
check "a change to a Dockerfile moves its own image's hash" "moved same" "$(moved Dockerfile-core)"
mkdir -p "$SRC/dockerfiles/root-broker/rootbroker/actions/new"
echo 'x = 1' >"$SRC/dockerfiles/root-broker/rootbroker/actions/new/module.py"
check "a new broker module moves no hash either" "$CORE $BROKER" \
    "$(engine_image_sources "$SRC/dockerfiles" Dockerfile-core "core=$SRC/core") $(engine_image_sources "$SRC/dockerfiles" Dockerfile-root-broker)"
release

core_moved() { # <file under core/> -- whether core's hash moves when the file changes or appears
    local core
    put "$SRC/core/$1" 'changed'
    core=$(engine_image_sources "$SRC/dockerfiles" Dockerfile-core "core=$SRC/core")
    release
    [ "$core" = "$CORE" ] && echo same || echo moved
}
check "core's code is in its image, so a change to it moves core's hash" "moved" "$(core_moved app/Engine.php)"
check "and so does a new file" "moved" "$(core_moved routes/new.php)"
check "and a change to its packages" "moved" "$(core_moved composer.lock)"
check "a host's vendor/ is left out, as .dockerignore says" "same" "$(core_moved vendor/pkg/a.php)"
check "a top-level folder anchored with a slash" "same" "$(core_moved storage/app/file)"
check "a ** pattern, at any depth" "same" "$(core_moved app/deeper/still/trace.log)"
check "a folder's contents" "same" "$(core_moved bootstrap/cache/config.php)"
check "a file a ! pattern takes back counts" "moved" "$(core_moved bootstrap/cache/.keep)"
check "and what is below a folder it leaves out" "same" "$(core_moved bootstrap/cache/sub/file.php)"
check "a * stops at a slash: app/*.tmp leaves app/x.tmp out" "same" "$(core_moved app/x.tmp)"
check "  and a deeper one in" "moved" "$(core_moved app/sub/x.tmp)"
check "a .dockerignore that leaves itself out does not count" "same" \
    "$(echo '# a comment' >>"$SRC/core/.dockerignore"; engine_image_sources "$SRC/dockerfiles" Dockerfile-core "core=$SRC/core" | sed "s/^$CORE\$/same/"; release)"
check "the other images take nothing from core/" "$BROKER" \
    "$(put "$SRC/core/app/Engine.php" 'engine v2'; engine_image_sources "$SRC/dockerfiles" Dockerfile-root-broker "core=$SRC/core"; release)"
check "without the named context, core's hash is the Dockerfile's alone, as before it existed" \
    "$(cd "$SRC/dockerfiles" && sha256sum Dockerfile-core | sha256sum | cut -d' ' -f1)" "$(engine_image_sources "$SRC/dockerfiles" Dockerfile-core)"
check "the files hashed are those Dockerfile-core copies from core" "app/Engine.php bootstrap/cache/.keep composer.json composer.lock" \
    "$(engine_context_files "$SRC/core" $(cd "$SRC/dockerfiles" && engine_image_inputs Dockerfile-core core) | LC_ALL=C sort -u | tr '\n' ' ' | sed 's/ $//')"

host
all_local
put "$SRC/core/app/Engine.php" 'engine v2'
touch "$TMP/unreadable"
out=$(prepare_engine_images)
check "an update that changes core's code builds core's image, and only core's" "0|core|$(engine_image_sources "$SRC/dockerfiles" Dockerfile-core "core=$SRC/core")" \
    "$?|$(builds)|$(label core)"
release

check "core/.dockerignore leaves out a host's packages, storage, .env and a checkout's tools; the code stays" \
    "vendor/autoload.php storage/logs/laravel.log .env .env.backup composer.phar phpunit.xml bootstrap/cache/packages.php public/storage/x|app/Engine.php artisan bootstrap/app.php composer.json composer.lock routes/api.php" \
    "$(D="$TMP/core-ignore" && rm -rf "$D" && cp "$REPO_DIR/core/.dockerignore" "$D.ignore" && mkdir -p "$D" && cp "$D.ignore" "$D/.dockerignore" &&
        for f in vendor/autoload.php storage/logs/laravel.log .env .env.backup composer.phar phpunit.xml bootstrap/cache/packages.php public/storage/x \
            app/Engine.php artisan bootstrap/app.php composer.json composer.lock routes/api.php; do put "$D/$f" x; done &&
        kept=$(engine_context_files "$D" . | LC_ALL=C sort | tr '\n' ' ') &&
        out='' && for f in vendor/autoload.php storage/logs/laravel.log .env .env.backup composer.phar phpunit.xml bootstrap/cache/packages.php public/storage/x; do
            [[ " $kept" == *" $f "* ]] || out+="$f "; done &&
        printf '%s|%s' "${out% }" "$(for f in app/Engine.php artisan bootstrap/app.php composer.json composer.lock routes/api.php; do [[ " $kept" == *" $f "* ]] && printf '%s ' "$f"; done | sed 's/ $//')")"
check "core/.dockerignore uses only what engine_context_files reads: no [ ] classes or \\ escapes" "" \
    "$(grep -vE '^(#|$)' "$REPO_DIR/core/.dockerignore" | grep -E '[][\\]')"

check "and the build context leaves it out of the images too" "**/__pycache__ **/*.pyc" \
    "$(tr '\n' ' ' <"$REPO_DIR/dockerfiles/.dockerignore" | sed 's/ $//')"

for f in $(sed -n 's/^ *dockerfile: //p' "$REPO_DIR"/docker-compose.yml "$REPO_DIR"/docker-compose.yml-* | sort -u) ../templates/config/pure-ftpd/build/Dockerfile; do
    check "$f takes the hash as a build argument into the label read" 'LABEL panelalpha.sources.sha256=$PANELALPHA_SOURCES' \
        "$(grep -A1 '^ARG PANELALPHA_SOURCES=$' "$REPO_DIR/dockerfiles/$f" | sed -n 2p)"
done
DF="$REPO_DIR/dockerfiles/Dockerfile-core"
IMG="$REPO_DIR/docker-compose.yml-core-image"
DEV="$REPO_DIR/docker-compose.yml-core-source"
in_core() { sed -n '/^  core:$/,/^  [a-z]/p' "$REPO_DIR/docker-compose.yml"; }
stage_of() { awk -v re="$1" '/^FROM /{stage=$NF} $0 ~ re {print stage}' "$DF" | paste -sd' '; }
check "core's image and build are CORE_CODE's: docker-compose.yml's core extends the file it names, and names neither" \
    "docker-compose.yml-core-\${CORE_CODE:-image}|0" \
    "$(in_core | sed -n 's/^ *file: //p')|$(in_core | grep -cE '^    (image|build):|\./core:')"
check "the stages they build: engine-core from core's code, engine-core-dev from the runtime alone" \
    "php_nginx_prod ghcr.io/panelalpha/engine-core|php_nginx_dev ghcr.io/panelalpha/engine-core-dev" \
    "$(for f in "$IMG" "$DEV"; do printf '%s %s|' "$(sed -n 's/^ *target: //p' "$f")" "$(sed -n 's/^ *image: //p' "$f" | cut -d: -f1)"; done | sed 's/|$//')"
check "  both from Dockerfile-core in dockerfiles/, tagged with root-broker's release (a hotfix number aside)" \
    "./dockerfiles Dockerfile-core $(sed -n 's/^ *image: ghcr.io\/panelalpha\/engine-root-broker://p' "$REPO_DIR/docker-compose.yml" | cut -d. -f1-3)" \
    "$(for f in "$IMG" "$DEV"; do printf '%s %s %s\n' "$(sed -n 's/^ *context: //p' "$f")" "$(sed -n 's/^ *dockerfile: //p' "$f")" "$(sed -n 's/^ *image: .*://p' "$f" | cut -d. -f1-3)"; done | sort -u)"
check "only engine-core takes core/ as the named context its Dockerfile copies from" \
    "core: ./core||COPY --from=core composer.json composer.lock ./|COPY --from=core . .|core_app" \
    "$(sed -n '/^ *additional_contexts:$/{n;s/^ *//;p;}' "$IMG")|$(grep -c additional_contexts "$DEV" | sed 's/^0$//')|$(grep '^COPY --from=core ' "$DF" | paste -sd'|')|$(stage_of '^COPY --from=core ' | tr ' ' '\n' | sort -u)"
check "only engine-core-dev mounts ./core over the code" "0|1" \
    "$(grep -c '\./core:' "$IMG")|$(grep -c '^ *- \./core:/var/www/html$' "$DEV")"
check "both are labelled with their sources" "php_nginx_dev php_nginx_prod" "$(stage_of '^ARG PANELALPHA_SOURCES=$')"
check "engine-core is the Dockerfile's last stage, so a build naming no target gets it, not the dev one" "php_nginx_prod" \
    "$(awk '/^FROM /{stage=$NF} END{print stage}' "$DF")"
check "xdebug and composer are the dev image's, not engine-core's" "php_debug php_nginx_dev|php_nginx_dev core_app" \
    "$(stage_of 'php8\\.4-xdebug')|$(stage_of '/usr/bin/composer$')"
check "the Dockerfiles named are the ones the compose files build" "Dockerfile-core Dockerfile-root-broker" \
    "$(grep -hE '^ +dockerfile: Dockerfile-(core|root-broker)$' "$REPO_DIR/docker-compose.yml" "$IMG" "$DEV" | sed 's/.*: //' | sort -u | paste -sd' ')"
check "a host core runs from the tree on prepares its images as CORE_CODE=source, before its .env says so" \
    "source|source|" \
    "$(for from in 1 0; do (host; FROM_SOURCE=$from; [ "$from" = 1 ] || echo CORE_CODE=source >>"$PANELALPHA_DIR/shared-hosting/.env"
        unset CORE_CODE; prepare_engine_images >/dev/null 2>&1; printf '%s|' "${CORE_CODE:-}"); done)$(host; FROM_SOURCE=0; unset CORE_CODE
        prepare_engine_images >/dev/null 2>&1; printf '%s' "${CORE_CODE:-}")"
check "the update's up recreates a container whose image changed" "0" \
    "$(grep -c 'up -d.*--no-recreate' "$SCRIPT_DIR/installer.sh")"

host
all_local
out=$(prepare_engine_images)
check "a published image the stack runs but does not build is pulled in the same step, when the host lacks it" \
    "0|stock-pull x" "$?|$(grep '^stock-pull' "$TMP/calls")"
host
all_local
printf x >"$TMP/local/x"
out=$(prepare_engine_images)
check "  and left alone when the host has it, so an update changes nothing there" "0|" "$?|$(grep '^stock-pull' "$TMP/calls")"
host
all_local
touch "$TMP/slow-stock"
(prepare_engine_images >/dev/null 2>"$TMP/stall") &
stalled=$!
for _ in $(seq 40); do kill -0 "$stalled" 2>/dev/null || break; sleep 0.5; done
kill -0 "$stalled" 2>/dev/null && { pkill -P "$stalled"; kill "$stalled"; } 2>/dev/null
wait "$stalled" 2>/dev/null
rm -f "$TMP/slow-stock"
check "  and a slow one does not stall the images' own lookups (bash 5.3 loops in a bare wait while it runs)" "" \
    "$(head -c 200 "$TMP/stall" | grep -m1 'not a child')"
check "  the engine's own images are not among them" "sites-dns-plain	x" \
    "$(host; touch "$SRC/docker-compose.yml-webserver"; engine_stock_images docker compose; rm "$SRC/docker-compose.yml-webserver")"

check "an install prepares images first as an update does, so each carries its sources label" \
    "$(printf '%s\n' 'update_progress 30 "Preparing PanelAlpha engine images"' 'echo_info "Preparing PanelAlpha engine images"' 'prepare_engine_images' 'if [ "$ENGINE_OP" = update ]; then' '    pause_core_background' '    stop_core_tenant_network' '    pause_broker_rotation' '    enter_engine_maintenance' 'fi')" \
    "$(grep -B2 -A6 '^prepare_engine_images$' "$SCRIPT_DIR/installer.sh")"
check "before the copy" "prepare_engine_images unzip_panelalpha_engine" \
    "$(grep -oE '^ *(prepare_engine_images|unzip_panelalpha_engine)$' "$SCRIPT_DIR/installer.sh" | tr -d ' ' | tr '\n' ' ' | sed 's/ $//')"

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
