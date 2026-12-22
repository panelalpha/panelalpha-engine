#!/bin/bash
# Checks when bootstrap-from-source.sh reinstalls Composer dependencies: the
# upload never carries core/vendor, so a changed composer.lock must trigger an
# install on a host that already has one.
set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../scripts" && pwd)"
. "$(dirname "${BASH_SOURCE[0]}")/test-network.sh"
WORK_DIR="$(mktemp -d)"
trap 'rm -rf "$WORK_DIR"' EXIT

eval "$(sed -n '/^COMPOSER_LOCK_STAMP=/p; /^composer_needed() {/,/^}/p; /^core_artisan() {/p; /^existing_tokens() {/,/^}/p; /^served_cert_note() {/,/^}/p; /^dns_port_holder() {/,/^}/p; /^report_dns_port_holder() {/,/^}/p' "$SCRIPT_DIR/bootstrap-from-source.sh")"
cd "$WORK_DIR" && mkdir -p core

failures=0
expect() { # expect <label> <yes|no>
    local got=no
    composer_needed && got=yes
    if [ "$got" = "$2" ]; then
        echo "PASS: $1"
    else
        echo "FAIL: $1 -- expected $2, got $got"
        failures=$((failures + 1))
    fi
}

FORCE_COMPOSER=0
echo '{"content-hash": "a"}' >core/composer.lock
expect "no vendor/ installs" yes

mkdir core/vendor
sha256sum core/composer.lock | cut -d' ' -f1 >core/vendor/.pa-composer-lock
expect "vendor/ built from this lock is kept" no

echo '{"content-hash": "b"}' >core/composer.lock
expect "a changed composer.lock installs" yes

rm core/vendor/.pa-composer-lock
expect "vendor/ from before the stamp existed installs" yes

sha256sum core/composer.lock | cut -d' ' -f1 >core/vendor/.pa-composer-lock
FORCE_COMPOSER=1
expect "--composer always installs" yes

# The closing message counts tokens through `api:token:list`; a redeploy keeps them.
FAKE_LIST=''
FAKE_LIST_EXIT=0
docker() { printf '%s' "$FAKE_LIST"; return "$FAKE_LIST_EXIT"; }
expect_tokens() { # expect_tokens <label> <count|fail>
    local got
    got=$(existing_tokens) || got=fail
    if [ "$got" = "$2" ]; then
        echo "PASS: $1"
    else
        echo "FAIL: $1 -- expected $2, got $got"
        failures=$((failures + 1))
    fi
}

FAKE_LIST=$'+----+------+-----------+---------+\r\n| ID | Name | Last Used | Created |\r\n+----+------+-----------+---------+\r\n+----+------+-----------+---------+\r\n'
expect_tokens "an empty token list is 0" 0

FAKE_LIST=$'+----+-------------+-----------+---------------------+\r\n| ID | Name        | Last Used | Created             |\r\n+----+-------------+-----------+---------------------+\r\n| 1  | retest-1003 |           | 2026-10-03 10:00:00 |\r\n| 12 | default     |           | 2026-10-05 09:00:00 |\r\n+----+-------------+-----------+---------------------+\r\n'
expect_tokens "two tokens are counted" 2

FAKE_LIST_EXIT=1
expect_tokens "an unreadable list is not 'no tokens'" fail

# The closing note follows the certificate served, not the one requested.
PUB9=$(tn_host PUBLIC 9)
expect_note() { # expect_note <label> <cert> <first line>
    local got
    got=$(served_cert_note "$2" "$PUB9" | head -n 1)
    if [ "$got" = "$3" ]; then
        echo "PASS: $1"
    else
        echo "FAIL: $1 -- expected '$3', got '$got'"
        failures=$((failures + 1))
    fi
}
quiet() { "$@" >/dev/null 2>&1; }
quiet openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj /CN=ca -keyout ca.key -out ca.pem
quiet openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj "/CN=$PUB9" \
    -addext "subjectAltName=IP:$PUB9" -keyout self.key -out self.pem
for san in "IP:$PUB9" DNS:panel.example.com; do
    quiet openssl req -new -newkey rsa:2048 -nodes -subj /CN=leaf -keyout leaf.key -out leaf.csr
    quiet openssl x509 -req -in leaf.csr -CA ca.pem -CAkey ca.key -CAcreateserial -days 1 \
        -extfile <(echo "subjectAltName=$san") -out "${san%%:*}.pem"
