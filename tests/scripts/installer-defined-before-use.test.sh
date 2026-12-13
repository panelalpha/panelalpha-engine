#!/bin/bash
#
# installer.sh runs top to bottom: a function exists only once bash has run its
# definition. A top-level command that reaches (directly or through other
# functions) a function defined further down fails with "command not found" --
# `bash -n` does not see it, and the other installer tests do not either, since
# they extract the functions they test.
#
# This test reads the script's top-level lines, follows every function they
# call through the function bodies, and fails for each function whose
# definition comes after the line that reaches it. `trap` lines are skipped:
# their command runs later, and die() checks each function with `declare -F`.
#
#   bash tests/scripts/installer-defined-before-use.test.sh

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../../scripts" && pwd)"

check_script() { # <script>
    python3 - "$1" <<'PY'
import re
import sys

lines = open(sys.argv[1], encoding="utf-8", errors="replace").read().split("\n")
definition = re.compile(r"^([A-Za-z_][A-Za-z0-9_]*)\s*\(\)\s*\{")
defined_at, bodies, top_level = {}, {}, []
i = 0
while i < len(lines):
    m = definition.match(lines[i])
    if not m:
        top_level.append((i + 1, lines[i]))
        i += 1
        continue
    name = m.group(1)
    defined_at.setdefault(name, i + 1)
    if lines[i].rstrip().endswith("}") and lines[i].count("{") == lines[i].count("}"):
        bodies[name] = [lines[i][m.end():]]
        i += 1
        continue
    j = i + 1
    while j < len(lines) and not lines[j].startswith("}"):
        j += 1
    bodies[name] = lines[i + 1:j]
    i = j + 1

word = re.compile(r"[A-Za-z_][A-Za-z0-9_]*")


def called(text):
    text = re.sub(r"(^|\s)#.*", "", text)
    return {w for w in word.findall(text) if w in defined_at}


calls = {name: set().union(set(), *(called(line) for line in body)) for name, body in bodies.items()}


def reached(names):
    seen, todo = set(), list(names)
    while todo:
        name = todo.pop()
        if name not in seen:
            seen.add(name)
            todo.extend(calls.get(name, ()))
    return seen


bad = 0
for line_no, text in top_level:
    if re.match(r"\s*trap\s", text):
        continue
    for name in sorted(reached(called(text))):
        if defined_at[name] > line_no:
            print(f"line {line_no} reaches {name}, defined at line {defined_at[name]}: {text.strip()[:100]}")
            bad += 1
sys.exit(1 if bad else 0)
PY
}

PASS=0
FAIL=0
for script in installer.sh updater.sh; do
    [ -f "$SCRIPT_DIR/$script" ] || continue
    if out=$(check_script "$SCRIPT_DIR/$script"); then
        printf '  ok    %s: every function is defined before a top-level line reaches it\n' "$script"
        PASS=$((PASS + 1))
    else
        printf '  FAIL  %s: functions reached before their definition\n%s\n' "$script" "$(sed 's/^/        /' <<<"$out")"
        FAIL=$((FAIL + 1))
    fi
done

# The check itself: a call ahead of the definition is caught, one after is not.
W="$(mktemp -d)"
trap 'rm -rf "$W"' EXIT
printf 'early() {\n    late_helper "$1"\n}\nearly x || true\nlate_helper() { :; }\n' >"$W/bad.sh"
printf 'late_helper() { :; }\nearly() {\n    late_helper "$1"\n}\nearly x\n' >"$W/good.sh"
if check_script "$W/bad.sh" >/dev/null; then
    printf '  FAIL  a top-level call that reaches a later definition is caught\n'
    FAIL=$((FAIL + 1))
else
    printf '  ok    a top-level call that reaches a later definition is caught\n'
    PASS=$((PASS + 1))
fi
if check_script "$W/good.sh" >/dev/null; then
    printf '  ok    a call after the definition passes\n'
    PASS=$((PASS + 1))
else
    printf '  FAIL  a call after the definition passes\n'
    FAIL=$((FAIL + 1))
fi

# And the case that broke: an address in --panel-url, through the installer's
# own top level up to resolve_edition_source, is no "command not found".
head -n "$(grep -n '^resolve_edition_source || {' "$SCRIPT_DIR/installer.sh" | cut -d: -f1)" "$SCRIPT_DIR/installer.sh" |
    grep -n '^is_ip_address() {' >/dev/null &&
    { printf '  ok    is_ip_address is defined before resolve_edition_source runs\n'; PASS=$((PASS + 1)); } ||
    { printf '  FAIL  is_ip_address is defined before resolve_edition_source runs\n'; FAIL=$((FAIL + 1)); }

echo
echo "$PASS passed, $FAIL failed"
[ "$FAIL" -eq 0 ]
