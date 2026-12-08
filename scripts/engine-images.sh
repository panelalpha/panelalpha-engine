# shellcheck shell=bash
#
# An engine image built here counts only when it was built from the engine tree's sources: its
# panelalpha.sources.sha256 label holds the hash of its Dockerfile and the context files that Dockerfile copies. The
# webserver images keep one tag per release (v2.5.0), and `pull_policy: missing` starts whatever copy the host has,
# so without this a fix inside an image (OpenLiteSpeed's lswsctrl wrapper) never reached a host that had built the
# image before. Sourced by webserver.sh, which defines compose(); installer.sh carries the same functions, as it runs
# before the tree is on the host.

# The build context paths a Dockerfile's COPY and ADD read, skipping COPY --from and here-documents, which are text in
# the Dockerfile itself.
engine_image_inputs() { # <dockerfile>
    awk '
        heredoc != "" { if ($0 == heredoc) heredoc = ""; next }
        /\\$/ { text = text substr($0, 1, length($0) - 1) " "; next }
        {
            $0 = text $0
            text = ""
            if (toupper($1) != "COPY" && toupper($1) != "ADD") next
            for (i = 2; i <= NF; i++) if ($i ~ /^--from=/) next
            for (i = 2; i < NF; i++) {
                if ($i ~ /^<</) { heredoc = $i; sub(/^<<-?/, "", heredoc); gsub(/["\047]/, "", heredoc); continue }
                if ($i !~ /^--/) print $i
            }
        }' "$1"
}

# Hash of an engine image's Dockerfile and context inputs, as its panelalpha.sources.sha256 label holds.
engine_image_sources() { # <context> <dockerfile>
    local -a inputs
    mapfile -t inputs < <(cd "$1" && engine_image_inputs "$2")
    (cd "$1" && set -o pipefail && find "$2" "${inputs[@]}" -name __pycache__ -prune -o -type f ! -name '*.pyc' -print |
        LC_ALL=C sort -u | xargs sha256sum | sha256sum | cut -d' ' -f1)
}

engine_image_built_from() { # <image> <sources hash>
    [ "$(docker image inspect --format '{{ index .Config.Labels "panelalpha.sources.sha256" }}' "$1" 2>/dev/null)" = "$2" ]
}

# The published image's source hash; empty when it is not published, carries none, or the registry cannot be asked.
engine_published_sources() { # <image>
    timeout 30 docker buildx imagetools inspect --format '{{ index .Image.Config.Labels "panelalpha.sources.sha256" }}' "$1" 2>/dev/null
}

# Another tag of the image's repository on the host built from these sources, e.g. the previous release's, tagged as it.
engine_retag_built_from() { # <image> <sources hash>
    local other
    [ -n "$2" ] || return 1
    other=$(docker images --filter "label=panelalpha.sources.sha256=$2" --format '{{.Repository}}:{{.Tag}}' "${1%:*}" 2>/dev/null |
        grep -vx -- "$1" | head -n1)
    [ -n "$other" ] && docker tag "$other" "$1"
}

# A compose service's image, made current before the service starts. One the tree builds: the host's copy when it was
# built from these sources, else the published image when that was, else built here with the hash as its label. One
# the tree does not build: the host's copy, else pulled. compose() is the caller's.
#
# The service's spec is read before anything starts and a spec that cannot be read stops the caller. An unreadable one
# would look like a service without an image and skip the freshness check at every call site: in a root broker
# without jq, a webserver switch would log "jq: command not found" and still answer success.
ensure_service_image() { # <service>
    local service="$1" image context dockerfile sources config spec
    local -a field
    if ! command -v jq >/dev/null 2>&1; then
        echo "jq is not installed, so the ${service} service's image cannot be checked" >&2
        return 1
    fi
    if ! config=$(compose config --format json 2>/dev/null); then
        echo "The compose configuration could not be read, so the ${service} service's image cannot be checked" >&2
        return 1
    fi
    # One value per line: read with a tab separator would merge an empty context into the next field.
    if ! spec=$(printf '%s\n' "$config" | jq -r --arg s "$service" \
        '.services[$s] // empty | .image // "", .build.context // "", .build.dockerfile // "Dockerfile"'); then
        echo "The ${service} service's compose specification could not be read, so its image cannot be checked" >&2
        return 1
    fi
    mapfile -t field <<<"$spec"
    image=${field[0]:-} context=${field[1]:-} dockerfile=${field[2]:-Dockerfile}
    if [ -z "$image" ]; then
        echo "The compose configuration names no image for the ${service} service, so it cannot be checked" >&2
        return 1
    fi
    if [ -z "$context" ]; then
        docker image inspect "$image" >/dev/null 2>&1 && return 0
        compose pull --quiet "$service" >/dev/null 2>&1
        return
    fi
    sources=$(engine_image_sources "$context" "$dockerfile") || return 1
    engine_image_built_from "$image" "$sources" && return 0
    if [ "$(engine_published_sources "$image")" = "$sources" ]; then
        compose pull --policy always --quiet --ignore-pull-failures "$service" >/dev/null 2>&1 || true
        engine_image_built_from "$image" "$sources" && return 0
    fi
    engine_retag_built_from "$image" "$sources" && return 0
    if docker image inspect "$image" >/dev/null 2>&1; then
        echo "The ${service} image ${image} was built from other sources; building it from this engine"
    fi
    compose build --build-arg "PANELALPHA_SOURCES=${sources}" "$service"
}