done
export SSL_CERT_FILE="$WORK_DIR/ca.pem"
expect_note "a self-signed certificate needs --cacert" self.pem "The certificate is self-signed; clients need it explicitly:"
expect_note "a trusted one for the address needs nothing" IP.pem "The certificate is publicly trusted for $PUB9; clients need nothing extra."
expect_note "a trusted one for a name says so" DNS.pem "The certificate is publicly trusted, but not for $PUB9; connect by the name it is issued for."
unset SSL_CERT_FILE

# The DNS port check runs under set -e at the top level: a holder that is gone
# by the time ss looks again must not end the bootstrap.
step() { echo "step: $1"; }
warn() { echo "warn: $1"; }
SS_CALLS="$WORK_DIR/ss-calls"
ss() { # each call prints the next |-separated entry of FAKE_SS, one line per listener
    local n
    n=$(($(cat "$SS_CALLS" 2>/dev/null || echo 0) + 1))
    echo "$n" >"$SS_CALLS"
    printf '%s\n' "${FAKE_SS[n - 1]:-}" | tr '|' '\n' | sed '/^$/d'
}
expect_holder() { # expect_holder <label> <expected output, lines joined by />
    local got
    rm -f "$SS_CALLS"
    got=$(set -e; report_dns_port_holder; echo survived)
    got=$(printf '%s\n' "$got" | tr '\n' '/')
    if [ "$got" = "$2" ]; then
        echo "PASS: $1"
    else
        echo "FAIL: $1 -- expected '$2', got '$got'"
        failures=$((failures + 1))
    fi
}
DOCKER_LINE="UNCONN 0 0 $TN_ENGINE_DNS_PROXY:53 $TN_ANY:* users:((\"docker-proxy\",pid=10,fd=4))"
OTHER_LINE="UNCONN 0 0 $TN_ENGINE_DNS_PROXY:53 $TN_ANY:* users:((\"dnsmasq\",pid=11,fd=4))"
WARNING="warn: Something still holds $TN_ENGINE_DNS_PROXY:53 — dns-proxy may fail to start: $OTHER_LINE"
FAKE_SS=('')
expect_holder "a free port says nothing" "survived/"
FAKE_SS=("UNCONN 0 0 $TN_LOOPBACK:53 $TN_ANY:*|$DOCKER_LINE" "$DOCKER_LINE")
expect_holder "a dns-proxy holder is fine" "step: $TN_ENGINE_DNS_PROXY:53 is held by a running dns-proxy container — fine/survived/"
FAKE_SS=("$OTHER_LINE" "$OTHER_LINE")
expect_holder "another holder is warned about" "$WARNING/survived/"
FAKE_SS=("$OTHER_LINE" '')
expect_holder "a holder gone between two looks does not end the bootstrap" "$WARNING/survived/"
unset -f ss step warn

# The upload keeps core/bootstrap/cache, so what an earlier tree cached must be cleared.
eval "$(sed -n '/^clear_cached_bootstrap_files() {/,/^}/p' "$SCRIPT_DIR/bootstrap-from-source.sh")"
step() { echo "step: $1"; }
DOCKER_CALLS="$WORK_DIR/docker-calls"
docker() { printf '%s\n' "$*" >>"$DOCKER_CALLS"; }
expect_clear() { # expect_clear <label> <expected call>
    local got
    : >"$DOCKER_CALLS"
    clear_cached_bootstrap_files >/dev/null
    got=$(tail -n 1 "$DOCKER_CALLS" 2>/dev/null)
    if [ "$got" = "$2" ]; then
        echo "PASS: $1"
    else
        echo "FAIL: $1 -- expected '$2', got '$got'"
        failures=$((failures + 1))
    fi
}
expect_clear "a source deploy clears the cached bootstrap files" 'compose exec -T core php artisan optimize:clear --except=cache'

# Core answers first, and the clear lands before anything acts on the new tree.
expect_order() { # expect_order <label> <file> <regex 1> <regex 2> <regex 3>
    local last=0 n pattern
    for pattern in "$3" "$4" "$5"; do
        n=$(grep -nE "$pattern" "$2" | head -1 | cut -d: -f1)
        if [ -z "$n" ] || [ "$n" -le "$last" ]; then
            echo "FAIL: $1 -- '$pattern' is missing or out of order"
            failures=$((failures + 1))
            return
        fi
        last=$n
    done
    echo "PASS: $1"
}
expect_order "the bootstrap clears them once core is up, before the migrations" \
    "$SCRIPT_DIR/bootstrap-from-source.sh" '^wait_for_database$' '^clear_cached_bootstrap_files$' '^update_core_state$'
