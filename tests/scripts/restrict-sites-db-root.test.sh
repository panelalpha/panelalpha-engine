#!/bin/bash
#
# restrict-sites-db-root.sh against a stand-in docker: which statements reach
# the sites database for each state a host can be in, and that the installer
# runs it after the accounts have left core's network.
#
#   bash tests/scripts/restrict-sites-db-root.test.sh
#
# The MariaDB image creates `root'@'%'`, and every account container reaches
# sites-db on pash-tenants, so root must not sign in from there.

set -uo pipefail

ROOT="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../.." && pwd)"
SCRIPT="$ROOT/scripts/restrict-sites-db-root.sh"
# shellcheck source=./test-network.sh
. "$ROOT/tests/scripts/test-network.sh"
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

# docker: `compose ps` lists $W/running, `network inspect` answers $W/subnets, and `compose exec -T sites-db`
# answers a SELECT with $W/hosts and records anything else in $W/statements, with the argv in $W/argv.
mkdir -p "$W/bin"
cat >"$W/bin/docker" <<EOF
#!/bin/bash
case "\$*" in
    *' ps '*) cat "$W/running" ;;
    'network inspect '*) cat "$W/subnets" ;;
    *' exec -T sites-db cat /proc/1/comm') cat "$W/pid1" ;;
    *' exec -T sites-db '*)
        printf '%s\n' "\$*" >>"$W/argv"
        input=\$(cat)
        if grep -q '^SELECT' <<<"\$input"; then cat "$W/hosts"; else printf '%s' "\$input" >>"$W/statements"; fi ;;
    *) exit 1 ;;
esac
EOF
chmod +x "$W/bin/docker"
PATH="$W/bin:$PATH"

# Core's network and the netmask form a MariaDB host takes for it, as /16s of the test container networks.
MASK_16=$(tn_address $((0xFFFF0000)))
MASK_20=$(tn_address $((0xFFFFF000)))
CORE=$(tn_prefix "$(tn_host CONTAINER 0)" 16)
CORE_HOST="${CORE%/*}/${MASK_16}"
MOVED=$(tn_prefix "$(tn_host CONTAINER_2 0)" 16)
MOVED_HOST="${MOVED%/*}/${MASK_16}"
OLD_HOST="${TN_TENANT_NETWORK_CIDR%/*}/${MASK_16}"
WIDE=$(tn_prefix "$(tn_host PRIVATE_2 0)" 20)
WIDE_HOST="${WIDE%/*}/${MASK_20}"
NARROW=$(tn_net CONTAINER)
NARROW_HOST="${NARROW%/*}/${TN_MASK_24}"

run() { # <hosts, one per line> [subnets; an empty one is a network without any]
    printf '%s\n' "$1" >"$W/hosts"
    printf '%s\n' "${2-$CORE}" >"$W/subnets"
    : >"$W/statements"
    : >"$W/argv"
    bash "$SCRIPT" "$W/docker-compose.yml" 2>"$W/err"
    echo $? >"$W/status"
}
statements() { tr '\n' ' ' <"$W/statements" | sed 's/ $//'; }

echo sites-db >"$W/running"

echo docker-entrypoi >"$W/pid1"
SITES_DB_WAIT=0 run $'localhost\n%'
check "while the image's first start still runs its temporary server, nothing is sent" "" "$(statements)"
check "  and the run fails" 1 "$(cat "$W/status")"
check "  saying why" yes "$(grep -q 'did not let root in' "$W/err" && echo yes || echo no)"
echo mariadbd >"$W/pid1"

run $'localhost\n%'
check "a host from before this: root@% becomes root on core's network, password and grants as they are" \
    "RENAME USER 'root'@'%' TO 'root'@'${CORE_HOST}';" "$(statements)"
check "and that is a success" "0" "$(cat "$W/status")"
check "the password comes from the container's environment, never an argument" "0" \
    "$(grep -c 'not-a-real-one\|-p[^w]' "$W/argv")"
check "root@localhost, the broker's account inside sites-db, is never touched" "0" "$(grep -c localhost "$W/statements")"

run "localhost"$'\n'"$CORE_HOST"
check "already restricted: nothing is run" "" "$(statements)"

run "localhost"$'\n'"$CORE_HOST"$'\n%'
check "a root@% the image made anew beside it is dropped" "DROP USER IF EXISTS 'root'@'%';" "$(statements)"

run "localhost"$'\n'"$CORE_HOST" "$MOVED"
check "core's network got another subnet: root follows it" \
    "RENAME USER 'root'@'${CORE_HOST}' TO 'root'@'${MOVED_HOST}';" "$(statements)"

run $'localhost\n%\n'"$OLD_HOST" "$WIDE"
check "a /20 is written as its netmask, and an older network form is dropped" \
    "RENAME USER 'root'@'%' TO 'root'@'${WIDE_HOST}'; DROP USER IF EXISTS 'root'@'${OLD_HOST}';" \
    "$(statements)"

run $'localhost\n%' "fd00::/64 $NARROW"
check "an IPv6 subnet is skipped for the IPv4 one" "RENAME USER 'root'@'%' TO 'root'@'${NARROW_HOST}';" "$(statements)"

run $'localhost\n%' ""
check "no IPv4 subnet: nothing is run" "" "$(statements)"
check "and the installer is told" "1" "$(cat "$W/status")"
check "  why, by name" "1" "$(grep -c 'no IPv4 subnet on pash-default-network' "$W/err")"

run $'localhost\n%' "fd00::/64"
check "only an IPv6 subnet: nothing is run" "" "$(statements)"
check "and the installer is told" "1" "$(cat "$W/status")"

run $'localhost'
check "no remote root at all: nothing is invented" "" "$(statements)"
check "and the installer is told" "1" "$(cat "$W/status")"

: >"$W/running"
run $'localhost\n%'
check "sites-db not running (no hosting profile): nothing is run" "" "$(statements)"
check "and it is not an error" "0" "$(cat "$W/status")"

# The installer runs it on every install and update, once the accounts have left core's network.
install=$(sed -n '/^install_panelalpha_engine() {/,/^}$/p' "$ROOT/scripts/installer.sh")
check "install_panelalpha_engine restricts root after the accounts moved to pash-tenants" \
    "move_projects_off_core_network restrict-sites-db-root.sh" \
    "$(grep -oE 'move_projects_off_core_network|restrict-sites-db-root\.sh' <<<"$install" | tr '\n' ' ' | sed 's/ $//')"
check "  on a fresh install too, which moves and refreshes no project, having none" "1|1|1" \
    "$(grep -c '^    bash /opt/panelalpha/shared-hosting/scripts/restrict-sites-db-root.sh' <<<"$install")|$(grep -B3 '^        move_projects_off_core_network$' <<<"$install" | grep -c '^    if \[ "\$ENGINE_OP" = update \]; then$')|$(grep -c '^    \[ "\$ENGINE_OP" != update \] || refresh_project_configuration$' <<<"$install")"

# The move can touch a project's container, and a restart must not repeat its install commands by then.
check "an update stops restarts from repeating installs before it moves the projects" \
    "keep_installs_from_repeating move_projects_off_core_network" \
    "$(grep -oE '^        (keep_installs_from_repeating|move_projects_off_core_network)$' <<<"$install" | xargs)"

echo
echo "restrict-sites-db-root: ${PASS} passed, ${FAIL} failed"
[ "$FAIL" -eq 0 ]
