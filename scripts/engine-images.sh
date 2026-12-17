# shellcheck shell=bash
#
# An engine image built here counts only when it was built from the engine tree's sources: its
# panelalpha.sources.sha256 label holds the hash of its Dockerfile and the context files that Dockerfile copies, those
# of its named contexts included. The
# webserver images keep one tag per release and `pull_policy: missing` starts whatever copy the host has, so a changed
# image would otherwise never replace one built before. Sourced by webserver.sh, which defines compose(); installer.sh
# carries the same functions, as it runs before the tree is on the host.

# The build context paths a Dockerfile's COPY and ADD read, skipping COPY --from and here-documents, which are text in
# the Dockerfile itself. Given a named context, the paths its COPY --from=<name> lines read from that context instead.
engine_image_inputs() { # <dockerfile> [named context]
    awk -v from="${2:-}" '
        heredoc != "" { if ($0 == heredoc) heredoc = ""; next }
        /\\$/ { text = text substr($0, 1, length($0) - 1) " "; next }
        {
            $0 = text $0
            text = ""
            if (toupper($1) != "COPY" && toupper($1) != "ADD") next
            named = 0
            for (i = 2; i <= NF; i++) if ($i ~ /^--from=/) { if (from == "" || $i != "--from=" from) next; named = 1 }
            if (from != "" && !named) next
            for (i = 2; i < NF; i++) {
                if ($i ~ /^<</) { heredoc = $i; sub(/^<<-?/, "", heredoc); gsub(/["\047]/, "", heredoc); continue }
                if ($i !~ /^--/) print $i
            }
        }' "$1"
}

# The files the paths name in a build context, less what the context's .dockerignore leaves out, as the build reads it:
# the last pattern that matches a file or one of its folders decides, `*` and `?` stop at a `/`, `**` does not.
engine_context_files() { # <context dir> <path>...
    local dir="$1" path
    local -a paths=()
    shift
    for path in "$@"; do
        path=${path#/}
        paths+=("${path:-.}")
    done
    (
        set -o pipefail
        cd "$dir" && find "${paths[@]}" -type f -print | awk -v ignore=.dockerignore '
            function pattern(p, r, i, c, n, j) {
                r = ""
                n = length(p)
                for (i = 1; i <= n; i++) {
                    c = substr(p, i, 1)
                    if (c == "*" && substr(p, i + 1, 1) == "*") {
                        i++
                        if (substr(p, i + 1, 1) == "/") { i++; r = r "(.*/)?" } else r = r ".*"
                    } else if (c == "*") r = r "[^/]*"
                    else if (c == "?") r = r "[^/]"
                    else if (c == "[" && (j = index(substr(p, i + 1), "]")) > 0) { r = r substr(p, i, j + 1); i += j }
                    else if (c == "\\" && i < n) { i++; r = r "\\" substr(p, i, 1) }
                    else if (index(".+()|^${}[]\\", c)) r = r "\\" c
                    else r = r c
                }
                return "^" r "$"
            }
            function last(q, i, b) { b = 0; for (i = 1; i <= n; i++) if (q ~ re[i]) b = i; return b }
            BEGIN {
                n = 0
                while ((getline line < ignore) > 0) {
                    sub(/^[ \t]+/, "", line)
                    sub(/[ \t\r]+$/, "", line)
                    if (line == "" || line ~ /^#/) continue
                    neg = sub(/^![ \t]*/, "", line)
                    sub(/^(\.?\/)+/, "", line)
                    sub(/\/+$/, "", line)
                    if (line == "" || line == ".") continue
                    re[++n] = pattern(line)
                    negated[n] = neg
                }
            }
            {
                sub(/^(\.\/)+/, "")
                k = split($0, part, "/")
                folder = ""
                decided = 0
                for (j = 1; j < k; j++) {
                    parent = folder
                    folder = j == 1 ? part[1] : folder "/" part[j]
                    if (!(folder in by)) {
                        b = last(folder)
                        by[folder] = (j > 1 && by[parent] > b) ? by[parent] : b
                    }
                    decided = by[folder]
                }
                b = last($0)
                if (b > decided) decided = b
                if (decided == 0 || negated[decided]) print
            }'
    )
}

# Hash of an engine image's Dockerfile and context inputs, as its panelalpha.sources.sha256 label holds. A named context
# (<name>=<dir>, compose's additional_contexts) adds the files its COPY --from=<name> lines read from that directory.
engine_image_sources() { # <context> <dockerfile> [<name>=<dir>...]
    local context="$1" dockerfile="$2" named
    local -a inputs named_inputs
    shift 2
    mapfile -t inputs < <(cd "$context" && engine_image_inputs "$dockerfile")
    (
        set -o pipefail
        {
            (cd "$context" && find "$dockerfile" "${inputs[@]}" -name __pycache__ -prune -o -type f ! -name '*.pyc' -print |
                LC_ALL=C sort -u | xargs sha256sum) || exit 1
            for named in "$@"; do
                [ -d "${named#*=}" ] || continue
                mapfile -t named_inputs < <(cd "$context" && engine_image_inputs "$dockerfile" "${named%%=*}")
                [ "${#named_inputs[@]}" -gt 0 ] || continue
                printf -- '--from=%s\n' "${named%%=*}"
                engine_context_files "${named#*=}" "${named_inputs[@]}" | LC_ALL=C sort -u |
                    (cd "${named#*=}" && tr '\n' '\0' | xargs -0 -r sha256sum) || exit 1
            done
        } | sha256sum | cut -d' ' -f1
    )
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
    local -a field named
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
        '.services[$s] // empty | .image // "", .build.context // "", .build.dockerfile // "Dockerfile",
            (.build.additional_contexts // {} | to_entries | map("\(.key)=\(.value)") | join("\t"))'); then
        echo "The ${service} service's compose specification could not be read, so its image cannot be checked" >&2
        return 1
    fi
    mapfile -t field <<<"$spec"
    image=${field[0]:-} context=${field[1]:-} dockerfile=${field[2]:-Dockerfile}
    IFS=$'\t' read -r -a named <<<"${field[3]:-}"
    if [ -z "$image" ]; then
        echo "The compose configuration names no image for the ${service} service, so it cannot be checked" >&2
        return 1
    fi
    if [ -z "$context" ]; then
        docker image inspect "$image" >/dev/null 2>&1 && return 0
        compose pull --quiet "$service" >/dev/null 2>&1
        return
    fi
    sources=$(engine_image_sources "$context" "$dockerfile" "${named[@]}") || return 1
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