expect_order "installer.sh clears them before the migrations that follow 'up'" \
    "$SCRIPT_DIR/installer.sh" 'artisan optimize:clear' 'artisan migrate --force' '^ +move_projects_off_core_network$'

# Stored NAT maps go after the migrations and before an --enable-nat rebuild.
expect_order "installer.sh prunes the NAT maps (refresh_project_configuration) after the migrations, before a NAT rebuild" \
    "$SCRIPT_DIR/installer.sh" 'artisan migrate --force' '\|\| refresh_project_configuration$' 'artisan system:nat:build'
expect_order "the bootstrap prunes the NAT maps after the migrations" \
    "$SCRIPT_DIR/bootstrap-from-source.sh" 'core_artisan migrate --force' 'core_artisan system:exim:rebuild' 'core_artisan system:nat:prune'

# Seeding keeps what the host has without cp -n, which coreutils deprecates with a warning.
expect_check() { # expect_check <label> <command...>
    if "${@:2}"; then
        echo "PASS: $1"
    else
        echo "FAIL: $1"
        failures=$((failures + 1))
    fi
}
expect_check "refresh_project_configuration prunes the NAT maps" \
    grep -q 'artisan system:nat:prune || true$' <(sed -n '/^refresh_project_configuration() {/,/^}$/p' "$SCRIPT_DIR/installer.sh")
expect_check "the bootstrap copies nothing with cp -n" \
    bash -c "! grep -nE '^[^#]*\bcp -[A-Za-z]*n\b' '$SCRIPT_DIR/bootstrap-from-source.sh'"
eval "$(sed -n '/^copy_missing() {/,/^}/p' "$SCRIPT_DIR/bootstrap-from-source.sh")"
mkdir -p seed/tree/sub kept/tree
echo template >seed/file
echo template >seed/tree/a
echo template >seed/tree/sub/b
echo host >kept/file
echo host >kept/tree/a
copy_errors=$( { copy_missing seed/file kept/file; copy_missing seed/file kept/new; copy_missing seed/tree kept/tree; } 2>&1)
expect_check "copy_missing says nothing" [ -z "$copy_errors" ]
expect_check "copy_missing keeps a file the host has" grep -qx host kept/file
expect_check "copy_missing copies a file the host lacks" grep -qx template kept/new
expect_check "copy_missing keeps a tree's file the host has" grep -qx host kept/tree/a
expect_check "copy_missing copies what a tree lacks" grep -qx template kept/tree/sub/b

# core runs this tree's core/ (CORE_CODE=source), mounted over its image's copy; an operator's own choice is kept, and
# a core that runs its image gets no core/vendor installed.
eval "$(sed -n '/^append_env_line() {/,/^}/p; /^set_core_code() {/,/^}/p; /^core_runs_from_tree() {/p' "$SCRIPT_DIR/bootstrap-from-source.sh")"
printf 'COMPOSE_PROFILES=full' >.env
set_core_code
expect_check "a tree without CORE_CODE runs core from the tree" grep -qx CORE_CODE=source .env
expect_check "  on a line of its own" grep -qx COMPOSE_PROFILES=full .env
expect_check "  which core_runs_from_tree reads" core_runs_from_tree
set_core_code
expect_check "  once" test "$(grep -c '^CORE_CODE=' .env)" = 1
printf 'CORE_CODE=image\n' >.env
set_core_code
expect_check "an operator's CORE_CODE=image is kept" test "$(cat .env)" = CORE_CODE=image
expect_check "  and core runs its image" test "$(core_runs_from_tree && echo tree || echo image)" = image
printf '#CORE_CODE=image\n' >.env
set_core_code
expect_check "a commented example is not a choice" grep -qx CORE_CODE=source .env
expect_check "docker-compose.yml's core reads CORE_CODE" \
    grep -qF 'file: docker-compose.yml-core-${CORE_CODE:-image}' "$SCRIPT_DIR/../docker-compose.yml"

