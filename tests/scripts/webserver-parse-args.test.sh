#!/bin/bash
# Exercises webserver.sh's argument parser.
#
# `ChangeWebserverSystemTest::test_webserver_script_parse_args_handles_php_argument_order`
# has always referenced this file and it was never committed, so that test has
# failed since it was written.
#
# What it is guarding: the engine calls the script as
# `webserver.sh --set litespeed --serial-no=X --background`, but the flags it
# appends are not guaranteed to come last -- `System::runChangeWebserverScript()`
# builds the argv, and PHP's array order there has changed before. So
# `parse_args` strips the flags wherever they appear and forwards only the
# positional arguments to `main`. Get that wrong and `--set` receives
# `--serial-no=X` as the webserver name.
set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../scripts" && pwd)"

# Sourcing defines the functions and runs nothing: the webserver label is read
# only by the help, and the trailing `parse_args "$@"` is guarded against sourcing.
# shellcheck source=./webserver.sh
source "${SCRIPT_DIR}/webserver.sh" >/dev/null 2>&1

# Replace the real main, which would stop containers.
main() {
    echo "main:$*"
}

failures=0

expect() {
    local label="$1" expected="$2"
    shift 2
    SERIAL_NO=""
    local actual
    actual="$(parse_args "$@")"
    if [ "$actual" = "$expected" ]; then
        echo "PASS: ${label}"
    else
        echo "FAIL: ${label} -- expected '${expected}', got '${actual}'"
        failures=$((failures + 1))
    fi
}

expect_serial() {
    local label="$1" expected="$2"
    shift 2
    SERIAL_NO=""
    parse_args "$@" >/dev/null
    if [ "$SERIAL_NO" = "$expected" ]; then
        echo "PASS: ${label}"
    else
        echo "FAIL: ${label} -- expected SERIAL_NO '${expected}', got '${SERIAL_NO}'"
        failures=$((failures + 1))
    fi
}

# The order the engine happens to build today.
expect "flags last"            "main:--set litespeed" --set litespeed --serial-no=ABC --background
# The order it has produced before, and the reason this test exists.
expect "flags first"           "main:--set litespeed" --serial-no=ABC --background --set litespeed
expect "flags interleaved"     "main:--set litespeed" --set --serial-no=ABC litespeed --background
expect "no flags at all"       "main:--set nginx"     --set nginx
expect "no arguments"          "main:"
# --php-webserver, the name the API and the docs use; --set stays its alias.
expect "--php-webserver"       "main:--php-webserver litespeed" --php-webserver litespeed --serial-no=ABC --background
expect "--php-webserver=VALUE" "main:--php-webserver=nginx"     --background --php-webserver=nginx

# Both spellings of the serial, wherever they sit.
expect_serial "--serial-no=VALUE"  "ABC" --set litespeed --serial-no=ABC
expect_serial "--serial-no VALUE"  "ABC" --set litespeed --serial-no ABC
expect_serial "serial before args" "ABC" --serial-no ABC --set litespeed
expect_serial "no serial given"    ""    --set nginx

# The rebuild in core: the broker's own code where the broker runs the switch, else the docker CLI.
expect_rebuild() {
    local label="$1" expected="$2" scratch
    scratch="$(mktemp -d)"
    mkdir -p "$scratch/bin" "$scratch/lib"
    [ "$3" = "broker" ] && mkdir -p "$scratch/lib/rootbroker"
    printf '#!/bin/sh\necho "python3 $*"\n' >"$scratch/bin/python3"
    printf '#!/bin/sh\necho "docker $*"\n' >"$scratch/bin/docker"
    chmod +x "$scratch/bin/python3" "$scratch/bin/docker"
    local actual
    actual="$(BROKER_LIB="$scratch/lib" PATH="$scratch/bin:$PATH" rebuild_vhosts)"
    rm -rf "$scratch"
    if [ "$actual" = "$expected" ]; then
        echo "PASS: ${label}"
    else
        echo "FAIL: ${label} -- expected '${expected}', got '${actual}'"
        failures=$((failures + 1))
    fi
}

expect_rebuild "rebuild from the broker" \
    "python3 -m rootbroker.enginecommand core php artisan users:rebuild --all --wipe-vhosts-dir --webserver-switch -v" broker
expect_rebuild "rebuild by hand on the host" \
    "docker compose -f /opt/panelalpha/shared-hosting/docker-compose.yml exec core php artisan users:rebuild --all --wipe-vhosts-dir --webserver-switch -v" host
WEBSERVER_SWITCH_ALLOW_FAILURES=1 expect_rebuild "rebuild for the move from Engine 1.0" \
    "docker compose -f /opt/panelalpha/shared-hosting/docker-compose.yml exec core php artisan users:rebuild --all --wipe-vhosts-dir --webserver-switch --allow-failures -v" host

# A switch to the webserver sites-http already runs touches nothing; any other state switches.
expect_switch() {
    local label="$1" running_label="$2" serial="$3" expected="$4" scratch
    scratch="$(mktemp -d)"
    mkdir -p "$scratch/bin"
    cat >"$scratch/bin/docker" <<STUB
#!/bin/sh
echo "docker \$*" >>"$scratch/calls"
case "\$*" in
# The image check reads the service's spec before the front starts; the stub's own image passes it.
*"config --format json"*) echo '{"services":{"sites-http":{"image":"ghcr.io/panelalpha/app-nginx:v2.5.0"}}}' ;;
*" ps sites-http "*) [ -n "$running_label" ] && echo 'com.docker.compose.service=sites-http,com.panelalpha.webserver=$running_label' ;;
esac
exit 0
STUB
    chmod +x "$scratch/bin/docker"
    (
        ENGINE_DIR="$scratch"
        SERIAL_NO="$serial"
        rebuild_vhosts() { echo "rebuild" >>"$scratch/calls"; }
        PATH="$scratch/bin:$PATH"
        set_webserver nginx-proxy >/dev/null
    )
    local actual=kept
    grep -q "down sites-http" "$scratch/calls" 2>/dev/null && actual=switched
    grep -q "^rebuild$" "$scratch/calls" 2>/dev/null || [ "$actual" = kept ] || actual=switched-without-rebuild
    rm -rf "$scratch"
    if [ "$actual" = "$expected" ]; then
        echo "PASS: ${label}"
    else
        echo "FAIL: ${label} -- expected '${expected}', got '${actual}'"
        failures=$((failures + 1))
    fi
}

expect_switch "already running nginx-proxy"     nginx-proxy ""    kept
expect_switch "running another webserver"       nginx       ""    switched
expect_switch "sites-http not running"          ""          ""    switched
expect_switch "a serial number always switches" nginx-proxy "SER" switched

if [ "$failures" -ne 0 ]; then
    echo "${failures} failure(s)"
    exit 1
fi
exit 0
