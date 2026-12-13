#!/bin/bash
#
# What secure-engine-secrets.sh leaves behind, and that the installer runs it
# before any password goes into .env. Checks the owner only when run as root:
#
#   bash tests/scripts/secure-engine-secrets.test.sh
#
# compose's .env holds the sites database root password and the SFTP logins
# hold every account's password hash, so neither may be world-readable.

set -uo pipefail

ROOT="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../.." && pwd)"
SCRIPT="$ROOT/scripts/secure-engine-secrets.sh"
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

engine="$TMP/shared-hosting"
mkdir -p "$engine/config/sftp" "$engine/pureftpd"
(
    umask 022
    echo "USERS_MYSQL_ROOT_PASSWORD=not-a-real-one" >"$engine/.env"
    echo "USERS_MYSQL_ROOT_PASSWORD=older" >"$engine/.env.pae-backup"
    echo 'alice_sftp:$6$salt$hash:1001:1001:/home/alice:' >"$engine/config/sftp/logins.conf"
    echo 'alice_ftp:$2y$hash:1001:1001::/home/alice/./::::::::::::' >"$engine/pureftpd/pureftpd.passwd"
    echo "APP_KEY=base64:x" >"$engine/.env-core"
    echo "outside" >"$TMP/outside"
)
ln -s "$TMP/outside" "$engine/config/sftp/linked.conf"
check "the fixture starts world-readable, as a host installed before this" "644 644 644" \
    "$(stat -c %a "$engine/.env" "$engine/.env.pae-backup" "$engine/config/sftp/logins.conf" 2>/dev/null | tr '\n' ' ' | sed 's/ $//')"

bash "$SCRIPT" "$engine" 2>/dev/null
check "exits 0" "0" "$?"
check ".env is 0600" "600" "$(stat -c %a "$engine/.env" 2>/dev/null)"
check "the backup pae configure keeps beside .env is 0600" "600" "$(stat -c %a "$engine/.env.pae-backup" 2>/dev/null)"
check "the SFTP logins are 0600" "600" "$(stat -c %a "$engine/config/sftp/logins.conf" 2>/dev/null)"
check "the FTP password file is 0600" "600" "$(stat -c %a "$engine/pureftpd/pureftpd.passwd" 2>/dev/null)"
check "an FTP database not made yet is not created" "no" "$([ -e "$engine/pureftpd/pureftpd.pdb" ] && echo yes || echo no)"
check ".env-core is left to secure-env-core.sh (core's www-data reads it)" "644" "$(stat -c %a "$engine/.env-core")"
check "what a link points at keeps its mode" "644" "$(stat -c %a "$TMP/outside")"

if [ "$(id -u)" -eq 0 ]; then
    check ".env is root's" "0:0" "$(stat -c %u:%g "$engine/.env")"
    check "the SFTP logins are root's" "0:0" "$(stat -c %u:%g "$engine/config/sftp/logins.conf")"
    if id nobody >/dev/null 2>&1; then
        chmod 755 "$TMP" "$engine" "$engine/config" "$engine/config/sftp"
        check "another user cannot read .env" "" "$(su -s /bin/sh nobody -c "cat '$engine/.env'" 2>/dev/null)"
    fi
fi

bash "$SCRIPT" "$engine" 2>/dev/null
check "a second run changes nothing" "600 600" "$(stat -c %a "$engine/.env" "$engine/config/sftp/logins.conf" 2>/dev/null | tr '\n' ' ' | sed 's/ $//')"

bash "$SCRIPT" "$TMP/absent" 2>/dev/null
check "a missing file is not an error" "0" "$?"

# The installer runs it on every install and update, right after .env is made and before a password is put in.
install=$(sed -n '/^install_panelalpha_engine() {/,/^}$/p' "$ROOT/scripts/installer.sh")
check "install_panelalpha_engine secures .env right after it makes it, before any password goes in" \
    "copy_missing-.env secure-engine-secrets.sh USERS_MYSQL_ROOT_PASSWORD" \
    "$(grep -oE 'copy_missing [^ ]*/\.env\.example|secure-engine-secrets\.sh|^ *USERS_MYSQL_ROOT_PASSWORD=' <<<"$install" |
        sed -E 's/^copy_missing .*/copy_missing-.env/; s/^ *USERS_MYSQL_ROOT_PASSWORD=/USERS_MYSQL_ROOT_PASSWORD/' | head -n 3 | tr '\n' ' ' | sed 's/ $//')"

check "and again once prepare_config_files has made the SFTP logins and the FTP password file of a fresh install" \
    "prepare_config_files secure-engine-secrets.sh" \
    "$(grep -oxE ' *prepare_config_files|.*secure-engine-secrets\.sh.*' <<<"$install" | sed -E 's/^ *prepare_config_files$/prepare_config_files/; s/.*secure-engine-secrets\.sh.*/secure-engine-secrets.sh/' |
        sed -n '/^prepare_config_files$/,$p' | head -n 2 | tr '\n' ' ' | sed 's/ $//')"

echo
echo "secure-engine-secrets: ${PASS} passed, ${FAIL} failed"
[ "$FAIL" -eq 0 ]