# The upload skips users/, .env and docker-compose.override.yml, so the bootstrap leaves them as installer.sh does: a
# group-writable users/ made the broker refuse every account deploy. Checked by the broker's own code, with this user
# standing in for root and the engine; chown is asked about instead of run, as no one but root may.
HOST="$WORK_DIR/host/shared-hosting"
(
    umask 002
    mkdir -p "$HOST/users/alice" "$WORK_DIR/bin"
    for f in docker-compose.yml docker-compose.override.yml .env users/alice/docker-compose.yml; do
        echo 'services: {}' >"$HOST/$f"
    done
)
# The engine directory and docker-compose.yml as the upload leaves them (--chown=root:root --chmod=go-w).
chmod 0755 "$HOST" && chmod 0644 "$HOST/docker-compose.yml"
chmod 0775 "$HOST/users" "$HOST/users/alice"
# shellcheck disable=SC2016 # the stub's own $1 and $@
printf '#!/bin/bash\n[ "$1" = root:root ] && shift && printf "%%s\\n" "$@" >>"%s/chowned"\n' "$WORK_DIR" >"$WORK_DIR/bin/chown"
chmod +x "$WORK_DIR/bin/chown"
touch "$WORK_DIR/chowned"
broker_checks() {
    PYTHONPATH="$SCRIPT_DIR/../dockerfiles/root-broker" python3 - "$HOST" <<'PY'
import os
import sys

from rootbroker import composefiles, paths
from rootbroker.actions import Policy
from rootbroker.refused import Refused

engine = sys.argv[1]
me = {os.getuid()}
policy = Policy({'engine': engine}, owners=me, script_owners=me, engine_owners=me, host_root='')
try:
    directory = composefiles.walk(engine, ['users', 'alice'], policy.owners)
    os.close(composefiles.owned_file(composefiles.open_file(directory, 'users/alice/docker-compose.yml'),
                                     'users/alice/docker-compose.yml', policy.owners))
    os.close(directory)
    directory = os.open(engine, paths.DIRECTORY)
    composefiles.check_engine_start(directory, engine, policy)
    os.close(directory)
    print('ok')
except Refused as e:
    print(f'refused: {e}')
PY
}
expect_check "before the bootstrap the broker refuses the group-writable users directory" \
    grep -qF "refused: '$HOST/users' could have been written by someone other than root and the engine" <(broker_checks)
# shellcheck disable=SC2034,SC2317 # step, warn and ENGINE_DIR are read by the extracted function
(
    eval "$(sed -n '/^hand_host_files_to_root() {/,/^}/p' "$SCRIPT_DIR/bootstrap-from-source.sh")"
    step() { :; }
    warn() { echo "warning: $1" >>"$WORK_DIR/host-warnings"; }
    ENGINE_DIR="$HOST"
    PATH="$WORK_DIR/bin:$PATH"
    cd "$SCRIPT_DIR/.." && hand_host_files_to_root
)
expect_check "after it the broker takes the account compose file and the engine's start" test "$(broker_checks)" = ok
expect_check "  with nothing warned about" test ! -e "$WORK_DIR/host-warnings"
for f in users users/alice users/alice/docker-compose.yml .env docker-compose.override.yml; do
    expect_check "  $f is not group-writable" test "$(($(stat -c '0%a' "$HOST/$f") & 022))" = 0
done
expect_check "  .env and the override are handed to root" \
    test "$(grep -cxE "$HOST/(\.env|docker-compose\.override\.yml)" "$WORK_DIR/chowned")" = 2
if [ "$(id -u)" -eq 0 ]; then
    expect_check "  users/, already root's, is not handed over" test "$(grep -cxF "$HOST/users" "$WORK_DIR/chowned")" = 0
else
    expect_check "  users/, at this user's uid as a workstation upload leaves it, is handed to root" \
        grep -qxF "$HOST/users" "$WORK_DIR/chowned"
fi
expect_check "  the account directories below it keep their owner" test "$(grep -c "/users/" "$WORK_DIR/chowned")" = 0
expect_check "the bootstrap does it before the stack starts" test "$(sed -n '/^parse_args "\$@"$/,$p' \
    "$SCRIPT_DIR/bootstrap-from-source.sh" | grep -oxE 'hand_host_files_to_root|start_stack' | tr '\n' ' ')" = \
    "hand_host_files_to_root start_stack "

[ "$failures" -eq 0 ] && echo "All passed." || echo "${failures} failed."
exit "$failures"
