#!/bin/bash
#
# export-panel-1x.sh reads the database the panel 1.x uses: its own container's, or the one on another server that
# DB_HOST in .env-api names, and stops nothing when it cannot. docker is a stub that logs its calls.
#
#   bash tests/scripts/export-panel-1x-database.test.sh

set -uo pipefail

. "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/test-network.sh"

EXPORT="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../../scripts/migrate-v1" && pwd)/export-panel-1x.sh"
W="$(mktemp -d)"
trap 'rm -rf "$W"' EXIT
REMOTE=$(tn_host PRIVATE 20)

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

mkdir -p "$W/bin" "$W/app"
printf '#!/bin/bash\necho 0\n' >"$W/bin/id"
cat >"$W/bin/docker" <<'STUB'
#!/bin/bash
echo "$*" >>"$W/calls"
case "$*" in
"compose ps -q database-api") echo db ;;
"compose ps -aq api") echo "$API" ;;
"compose config --services") printf 'api\ndatabase-api\n' ;;
inspect*) printf 'A=1\nDB_PASSWORD=from-compose\n' ;;
*"command -v mariadb"*) echo /usr/bin/mariadb ;;
*"SELECT 1") exit "$REFUSED" ;;
*information_schema.tables*) echo users ;;
*information_schema.columns*) echo "'id', id" ;;
*"SELECT JSON_OBJECT"*) echo '{"id": 1}' ;;
*"SELECT CONCAT("*) echo '2 admins, 1 users and 2 servers' ;;
*"SELECT COUNT(*) FROM"*) echo 1 ;;
esac
STUB
chmod +x "$W/bin/id" "$W/bin/docker"
touch "$W/app/docker-compose.yml"
echo 'API_MYSQL_PASSWORD=from-env' >"$W/app/.env"

# A run of the export against a panel with these database settings: <setting>...
run() {
    printf '%s\n' 'APP_KEY=base64:a2V5' 'DB_CONNECTION=mysql' "$@" >"$W/app/.env-api"
    rm -rf "$W/calls" "$W/out" "$W/out.tar.gz"
    PATH="$W/bin:$PATH" PANELALPHA_APP_DIR="$W/app" bash "$EXPORT" "$W/out" >"$W/output" 2>&1
}
queries() { grep '^exec -e MYSQL_PWD' "$W/calls" | sed -E 's/ -N -r -B .*//' | sort -u; }
export W API=api REFUSED=0

echo "the panel's own database"
own="exec -e MYSQL_PWD=from-env db /usr/bin/mariadb -upanelalpha panelalpha"
run 'DB_HOST=database-api.palocal' 'DB_PORT=3306' 'DB_DATABASE=panelalpha' 'DB_USERNAME=panelalpha'
check "is read in its container" "$own" "$(queries)"
run
check "  also when .env-api names no host" "$own" "$(queries)"

echo "a database on another server"
settings=('# DB_HOST=database-api.palocal' "DB_HOST=$REMOTE" 'DB_PORT=3307' 'DB_DATABASE=pa' 'DB_USERNAME=pa_user')
run "${settings[@]}"
check "is read there, with the password the panel's containers get" \
    "exec -e MYSQL_PWD=from-compose db /usr/bin/mariadb --skip-ssl-verify-server-cert -h $REMOTE -P 3307 -upa_user pa" "$(queries)"
check "  and named, with what it holds" "1 1" \
    "$(grep -c "Exporting the database (pa on $REMOTE:3307)" "$W/output") $(grep -c 'It holds 2 admins, 1 users and 2 servers' "$W/output")"
check "  and exported" '{"id": 1}' "$(cat "$W/out/tables/users.jsonl")"
API='' run "${settings[@]}"
check "without the api container, the password is the one in .env" \
    "exec -e MYSQL_PWD=from-env db /usr/bin/mariadb --skip-ssl-verify-server-cert -h $REMOTE -P 3307 -upa_user pa" "$(queries)"

echo "a database that refuses the panel's sign-in"
REFUSED=1 run "${settings[@]}"
check "ends the export" "1" "$?"
check "  before the old panel is stopped" "0" "$(grep -c '^compose rm' "$W/calls")"
check "  with nothing written" "no" "$([ -e "$W/out" ] && echo yes || echo no)"
check "  and says which one" "1" "$(grep -c "could not read the old panel's database (pa on $REMOTE:3307)" "$W/output")"

echo
echo "passed: $PASS, failed: $FAIL"
[ "$FAIL" = 0 ]
