#!/bin/bash
# docker/Dockerfile reads its runtime base from ${BASE_IMAGE}, whose default is
# declared between the frontend stage and the runtime one. Docker scopes that
# declaration to the frontend stage, so the FROM that follows it resolves to an
# empty name and the build stops with "base name (${BASE_IMAGE}) should not be
# blank" — whatever build arguments are passed.
#
# This hook hoists every `ARG NAME=default` a `FROM` interpolates into the
# global scope: an ARG before the first FROM is the only place Docker reads a
# FROM variable from. The in-stage declaration is left alone (re-declaring is
# harmless), and a second run finds the names global already and changes
# nothing, so every redeploy works from whatever upstream ships.
#
# It also caps fastmcp at 3.x. pyproject.toml asks for `fastmcp>=3.4.11`, and 4.x
# renamed what the code imports (`from fastmcp.tools.tool import ToolResult`), so
# a build today produces an image whose MCP service dies at once and the app
# crash-loops: `ModuleNotFoundError: No module named 'fastmcp.tools.tool'`.
# Drop the cap once upstream pins its dependencies or supports 4.x.
set -e
cd ~/project

file=docker/Dockerfile
[ -f "$file" ] || exit 0

awk '
    { line[NR] = $0 }

    /^[ \t]*[Ff][Rr][Oo][Mm][ \t]/ && !first_from { first_from = NR }

    {
        text = $0

        # `ARG NAME=default`, wherever it is declared; the first declaration wins.
        if (match(text, /^[ \t]*ARG[ \t]+[A-Za-z_][A-Za-z0-9_]*=/)) {
            default = substr(text, RSTART + RLENGTH)
            name = substr(text, RSTART, RLENGTH)
            sub(/^[ \t]*ARG[ \t]+/, "", name)
            sub(/=$/, "", name)
            if (!(name in value)) { value[name] = default }
        }

        # Every ${NAME} a FROM line interpolates.
        if (text ~ /^[ \t]*[Ff][Rr][Oo][Mm][ \t]/) {
            while (match(text, /\$\{[A-Za-z_][A-Za-z0-9_]*\}/)) {
                used[substr(text, RSTART + 2, RLENGTH - 3)] = 1
                text = substr(text, RSTART + RLENGTH)
            }
        }
    }

    END {
        # A name the file already declares before the first FROM is global already.
        for (i = 1; i < first_from; i++) {
            if (match(line[i], /^[ \t]*ARG[ \t]+[A-Za-z_][A-Za-z0-9_]*/)) {
                name = substr(line[i], RSTART, RLENGTH)
                sub(/^[ \t]*ARG[ \t]+/, "", name)
                is_global[name] = 1
            }
        }

        count = 0
        for (name in used) {
            if ((name in is_global) || !(name in value) || value[name] == "") { continue }
            for (i = 1; i <= count && order[i] < name; i++) { }
            for (j = ++count; j > i; j--) { order[j] = order[j - 1] }
            order[i] = name
        }

        for (i = 1; i <= NR; i++) {
            if (i == first_from) {
                for (j = 1; j <= count; j++) { print "ARG " order[j] "=" value[order[j]] }
            }
            print line[i]
        }
        if (count > 0) {
            printf "panelalpha: docker/Dockerfile starts a FROM from %s, declared inside a stage; hoisted it into the global scope\n", order[1] > "/dev/stderr"
            for (j = 2; j <= count; j++) {
                printf "panelalpha: same for %s\n", order[j] > "/dev/stderr"
            }
        }
    }
' "$file" > "$file.panelalpha"

if cmp -s "$file" "$file.panelalpha"; then
    rm -f "$file.panelalpha"
else
    mv "$file.panelalpha" "$file"
fi

# `fastmcp>=3.4.11` resolves to 4.x, which moved fastmcp.tools.tool.ToolResult.
if grep -q '"fastmcp>=3.4.11"' pyproject.toml; then
    sed -i 's/"fastmcp>=3\.4\.11"/"fastmcp>=3.4.11,<4"/' pyproject.toml
    echo 'panelalpha: pyproject.toml pins fastmcp>=3.4.11 and 4.x dropped fastmcp.tools.tool.ToolResult, so the MCP service would not start; capped it at <4' >&2
fi
