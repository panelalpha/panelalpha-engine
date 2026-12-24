#!/bin/bash
#
# What `--import-1x local` takes over from the panel 1.x beside its data: its certificate, the domain that certificate
# is for, and what the installer tells the operator after the import.
#
#   bash tests/scripts/installer-import-1x-domain.test.sh

set -euo pipefail

. "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/test-network.sh"

SCRIPT_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../../scripts" && pwd)"
W="$(mktemp -d)"
trap 'rm -rf "$W"' EXIT

for fn in panel_1x_domain panel_1x_setting panel_1x_certificate_file panel_1x_certificate_name keep_panel_1x_certificate \
    import_1x_notes panel_move_command url_host is_ip_address; do
    sed -n "/^${fn}() {/,/^}\$/p" "$SCRIPT_DIR/installer.sh" >>"$W/funcs.sh"
done
# shellcheck source=/dev/null
source "$W/funcs.sh"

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

echo_info() { printf 'info %s\n' "$*"; }
echo_warning() { printf 'warning %s\n' "$*"; }
getent() { echo "$TN_DOCUMENTATION_3 STREAM $2"; }
core_artisan() { echo "$*" >"$W/artisan"; cat >"$W/body"; return "$ANSWER"; }

IMPORT_1X=local MIGRATION_DIR="$W/migration" ANSWER=0
OLD="$W/app"
mkdir -p "$MIGRATION_DIR/panel-1x/tables" "$OLD-1x/crt"
echo "$OLD" >"$MIGRATION_DIR/panel-1x/app-dir"

openssl req -x509 -newkey rsa:2048 -nodes -days 30 -subj '/CN=Test CA' -keyout "$W/ca.key" -out "$W/ca.pem" 2>/dev/null
openssl req -newkey rsa:2048 -nodes -subj '/CN=x' -keyout "$W/leaf.key" -out "$W/leaf.csr" 2>/dev/null
# A certificate the CA signed: <file> <days> <name>...
certificate() {
    openssl x509 -req -in "$W/leaf.csr" -CA "$W/ca.pem" -CAkey "$W/ca.key" -CAcreateserial -days "$2" \
        -extfile <(printf 'subjectAltName=%s' "$(printf 'DNS:%s\n' "${@:3}" | paste -sd, -)") -out "$1" 2>/dev/null
}
old_env() { printf 'SSL_CERT_FULLCHAIN=%s\r\nSSL_CERT_PRIVKEY=%s\n' "$1" "$2" >"$OLD-1x/.env"; }
kept() { rm -f "$W/artisan" "$W/body"; keep_panel_1x_certificate; }

echo "the certificate"
PANEL_DOMAIN=panel.example.test
certificate "$OLD-1x/crt/mine.pem" 20 panel.example.test
cp "$W/leaf.key" "$OLD-1x/crt/mine.key"
old_env ./crt/mine.pem ./crt/mine.key
out=$(kept)
check "the old panel's certificate is installed for its domain" "ssl:project-cert:install panel.example.test" "$(cat "$W/artisan")"
check "  with its key, both on standard input" "$(cat "$OLD-1x/crt/mine.pem"; echo; cat "$W/leaf.key")" "$(cat "$W/body")"
check "  and until when it is valid" "1" "$(grep -c "^info Panel hostname panel.example.test keeps the panel 1.x's certificate, valid until .*GMT" <<<"$out")"

DEPLOY_WARNING='https://panel.example.test is served a certificate browsers will refuse (self_signed, issued by PanelAlpha).'
kept_warning() { kept >/dev/null; echo "$DEPLOY_WARNING"; }
check "the deploy's warning about the certificate it replaces goes" "" "$(kept_warning)"
DEPLOY_WARNING='another warning'
check "  any other stays" "another warning" "$(kept_warning)"
DEPLOY_WARNING=''

old_env "$OLD/crt/mine.pem" "$OLD/crt/mine.key"
kept >/dev/null
check "a path into the directory set aside is followed" "1" "$(wc -l <"$W/artisan")"
cp "$OLD-1x/crt/mine.pem" "$W/le.pem"
old_env "$W/le.pem" "$W/leaf.key"
kept >/dev/null
check "a path elsewhere on the server (Let's Encrypt) is read there" "1" "$(wc -l <"$W/artisan")"

