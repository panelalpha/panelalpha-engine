#!/bin/bash
#
# The sftp container's login sync (templates/config/sftp/sync-logins.sh) leaves no group behind that none of its logins
# has any more, and no group named after a deleted login. It runs against an /etc of the test's own, with
# the account commands replaced by stubs that record their arguments.
#
#   bash tests/scripts/sftp-sync-logins.test.sh
#
# Needs bash, coreutils and awk; no root, no docker.

set -uo pipefail

ROOT="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../.." && pwd)"
SCRIPT="$ROOT/templates/config/sftp/sync-logins.sh"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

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

mkdir -p "$TMP/bin" "$TMP/etc/sftp" "$TMP/etc/ssh"
for cmd in groupadd useradd usermod userdel groupdel groupmod; do
    printf '#!/bin/bash\necho "%s $*" >>"%s/calls"\n' "$cmd" "$TMP" >"$TMP/bin/$cmd"
done
printf '#!/bin/bash\ncat >>"%s/chpasswd"\n' "$TMP" >"$TMP/bin/chpasswd"
printf '#!/bin/bash\nexit 0\n' >"$TMP/bin/id"
printf '#!/bin/bash\nexit 0\n' >"$TMP/bin/getent"
printf '#!/bin/bash\nexit 1\n' >"$TMP/bin/pidof"
chmod +x "$TMP/bin/"*

# alice keeps one login of two; bob has none left; the image's own groups stay.
echo 'alice_b:$6$hash:1042:1042:/home/alice:' >"$TMP/etc/sftp/logins.conf"
cat >"$TMP/etc/passwd" <<'PASSWD'
root:x:0:0:root:/root:/bin/bash
alice_b:x:1042:1042::/home/alice:/usr/sbin/nologin
nobody:x:65534:65534:nobody:/nonexistent:/usr/sbin/nologin
PASSWD
cat >"$TMP/etc/group" <<'GROUP'
root:x:0:
users:x:100:
alice_a:x:1042:
bob_x:x:1050:
nogroup:x:65534:
GROUP
: >"$TMP/etc/ssh/sshd_config"
: >"$TMP/calls"

PATH="$TMP/bin:$PATH" SFTP_SYNC_ETC="$TMP/etc" bash "$SCRIPT" >"$TMP/out" 2>&1
code=$?

check "the sync succeeds" "0" "$code"
check "a group none of the logins has any more is deleted" "1" "$(grep -cx 'groupdel bob_x' "$TMP/calls")"
check "a group named after a deleted login takes the name of a login that has it" "1" \
    "$(grep -cx 'groupmod -n alice_b alice_a' "$TMP/calls")"
check "the image's own groups and the login's user stay" "0" \
    "$(grep -cE '^(groupdel|groupmod)( -n [^ ]+)? (root|users|nogroup)$|^userdel' "$TMP/calls")"

# A project whose file logins are off: its lines stay, with the hash behind `!` and no key, so the accounts are kept
# and locked, and come back as they were once the lines are whole again.
echo 'carol_a:!$6$carolhash:1060:1060:/home/carol:' >"$TMP/etc/sftp/logins.conf"
echo 'carol_k:!:1060:1060:/home/carol:' >>"$TMP/etc/sftp/logins.conf"
cat >"$TMP/etc/passwd" <<'PASSWD'
root:x:0:0:root:/root:/bin/bash
carol_a:x:1060:1060::/home/carol:/usr/sbin/nologin
carol_k:x:1060:1060::/home/carol:/usr/sbin/nologin
PASSWD
: >"$TMP/calls"
: >"$TMP/chpasswd"

PATH="$TMP/bin:$PATH" SFTP_SYNC_ETC="$TMP/etc" bash "$SCRIPT" >"$TMP/out" 2>&1
code=$?

check "the sync of locked logins succeeds" "0" "$code"
check "a locked login keeps its account" "0" "$(grep -c '^userdel' "$TMP/calls")"
check "a locked password login gets its hash locked" "carol_a:!\$6\$carolhash" "$(grep '^carol_a:' "$TMP/chpasswd")"
check "a locked key login gets a locked password" "carol_k:!" "$(grep '^carol_k:' "$TMP/chpasswd")"
check "a locked login has no key" "0" "$(grep -c 'Match User carol' "$TMP/etc/ssh/sshd_config.d/user_keys.conf")"

echo "$PASS passed, $FAIL failed"
[ "$FAIL" -eq 0 ]