ANSWER=1
check "a refusal is said, with the command to run" "1" "$(kept | grep -c "^warning Could not install .*: cat $W/le.pem $W/leaf.key | pae ssl:project-cert:install panel.example.test$")"
ANSWER=0

not_kept() { out=$(kept); check "$1" "none " "$([ -f "$W/artisan" ] && echo installed || echo none) $out"; }
certificate "$W/other.pem" 20 other.example.test
old_env "$W/other.pem" "$W/leaf.key"
not_kept "a certificate for another name is left"
certificate "$W/short.pem" 0 panel.example.test
old_env "$W/short.pem" "$W/leaf.key"
not_kept "one about to expire is left"
openssl req -x509 -newkey rsa:2048 -nodes -days 30 -subj '/CN=panel.example.test' -addext 'subjectAltName=DNS:panel.example.test' \
    -keyout "$W/self.key" -out "$W/self.pem" 2>/dev/null
old_env "$W/self.pem" "$W/self.key"
not_kept "one the old panel signed itself is left"
old_env "$W/gone.pem" "$W/leaf.key"
not_kept "a missing file is left"
old_env "$W/le.pem" "$W/leaf.key"
PANEL_DOMAIN=''
not_kept "a panel without a domain gets none"
PANEL_DOMAIN=panel.example.test IMPORT_1X=''
not_kept "nothing is read without --import-1x"
IMPORT_1X=local

echo "the domain the certificate is for"
printf '%s\n' "{\"id\": 1, \"name\": \"userapp.url\", \"value\": \"https://${TN_DOCUMENTATION_2}\"}" \
    "{\"id\": 2, \"name\": \"adminapp.url\", \"value\": \"https://${TN_DOCUMENTATION_2}:8443\"}" >"$MIGRATION_DIR/panel-1x/tables/system_settings.jsonl"
check "settings on the address: the certificate's one name" "panel.example.test" "$(panel_1x_domain)"
certificate "$W/le.pem" 20 '*.example.test' example.test
check "a wildcard with its bare domain names no panel" "" "$(panel_1x_domain)"
certificate "$W/le.pem" 20 '*.example.test'
check "nor does a wildcard alone" "" "$(panel_1x_domain)"
PANEL_DOMAIN=panel.example.test
kept >/dev/null
check "  but it is installed when the settings give the domain" "1" "$(wc -l <"$W/artisan")"

echo "what the operator is told"
DEPLOY_EDITION=multi-server-business PANEL_URL=https://panel.example.test
report='Server #1 "Engine A" added as a new Engine (https://a.example.test:2011/api); check its connection in Servers
Server #2 "Engine, B" added as a new Engine (https://b.example.test:2011/api); check its connection in Servers
Server #3 "Old cPanel" (cpanel): this panel manages only PanelAlpha Engines; its accounts, projects and services are not imported
Automatic backups of project #1 (0 3 * * *): its server refused the schedule: Engine #2 is not configured
Automatic backups of project #2 (0 3 * * *): its server refused the schedule: Engine #3 is not configured
Imported 5 rows into 90 tables; 1 items not carried over.'
notes=$(import_1x_notes "$report")
check "the servers that were not moved, and the way back" "1" \
    "$(grep -c '^Servers that were not moved, .*: "Old cPanel" (cpanel)\. .*restore-panel-1x.sh' <<<"$notes")"
check "the Engines that have to be on 2.x" "1" "$(grep -c '^Engine servers now managed by this panel: "Engine A", "Engine, B"\. .*--migrate-v1$' <<<"$notes")"
check "the projects left without automatic backups" "1" "$(grep -c '^Automatic backups are OFF for 2 projects: ' <<<"$notes")"
check "nothing else" "3" "$(wc -l <<<"$notes")"
PANEL_URL="https://${TN_DOCUMENTATION_2}"
check "a panel left on the address: how to give it its domain" \
    "The panel 1.x's settings name no domain, so the panel answers on ${TN_DOCUMENTATION_2} only. If you open it at a domain, run: curl --proto '=https' -fsSL https://get.panelalpha.com/multi-server-business | sh -s -- --panel-url https://<domain>" \
    "$(import_1x_notes 'Imported 5 rows')"

echo
echo "$PASS passed, $FAIL failed"
[ "$FAIL" -eq 0 ]
