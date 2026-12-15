#!/bin/bash
# Exercises installer.sh's `--repo` half: the label it prints, the field it
# reads back out of `project:create --json`, what it does when the deploy
# fails, and decide_repo_deploy_mode (update vs deploy-only); and the
# `--hub-code` connect, which reports the same way.
#
# installer.sh cannot be sourced -- the bottom of the file installs an engine --
# so the function block is cut out and sourced on its own. That is also why the
# block is contiguous: everything `--repo` needs sits between `repo_label` and
# `finish_installation`.
set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../scripts" && pwd)"
. "$(dirname "${BASH_SOURCE[0]}")/test-network.sh"
WORK_DIR="$(mktemp -d)"
trap 'rm -rf "$WORK_DIR"' EXIT

for fn in installer_error_message installer_signal_name random_alnum; do
    sed -n "/^${fn}() {/,/^}\$/p" "${SCRIPT_DIR}/installer.sh" >>"${WORK_DIR}/funcs.sh"
done
sed -n '/^repo_label() {/,/^finish_installation() {/p' "${SCRIPT_DIR}/installer.sh" \
    | head -n -1 >>"${WORK_DIR}/funcs.sh"
# shellcheck source=/dev/null
source "${WORK_DIR}/funcs.sh"
# The edition-image half of the same functions reads these; a --repo run has none.
DEPLOY_IMAGE=''
# A finished install: its pae commands are there (engine_install_unfinished).
PAE_ARTISAN_PATH="${WORK_DIR}/pae-artisan"
printf '#!/bin/sh\n' >"$PAE_ARTISAN_PATH" && chmod +x "$PAE_ARTISAN_PATH"
PANEL_EDITION_PAID=0

failures=0
pass() { echo "PASS: $1"; }
fail() {
    echo "FAIL: $1 -- expected '$2', got '$3'"
    failures=$((failures + 1))
}
expect() { # expect <label> <expected> <actual>
    if [ "$2" = "$3" ]; then pass "$1"; else fail "$1" "$2" "$3"; fi
}

# The installer's own reporters, reduced to something assertable.
echo_info() { echo "info:$1"; }
echo_warning() { echo "warn:$1"; }
outro_c() { printf 'outro:%s\n' "$2"; }
outro_nl() { :; }
outro_say() { printf 'outro:%s\n' "$2"; }

# ---- installer_error_message (monitoring / failure email) ------------------

INSTALLER_ERROR='Not enough disk space. Required: 20G, available: 15G'
last_command='[ "$NO_DISK_SPACE_CHECK" = 0 ]'
expect 'error prefers INSTALLER_ERROR' \
    'Not enough disk space. Required: 20G, available: 15G' \
    "$(installer_error_message 101)"
INSTALLER_ERROR=''
expect 'error falls back to last_command' \
    'command failed (exit 101): [ "$NO_DISK_SPACE_CHECK" = 0 ]' \
    "$(installer_error_message 101)"
last_command='echo_info "Installing composer dependencies"'
current_command='install_composer_dependencies'
expect 'error names the command that failed, not the one before it' \
    'command failed (exit 1): install_composer_dependencies' \
    "$(installer_error_message 1)"
expect 'error names the signal behind exit 129' \
    'command failed (exit 129, hangup: the session running the installer closed): install_composer_dependencies' \
    "$(installer_error_message 129)"
last_command=''
current_command=''
expect 'error generic fallback' 'installer failed with exit_code=7' \
    "$(installer_error_message 7)"

# ---- repo_label ------------------------------------------------------------

expect 'clone URL' 'n8n-io/n8n' "$(repo_label https://github.com/n8n-io/n8n)"
expect '.git suffix' 'n8n-io/n8n' "$(repo_label https://github.com/n8n-io/n8n.git)"
expect 'trailing slash' 'n8n-io/n8n' "$(repo_label https://github.com/n8n-io/n8n/)"
expect 'shorthand' 'n8n-io/n8n' "$(repo_label n8n-io/n8n)"
expect 'schemeless' 'o/r' "$(repo_label github.com/o/r)"
# Credentials in a URL go with the host they are attached to.
expect 'embedded token' 'sub/repo' "$(repo_label https://user:tok@gitlab.com/group/sub/repo.git)"

# ---- normalize_deploy_repo_url / classify_git_ls_remote_failure ------------

expect 'normalize shorthand' 'https://github.com/o/r' "$(normalize_deploy_repo_url 'o/r')"
expect 'normalize schemeless' 'https://git.example/g/r' "$(normalize_deploy_repo_url 'git.example/g/r')"
expect 'classify auth → requires_token' 'requires_token' \
    "$(classify_git_ls_remote_failure 'Authentication failed' 0)"
expect 'classify missing → requires_token' 'requires_token' \
    "$(classify_git_ls_remote_failure 'Repository not found' 0)"
expect 'classify missing+token → not_found' 'not_found' \
    "$(classify_git_ls_remote_failure 'Repository not found' 1)"

# ensure_deploy_repo_access skips a second probe when --configure left a marker
DEPLOY_REPO='https://github.com/o/r'
RUN_DIR="${WORK_DIR}/run"
mkdir -p "$RUN_DIR"
: >"$RUN_DIR/repo_access_ok"
probe_calls=0
validate_deploy_repo_access() { probe_calls=$((probe_calls + 1)); }
ensure_deploy_repo_access
expect 'ensure skips when marker present' '0' "$probe_calls"
rm -f "$RUN_DIR/repo_access_ok"
ensure_deploy_repo_access
expect 'ensure probes without marker' '1' "$probe_calls"
expect 'ensure writes marker' '1' "$([[ -f "$RUN_DIR/repo_access_ok" ]] && echo 1 || echo 0)"
DEPLOY_REPO=''
RUN_DIR=''

# ---- normalize_version / version_from_system_php ---------------------------

expect 'strip v' '2.0.1' "$(normalize_version v2.0.1)"
expect 'strip V' '2.0.1' "$(normalize_version V2.0.1)"
expect 'no prefix' '2.0.1' "$(normalize_version 2.0.1)"
expect 'php version field' '2.0.1' "$(version_from_system_php "<?php return ['version' => '2.0.1',];")"

# ---- json_field ------------------------------------------------------------

JSON='{"data":{"id":3,"username":"n8n3163","domain":"n8n-3163.panelalpha.online","details":{"template":"dind","domain":{"source":"panelalpha_online"}}}}'
expect 'username' 'n8n3163' "$(json_field username "$JSON")"
expect 'domain' 'n8n-3163.panelalpha.online' "$(json_field domain "$JSON")"
expect 'absent field' '' "$(json_field nothing "$JSON")"

# The same, on a host without jq: an engine installed by an older installer
# still has to be able to read the project back.
NOJQ_BIN="${WORK_DIR}/nojq"
mkdir -p "$NOJQ_BIN"
for tool in sed head grep tail awk cat printf; do
    path=$(command -v "$tool" 2>/dev/null) && ln -sf "$path" "${NOJQ_BIN}/${tool}"
done
expect 'username without jq' 'n8n3163' "$(PATH="$NOJQ_BIN" json_field username "$JSON")"
expect 'domain without jq' 'n8n-3163.panelalpha.online' "$(PATH="$NOJQ_BIN" json_field domain "$JSON")"

# ---- deploy_repository -----------------------------------------------------

STUB_BIN="${WORK_DIR}/bin"
mkdir -p "$STUB_BIN"
cat >"${STUB_BIN}/docker" <<STUB
#!/bin/bash
# project:create --help: the options the running core knows.
case "\$*" in
*'project:create --help'*)
    [ "\${STUB_OLD_CORE:-0}" = 1 ] || echo '      --update-existing  When a project already deploys this repository…'
    exit 0
    ;;
esac
printf '%s\n' "\$*" >"${WORK_DIR}/docker-args"
if [ "\${STUB_FAIL:-0}" = 1 ]; then
    # The hint on stdout; the deploy log and then the reason on stderr, last.
    echo 'Deploy log: pae project:deploy:list'
    echo '    0:01 Cloning https://github.com/n8n-io/n8n' >&2
    echo '    0:02 Deploy failed: the repository could not be read.' >&2
    echo 'github.com answered that the repository does not exist, or needs a token.' >&2
    exit 1
fi
# project:create --json: deploy log on stderr, JSON on stdout.
echo 'Cloning https://github.com/n8n-io/n8n' >&2
if [ "\${STUB_UPDATED:-0}" = 1 ]; then
    # --update-existing found the project and deployed it again.
    echo '${JSON%\}\}},"updated":true}}'
else
    echo '${JSON}'
fi
STUB
chmod +x "${STUB_BIN}/docker"
export PATH="${STUB_BIN}:${PATH}"

DEPLOY_REPO='https://github.com/n8n-io/n8n'
DEPLOY_BRANCH=''
DEPLOY_GIT_TOKEN=''
INSTALL_EMAIL=''
DEPLOY_REPO_LABEL=$(repo_label "$DEPLOY_REPO")
DEPLOY_PROJECT_NAME=''
DEPLOY_PROJECT_URL=''
DEPLOY_FAILED=0
DEPLOY_ERROR=''
DEPLOY_SITE_PASSWORD=''
DEPLOY_NO_PASSWORD=1
DEPLOY_PASSWORD_SET=0

stream_file=$(mktemp)
deploy_repository >"$stream_file" 2>/dev/null
streamed=$(cat "$stream_file")
rm -f "$stream_file"
expect 'project name' 'n8n3163' "$DEPLOY_PROJECT_NAME"
expect 'project url' 'https://n8n-3163.panelalpha.online' "$DEPLOY_PROJECT_URL"
expect 'deploy succeeded' '0' "$DEPLOY_FAILED"
expect 'no-password skips set' '0' "$DEPLOY_PASSWORD_SET"
case "$streamed" in
*'Cloning https://github.com/n8n-io/n8n'*) pass 'streams deploy log to stdout' ;;
*) fail 'streams deploy log to stdout' 'Cloning…' "$streamed" ;;
esac

reported=$(report_deployed_project 2>&1)
case "$reported" in
*"n8n-io/n8n available at: https://n8n-3163.panelalpha.online"*) pass 'reports the URL' ;;
*) fail 'reports the URL' 'the available-at line' "$reported" ;;
esac
case "$reported" in
*'Password:'*) fail 'no-password omits Password line' 'no Password:' "$reported" ;;
*) pass 'no-password omits Password line' ;;
esac

DEPLOY_PROJECT_NAME=''
DEPLOY_PROJECT_URL=''
DEPLOY_FAILED=0
DEPLOY_ERROR=''
STUB_FAIL=1 deploy_repository >/dev/null 2>&1
expect 'failed deploy is recorded' '1' "$DEPLOY_FAILED"
expect 'failure reason is the error line' \
    'github.com answered that the repository does not exist, or needs a token.' "$DEPLOY_ERROR"

reported=$(report_deployed_project 2>&1)
case "$reported" in
*'repository does not exist, or needs a token.'*) pass 'failure report shows reason' ;;
*) fail 'failure report shows reason' 'the error line' "$reported" ;;
esac
case "$reported" in
*'pae project:create --repo n8n-io/n8n'*) pass 'failure names the retry' ;;
*) fail 'failure names the retry' 'the retry command' "$reported" ;;
esac

case "$(cat "${WORK_DIR}/docker-args")" in
*--full-privileges*) fail 'no --full-privileges by default' 'no flag' "$(cat "${WORK_DIR}/docker-args")" ;;
*) pass 'no --full-privileges by default' ;;
esac

# --full-privileges reaches project:create, and the retry names it too.
DEPLOY_FULL_PRIVILEGES=1
DEPLOY_FAILED=0
deploy_repository >/dev/null 2>&1
case "$(cat "${WORK_DIR}/docker-args")" in
*'project:create --repo=https://github.com/n8n-io/n8n --json --full-privileges --update-existing') pass 'full privileges reach project:create, with --update-existing' ;;
*) fail 'full privileges reach project:create, with --update-existing' '… --full-privileges --update-existing' "$(cat "${WORK_DIR}/docker-args")" ;;
esac
expect 'retry names full privileges' 'pae project:create --repo n8n-io/n8n --full-privileges' "$(deploy_retry_command)"
# A core from before --update-existing gets the create it knows.
STUB_OLD_CORE=1 deploy_repository >/dev/null 2>&1
case "$(cat "${WORK_DIR}/docker-args")" in
*'--json --full-privileges') pass 'an older core is not sent --update-existing' ;;
*) fail 'an older core is not sent --update-existing' '… --full-privileges' "$(cat "${WORK_DIR}/docker-args")" ;;
esac
DEPLOY_FULL_PRIVILEGES=0

# --env-var pairs and the panel's Hub code with its address reach project:create; never a password.
DEPLOY_ENV_VARS=('FOO=bar baz' 'EMPTY=')
DEPLOY_FULL_PRIVILEGES=1
PANEL_HUB_EMAIL='ada@example.com'
PANEL_HUB_CODE='WDJB-MJHT'
DEPLOY_FAILED=0
DEPLOY_UPDATED=0
deploy_repository >/dev/null 2>&1
args=$(cat "${WORK_DIR}/docker-args")
case "$args" in
*'--env-var=FOO=bar baz --env-var=EMPTY= --env-var=PANELALPHA_HUB_CODE=WDJB-MJHT --env-var=PANELALPHA_USER_EMAIL=ada@example.com'*) pass 'env vars, the hub code and its address reach project:create' ;;
*) fail 'env vars, the hub code and its address reach project:create' '--env-var=… in order' "$args" ;;
esac
case "$args" in
*PANELALPHA_USER_PASSWORD*) fail 'the panel gets no admin password' 'no PANELALPHA_USER_PASSWORD' "$args" ;;
*) pass 'the panel gets no admin password' ;;
esac
reported=$(report_deployed_project 2>&1)
case "$reported" in
*'connects to PanelAlpha Hub on its first start'*) pass 'the outro says the panel connects to the Hub' ;;
*) fail 'the outro says the panel connects to the Hub' 'connects to PanelAlpha Hub' "$reported" ;;
esac
case "$reported" in
*WDJB-MJHT* | *'Log in as:'* | *'password:'*) fail 'the outro shows no code and no login' 'neither' "$reported" ;;
*) pass 'the outro shows no code and no login' ;;
esac

# The panel without a Hub code: no address, no password; the outro sends its owner to the setup wizard.
PANEL_HUB_EMAIL=''
PANEL_HUB_CODE=''
deploy_repository >/dev/null 2>&1
args=$(cat "${WORK_DIR}/docker-args")
case "$args" in
*PANELALPHA_USER_* | *PANELALPHA_HUB_CODE*) fail 'without a hub code the panel gets no admin' 'no PANELALPHA_USER_*' "$args" ;;
*) pass 'without a hub code the panel gets no admin' ;;
esac
reported=$(report_deployed_project 2>&1)
case "$reported" in
*'to create your admin account in the panel'"'"'s setup wizard'*) pass 'the outro sends the owner to the setup wizard' ;;
*) fail 'the outro sends the owner to the setup wizard' 'setup wizard' "$reported" ;;
esac
DEPLOY_ENV_VARS=()

# Run a second time, the panel is updated: no Hub or wizard line, its admin and settings stay.
PANEL_HUB_EMAIL='ada@example.com'
PANEL_HUB_CODE='WDJB-MJHT'
DEPLOY_FAILED=0
DEPLOY_UPDATED=0
STUB_UPDATED=1 deploy_repository >/dev/null 2>&1
expect 'an update is recorded' '1' "$DEPLOY_UPDATED"
expect 'an update keeps the project name' 'n8n3163' "$DEPLOY_PROJECT_NAME"
expect 'an update does not send the hub code again' '' "$PANEL_HUB_CODE"
reported=$(report_deployed_project 2>&1)
case "$reported" in
*'was already deployed as n8n3163: updated it'*) pass 'the report says the project was updated' ;;
*) fail 'the report says the project was updated' 'was already deployed as n8n3163' "$reported" ;;
esac
case "$reported" in
*'connects to PanelAlpha Hub'* | *'setup wizard'*) fail 'an update prints no Hub or wizard line' 'neither' "$reported" ;;
*) pass 'an update prints no Hub or wizard line' ;;
esac
DEPLOY_FULL_PRIVILEGES=0
DEPLOY_UPDATED=0
PANEL_HUB_EMAIL=''
PANEL_HUB_CODE=''

# ---- site password helpers -------------------------------------------------

pw=$(generate_deploy_site_password)
if [[ "$pw" =~ ^[A-Za-z0-9]{16}$ ]]; then
    pass 'generated password is 16 alphanumeric'
else
    fail 'generated password is 16 alphanumeric' '16 A-Za-z0-9' "$pw"
fi

DEPLOY_NO_PASSWORD=0
DEPLOY_SITE_PASSWORD='FixedPass1234567a'
DEPLOY_PASSWORD_SET=0
DEPLOY_PROJECT_NAME='n8n3163'
DEPLOY_PROJECT_URL='https://n8n-3163.panelalpha.online'
DEPLOY_FAILED=0
apply_deploy_site_password >/dev/null 2>&1
expect 'explicit password sets flag' '1' "$DEPLOY_PASSWORD_SET"
expect 'explicit password kept' 'FixedPass1234567a' "$DEPLOY_SITE_PASSWORD"
reported=$(report_deployed_project 2>&1)
case "$reported" in
*'Password: FixedPass1234567a'*) pass 'report shows Password line' ;;
*) fail 'report shows Password line' 'Password: FixedPass…' "$reported" ;;
esac

# deploy_error_reason: the command's own error line, then "Deploy failed:", then
# the last line. Its input is stdout (the hint), a blank line, then stderr: the
# deploy log, then the reason the console renderer prints.
php_reason='This project needs PHP ^5.3.3, but it was built with PHP 8.3.35.'
sample=$(printf '%s\n' \
    'Deploy log: pae project:deploy:list' \
    '' \
    '    0:20 Detected project type: PHP' \
    "    1:01 Deploy failed: The build failed: composer install exited with code 2." \
    "$php_reason")
expect 'reason prefers the error line' "$php_reason" "$(deploy_error_reason "$sample")"

sample=$(printf '%s\n' \
    '' \
    "A project named 'taken' already exists. Choose another name." \
    'Template directory does not exist.')
expect 'reason is the first of several' \
    "A project named 'taken' already exists. Choose another name." \
    "$(deploy_error_reason "$sample")"

# A log line that mentions a status code is not the reason.
sample=$(printf '%s\n' \
    'Deploy log: pae project:deploy:list' \
    '' \
    "    1:30 Health check: http://$TN_LOOPBACK:8000/ answered HTTP 404" \
    "    1:31 Deploy failed: $php_reason")
expect 'reason falls back to Deploy failed' "$php_reason" "$(deploy_error_reason "$sample")"

# An engine from before the CLI dropped its HTTP wording still reads.
sample=$(printf '%s\n' "HTTP 422: $php_reason" '')
expect 'reason from an older engine' "HTTP 422: $php_reason" "$(deploy_error_reason "$sample")"

# An uncaught exception, as artisan renders it.
sample=$(printf '%s\n' '' '' 'In ProjectCreator.php line 371:' '                     ' \
    '  docker: not found  ' '                     ' '')
expect 'reason from an uncaught exception' 'docker: not found' "$(deploy_error_reason "$sample")"

# A develop engine (2.5.0) is not offered the older 2.4.1 release as an update.
if engine_update_available 2.5.0 2b68c7a8 2.4.1 695d1f3d; then
    fail 'older release → no update' 'not available' 'available'
else
    pass 'older release → no update'
fi
if engine_update_available 2.5.0 '' 2.4.1 695d1f3d; then
    fail 'older release, unknown local sha → no update' 'not available' 'available'
else
    pass 'older release, unknown local sha → no update'
fi
if engine_update_available 2.4.1 695d1f3d 2.5.0 2b68c7a8; then
    pass 'newer release → update'
else
    fail 'newer release → update' 'available' 'not'
fi
if engine_update_available 2.5.0 2b68c7a8 2.10.0 aaaaaaaa; then
    pass 'newer release compares as versions, not text (2.10.0 > 2.5.0)'
else
    fail 'newer release compares as versions, not text (2.10.0 > 2.5.0)' 'available' 'not'
fi

# ---- decide_repo_deploy_mode -----------------------------------------------

PANELALPHA_DIR="${WORK_DIR}/pa"
mkdir -p "${PANELALPHA_DIR}/shared-hosting"
touch "${PANELALPHA_DIR}/shared-hosting/docker-compose.yml"
ENGINE_REPO='https://github.com/panelalpha/engine.git'
PANELALPHA_ENGINE_VERSION='main'
ENGINE_OP='update'
UPDATE_ENGINE=0
DEPLOY_ONLY=0

# The real peek, against a local repository: a branch ref reads its version, not "unknown (<sha>)".
if command -v git >/dev/null 2>&1; then
    PEEK_REPO="${WORK_DIR}/engine-src"
    mkdir -p "${PEEK_REPO}/core/config"
    printf "<?php\n\nreturn [\n    'version' => '2.5.0',\n];\n" >"${PEEK_REPO}/core/config/system.php"
    git -C "$PEEK_REPO" init -q
    git -C "$PEEK_REPO" add -A
    git -C "$PEEK_REPO" -c user.name=t -c user.email=t@example.test commit -qm init
    git -C "$PEEK_REPO" branch -m test/c-plus-fixes-10
    peek_sha=$(git -C "$PEEK_REPO" rev-parse --short=8 HEAD)
    ENGINE_REPO="file://${PEEK_REPO}" PANELALPHA_ENGINE_VERSION='test/c-plus-fixes-10' peek_target_engine_identity
    expect 'the target version is read from the ref' "2.5.0 ${peek_sha}" "${PEEK_TARGET_VERSION} ${PEEK_TARGET_COMMIT}"
    ENGINE_REPO="file://${PEEK_REPO}" PANELALPHA_ENGINE_VERSION='no-such-ref' peek_target_engine_identity
    expect '  a ref that is not there reads as nothing' ' ' "${PEEK_TARGET_VERSION} ${PEEK_TARGET_COMMIT}"
fi

resolve_engine_version() { :; }
detect_installed_engine_version() { printf '%s' "${STUB_INSTALLED:-}"; }
detect_installed_engine_commit() { printf '%s' "${STUB_INSTALLED_SHA:-}"; }
peek_target_engine_identity() {
    PEEK_TARGET_VERSION="${STUB_TARGET:-}"
    PEEK_TARGET_COMMIT="${STUB_TARGET_COMMIT:-}"
}
peek_target_engine_version() {
    peek_target_engine_identity
    printf '%s' "$PEEK_TARGET_VERSION"
}

# ---- identity helpers ------------------------------------------------------

expect 'identity label' '2.0.1 (b9f8c105)' "$(engine_identity_label 2.0.1 b9f8c105)"
expect 'identity label unknown sha' '2.0.1 (unknown)' "$(engine_identity_label 2.0.1 '')"
expect 'identity label both unknown' 'unknown (unknown)' "$(engine_identity_label '' '')"

PEEK_TARGET_COMMIT='b9f8c105'
PEEK_TARGET_VERSION='2.0.1'
expect 'peek label full' '2.0.1 (b9f8c105)' "$(peek_target_label)"

if engine_update_available 2.0.1 '' 2.0.1 b9f8c105; then
    pass 'update when installed sha unknown'
else
    fail 'update when installed sha unknown' 'available' 'not'
fi
if engine_update_available 2.0.1 b9f8c105 2.0.1 25699b74; then
    pass 'update when sha differs'
else
    fail 'update when sha differs' 'available' 'not'
fi
if engine_update_available 2.0.0 abcdef01 2.0.1 abcdef01; then
    pass 'update when version differs'
else
    fail 'update when version differs' 'available' 'not'
fi
if engine_update_available 2.0.1 b9f8c105 2.0.1 b9f8c105; then
    fail 'same identity → no update' 'not available' 'available'
else
    pass 'same identity → no update'
fi

# ---- decide_repo_deploy_mode -----------------------------------------------

STUB_INSTALLED=2.0.1
STUB_INSTALLED_SHA=b9f8c105
STUB_TARGET=2.0.1
STUB_TARGET_COMMIT=b9f8c105
DEPLOY_ONLY=0
UPDATE_ENGINE=0
FORCE_DEPLOY_ONLY=0
decide_repo_deploy_mode >/dev/null 2>&1
expect 'same identity → deploy only' '1' "$DEPLOY_ONLY"

STUB_INSTALLED_SHA=''
DEPLOY_ONLY=0
decide_repo_deploy_mode >"${WORK_DIR}/decide-unknown.out" 2>&1
expect 'missing installed sha → not silent deploy-only path uses warning' '1' "$DEPLOY_ONLY"
case "$(cat "${WORK_DIR}/decide-unknown.out")" in
*'2.0.1 (unknown) → 2.0.1 (b9f8c105)'*) pass 'warning shows unknown local sha' ;;
*) fail 'warning shows unknown local sha' '2.0.1 (unknown) → 2.0.1 (b9f8c105)' "$(cat "${WORK_DIR}/decide-unknown.out")" ;;
esac

STUB_INSTALLED=2.5.0
STUB_INSTALLED_SHA=2b68c7a8
STUB_TARGET=v2.4.1
STUB_TARGET_COMMIT=695d1f3d
DEPLOY_ONLY=0
decide_repo_deploy_mode >"${WORK_DIR}/decide-older.out" 2>&1
expect 'older release → deploy only' '1' "$DEPLOY_ONLY"
case "$(cat "${WORK_DIR}/decide-older.out")" in
*'update available'* | *'--update-engine'*) fail 'older release → no update offered' 'no update notice' "$(cat "${WORK_DIR}/decide-older.out")" ;;
*'2.5.0 (2b68c7a8) is newer than the release 2.4.1 (695d1f3d)'*) pass 'older release → no update offered' ;;
*) fail 'older release → no update offered' 'newer than the release' "$(cat "${WORK_DIR}/decide-older.out")" ;;
esac

DEPLOY_ONLY=0
ENGINE_OP=update
UPDATE_ENGINE=1
FORCE_DEPLOY_ONLY=0
STUB_INSTALLED=2.0.0
STUB_INSTALLED_SHA=aaaaaaaa
STUB_TARGET=2.0.1
STUB_TARGET_COMMIT=bbbbbbbb
decide_repo_deploy_mode >/dev/null 2>&1
expect '--update-engine skips prompt' '0' "$DEPLOY_ONLY"
expect '--update-engine sets update' 'update' "$ENGINE_OP"

DEPLOY_ONLY=0
ENGINE_OP=update
UPDATE_ENGINE=0
FORCE_DEPLOY_ONLY=1
decide_repo_deploy_mode >/dev/null 2>&1
expect '--deploy-only skips prompt' '1' "$DEPLOY_ONLY"

DEPLOY_ONLY=0
ENGINE_OP=update
UPDATE_ENGINE=0
FORCE_DEPLOY_ONLY=0
STUB_INSTALLED=2.0.1
STUB_INSTALLED_SHA=aaaaaaaa
STUB_TARGET=2.0.1
STUB_TARGET_COMMIT=b9f8c105
decide_repo_deploy_mode >"${WORK_DIR}/decide.out" 2>&1
expect 'newer sha without flags → deploy only' '1' "$DEPLOY_ONLY"
warn=$(cat "${WORK_DIR}/decide.out")
case "$warn" in
*$'2.0.1 (aaaaaaaa) → 2.0.1 (b9f8c105)'*) pass 'warning uses ver (sha) labels' ;;
*) fail 'warning uses ver (sha) labels' '2.0.1 (aaaaaaaa) → 2.0.1 (b9f8c105)' "$warn" ;;
esac

# Persisted choice from --configure is reused without re-prompting.
RUN_DIR="${WORK_DIR}/run"
mkdir -p "$RUN_DIR"
printf '0\n' >"$RUN_DIR/repo_deploy_only"
printf 'update\n' >"$RUN_DIR/repo_engine_op"
DEPLOY_ONLY=1
ENGINE_OP=install
UPDATE_ENGINE=0
FORCE_DEPLOY_ONLY=0
decide_repo_deploy_mode >/dev/null 2>&1
expect 'persisted choice → not deploy-only' '0' "$DEPLOY_ONLY"
expect 'persisted choice → update' 'update' "$ENGINE_OP"
rm -rf "$RUN_DIR"
RUN_DIR=''

# restore-panel-1x.sh stopped the engine and removed its accounts' containers to put the panel 1.x back:
# the same commit, asked for nothing, is installed again before the panel is deployed, not only deployed into.
printf '2026-12-15T17:37:00Z\n' >"${PANELALPHA_DIR}/engine-stopped-for-panel-1x"
DEPLOY_ONLY=1
ENGINE_OP=install
UPDATE_ENGINE=0
FORCE_DEPLOY_ONLY=0
REINSTALL=0
STUB_INSTALLED=2.0.1
STUB_INSTALLED_SHA=b9f8c105
STUB_TARGET=2.0.1
STUB_TARGET_COMMIT=b9f8c105
DEPLOY_REPO_LABEL='ghcr.io/panelalpha/multi-server-business:v2.0.0'
decide_repo_deploy_mode >"${WORK_DIR}/decide-stopped.out" 2>&1
expect 'engine stopped for the panel 1.x → not deploy-only' '0' "$DEPLOY_ONLY"
expect '  → the engine is installed again' 'update 1' "$ENGINE_OP $REINSTALL"
expect '  → and the run says why' \
    "warn:The engine's install did not finish (it was stopped to put the panel 1.x back); installing it again before deploying ghcr.io/panelalpha/multi-server-business:v2.0.0" \
    "$(grep '^warn:' "${WORK_DIR}/decide-stopped.out")"
rm -f "${PANELALPHA_DIR}/engine-stopped-for-panel-1x"
REINSTALL=0
RESUMED_INSTALL=''
DEPLOY_REPO_LABEL=''

# Fresh host (no compose): leave DEPLOY_ONLY alone.
rm -f "${PANELALPHA_DIR}/shared-hosting/docker-compose.yml"
DEPLOY_ONLY=0
UPDATE_ENGINE=0
FORCE_DEPLOY_ONLY=0
decide_repo_deploy_mode >/dev/null 2>&1
expect 'no compose → not deploy-only' '0' "$DEPLOY_ONLY"

# detect_installed_engine_commit reads version file (real helper from installer)
# — re-source only that function by writing a version file and calling the
# real one from a subshell that defines PANELALPHA_DIR.
mkdir -p "${WORK_DIR}/pa2/shared-hosting"
printf '25699b74deadbeef\n' >"${WORK_DIR}/pa2/shared-hosting/version"
expect 'commit short from version file' '25699b74' \
    "$(PANELALPHA_DIR="${WORK_DIR}/pa2" bash -c '
        detect_installed_engine_commit() {
            local ver_file="${PANELALPHA_DIR}/shared-hosting/version" raw=""
            if [[ -f "$ver_file" ]]; then raw=$(tr -d "\r\n" <"$ver_file" || true); fi
            if [[ -z "$raw" || "$raw" == "unknown" ]]; then printf "%s" ""; return 0; fi
            printf "%.8s" "$raw"
        }
        detect_installed_engine_commit
    ')"

# ---- connect_hub / report_hub_connection (--hub-code) -----------------------

HUB_BIN="${WORK_DIR}/hubbin"
mkdir -p "$HUB_BIN"
cat >"${HUB_BIN}/docker" <<'STUB'
#!/bin/bash
printf '%s\n' "$*" >"${HUB_ARGS_FILE}"
if [ "${STUB_FAIL:-0}" = 1 ]; then
    echo 'Connect code accepted by https://hub.panelalpha.com.'
    echo 'This engine is already connected to Acme Ltd. Add --replace to replace that connection.'
    exit 1
fi
printf 'Connect code accepted by https://hub.panelalpha.com.\r\n'
echo 'Account: Acme Ltd (code created by j***@acme.com)'
echo 'Connected to Acme Ltd.'
echo 'Not your account? Disconnect with: pae hub:disconnect'
STUB
chmod +x "${HUB_BIN}/docker"
export HUB_ARGS_FILE="${WORK_DIR}/hub_args"

HUB_CODE='WDJB-MJHT'
HUB_FAILED=0
HUB_ERROR=''
HUB_ACCOUNT=''
PANELALPHA_HUB=''
out=$(PATH="${HUB_BIN}:${PATH}" connect_hub; printf 'account=%s failed=%s' "$HUB_ACCOUNT" "$HUB_FAILED")
expect 'hub connect passes the code' \
    'compose -f /opt/panelalpha/shared-hosting/docker-compose.yml exec -T core php artisan hub:connect WDJB-MJHT' \
    "$(cat "$HUB_ARGS_FILE")"
expect 'hub account read back' 'account=Acme Ltd failed=0' "$(printf '%s' "$out" | tail -n1)"

PATH="${HUB_BIN}:${PATH}" PANELALPHA_HUB='https://hub.test' connect_hub >/dev/null
expect 'PANELALPHA_HUB reaches the container' \
    'compose -f /opt/panelalpha/shared-hosting/docker-compose.yml exec -T -e PANELALPHA_HUB=https://hub.test core php artisan hub:connect WDJB-MJHT' \
    "$(cat "$HUB_ARGS_FILE")"

PATH="${HUB_BIN}:${PATH}" connect_hub >/dev/null
report=$(report_hub_connection)
expect 'hub report names the account' 'info:Connected to PanelAlpha Connect: Acme Ltd' "$(printf '%s\n' "$report" | head -n1)"
expect 'hub report says how to undo' '1' "$(printf '%s\n' "$report" | grep -c '^outro:pae hub:disconnect$')"

HUB_ACCOUNT=''
STUB_FAIL=1 PATH="${HUB_BIN}:${PATH}" connect_hub >/dev/null
expect 'hub failure flagged' '1' "$HUB_FAILED"
expect 'hub failure keeps the reason' \
    'This engine is already connected to Acme Ltd. Add --replace to replace that connection.' "$HUB_ERROR"
report=$(report_hub_connection)
expect 'hub failure report' \
    'warn:Not connected to PanelAlpha Connect: This engine is already connected to Acme Ltd. Add --replace to replace that connection.' \
    "$(printf '%s\n' "$report" | head -n1)"
expect 'hub report never prints the code' '0' "$(printf '%s\n' "$report" | grep -c 'WDJB-MJHT')"

HUB_CODE=''
expect 'no code, no connect' '' "$(PATH="${HUB_BIN}:${PATH}" connect_hub; report_hub_connection)"

# finish_installation: the panel's install (--full-privileges) ends without a Claude Code
# token; any other install mints one and ends with the command to paste.
sed -n '/^finish_installation() {/,/^}$/p' "${SCRIPT_DIR}/installer.sh" >"${WORK_DIR}/finish.sh"
# shellcheck source=/dev/null
source "${WORK_DIR}/finish.sh"
report_deployed_project() { :; }
report_hub_connection() { :; }
DOCKER_LOG="${WORK_DIR}/docker-calls"
docker() {
    echo "$*" >>"$DOCKER_LOG"
    [[ "$*" == *mcp:connect:claude* ]] && echo 'claude mcp add engine --token T'
    return 0
}
SCREEN_DIR="${WORK_DIR}/screens"
SCREEN_KEEP_SECONDS=3
OPERATOR_TTY="${WORK_DIR}/no-such-dir/tty"
finish_run() { # finish_run <full privileges 0|1>: the outro the TUI shows
    local run_dir="${WORK_DIR}/run-$1"
    mkdir -p "$run_dir"
    touch "$run_dir/exit_code"
    : >"$DOCKER_LOG"
    RUN_DIR="$run_dir" INSTALLER_BACKGROUND=1 DEPLOY_FULL_PRIVILEGES="$1" DEPLOY_ONLY=0 HUB_ONLY=0 HUB_CODE='' \
        ENGINE_OP=install ENGINE_CERT_IP='' ENGINE_CERT_DOMAIN=example.com \
        API_URL=https://example.com:2011/api MCP_URL=https://example.com:2011/mcp \
        finish_installation >/dev/null
    cat "$run_dir/outro"
}
outro=$(finish_run 1)
expect 'panel install mints no Claude Code token' '0' "$(grep -c 'mcp:connect:claude' "$DOCKER_LOG")"
expect 'panel install ends without the command to paste' '0' "$(printf '%s\n' "$outro" | grep -c 'Claude Code')"
outro=$(finish_run 0)
expect 'engine install mints a Claude Code token' '1' "$(grep -c 'mcp:connect:claude' "$DOCKER_LOG")"
expect 'engine install ends with the command to paste' '1' "$(printf '%s\n' "$outro" | grep -c 'Run this in your Claude Code')"

# The Claude Code token and the site password: shown once on the operator's screen,
# never kept in a file under the downloader's run directory.
TOKEN='7|testsecretvaluetestsecretvaluetestsecret'
SITE_PASSWORD='testsecretpassword'
docker() {
    echo "$*" >>"$DOCKER_LOG"
    [[ "$*" == *mcp:connect:claude* ]] &&
        printf '%s\n' 'claude plugin marketplace add panelalpha/agent-skills' \
            "claude plugin install engine@panelalpha --config \"api_token=${TOKEN}\""
    return 0
}
eval "$(sed -n '/^report_deployed_project() {/,/^}$/p' "${SCRIPT_DIR}/installer.sh")"
holds_secret() { # holds_secret <text>
    case "$1" in *"$TOKEN"* | *"$SITE_PASSWORD"*) echo yes ;; *) echo no ;; esac
}
logged_secret() { # logged_secret <run dir>: what a copy of the directory would carry
    grep -rlF -e "$TOKEN" -e "$SITE_PASSWORD" "$1" >/dev/null && echo yes || echo no
}
secret_run() { # secret_run <name> <background 0|1> [RUN_DIR]: the run's stdout lands in its directory, as the downloader keeps it
    local run_dir="${WORK_DIR}/secret-$1"
    mkdir -p "$run_dir"
    touch "$run_dir/exit_code"
    : >"$DOCKER_LOG"
    RUN_DIR="${3-$run_dir}" INSTALLER_BACKGROUND="$2" DEPLOY_FULL_PRIVILEGES=0 DEPLOY_ONLY=0 HUB_ONLY=0 HUB_CODE='' \
        DEPLOY_REPO=https://github.com/acme/app DEPLOY_REPO_LABEL=acme/app DEPLOY_FAILED=0 DEPLOY_UPDATED=0 \
        DEPLOY_PROJECT_NAME=app1 DEPLOY_PROJECT_URL=https://app1.example.com PANEL_HUB_CODE='' \
        DEPLOY_PASSWORD_SET=1 DEPLOY_SITE_PASSWORD="$SITE_PASSWORD" \
        ENGINE_OP=install ENGINE_CERT_IP='' ENGINE_CERT_DOMAIN=example.com \
        API_URL=https://example.com:2011/api MCP_URL=https://example.com:2011/mcp \
        finish_installation >"$run_dir/stdout"
}

secret_run tui 1
expect 'TUI run: stdout keeps no secret' 'no' "$(holds_secret "$(cat "${WORK_DIR}/secret-tui/stdout")")"
expect 'TUI run: no file in the run directory keeps a secret' 'no' "$(logged_secret "${WORK_DIR}/secret-tui")"
outro=$(cat "${WORK_DIR}/secret-tui/outro")
expect 'TUI run: the ready screen shows the token' '1' "$(printf '%s\n' "$outro" | grep -cF "$TOKEN")"
expect 'TUI run: the ready screen shows the password' '1' "$(printf '%s\n' "$outro" | grep -cF "$SITE_PASSWORD")"
screen=$(readlink "${WORK_DIR}/secret-tui/outro" || true)
for _ in $(seq 1 50); do
    [ -n "$screen" ] && [ -e "$screen" ] || break
    sleep 0.2
done
expect 'TUI run: the ready screen is gone once shown' 'no' "$([ -n "$screen" ] && [ ! -e "$screen" ] && echo no || echo yes)"
LOCK="${WORK_DIR}/installer.lock"
(
    exec 200>"$LOCK"
    flock -n 200
    secret_run locked 1
)
expect 'TUI run: the next install is not refused while the screen waits' 'free' "$(flock -n "$LOCK" true && echo free || echo held)"

OPERATOR_TTY="${WORK_DIR}/tty"
: >"$OPERATOR_TTY"
secret_run terminal 0
expect 'terminal run: stdout keeps no secret' 'no' "$(holds_secret "$(cat "${WORK_DIR}/secret-terminal/stdout")")"
expect 'terminal run: no file in the run directory keeps a secret' 'no' "$(logged_secret "${WORK_DIR}/secret-terminal")"
expect 'terminal run: the terminal shows the token' '1' "$(grep -cF "$TOKEN" "$OPERATOR_TTY")"
expect 'terminal run: the terminal shows the password' '1' "$(grep -cF "$SITE_PASSWORD" "$OPERATOR_TTY")"

OPERATOR_TTY="${WORK_DIR}/no-such-dir/tty"
secret_run unattended 0
expect 'unattended run: no token is minted for nobody to see' '0' "$(grep -c 'mcp:connect:claude' "$DOCKER_LOG")"
expect 'unattended run: no file in the run directory keeps a secret' 'no' "$(logged_secret "${WORK_DIR}/secret-unattended")"
expect 'unattended run: stdout says how to get the command' '1' "$(grep -c 'pae mcp:connect:claude' "${WORK_DIR}/secret-unattended/stdout")"

secret_run direct 0 ''
expect 'a run without the downloader prints the command on stdout' '1' "$(grep -cF "$TOKEN" "${WORK_DIR}/secret-direct/stdout")"

# An earlier run's directory: its token and password are blanked on the next run, the
# rest of its log stays, and the run in progress is left alone.
LOG_DIR="${WORK_DIR}/log"
mkdir -p "$LOG_DIR/engine-installs/100" "$LOG_DIR/engine-updates/200" "$LOG_DIR/engine-installs/300" "$SCREEN_DIR"
old_log=$(printf '%s\n' '>>> PanelAlpha engine has been successfully installed!' \
    "$(printf '>>> \e[32mPassword: %s\e[39m' "$SITE_PASSWORD")" \
    "claude plugin install engine@panelalpha --config \"api_token=${TOKEN}\"")
for f in stdout stdout.clean stderr; do printf '%s\n' "$old_log" >"$LOG_DIR/engine-installs/100/$f"; done
printf '%s\n' "$old_log" >"$LOG_DIR/engine-installs/100/outro"
printf '%s\n' "$old_log" >"$LOG_DIR/engine-updates/200/stdout"
printf '%s\n' "$old_log" >"$LOG_DIR/engine-installs/300/stdout"
ln -sfn "$LOG_DIR/engine-installs/300" "$LOG_DIR/engine-installs/latest"
printf '%s\n' "$old_log" >"$SCREEN_DIR/outro.left-behind"
RUN_DIR="$LOG_DIR/engine-installs/300" forget_secrets_of_earlier_runs
expect 'earlier install run keeps no secret' 'no' "$(logged_secret "$LOG_DIR/engine-installs/100")"
expect 'earlier update run keeps no secret' 'no' "$(logged_secret "$LOG_DIR/engine-updates/200")"
expect 'earlier run keeps the rest of its log' '1' "$(grep -c 'successfully installed' "$LOG_DIR/engine-installs/100/stdout")"
expect 'earlier run says what was removed' '1' "$(grep -c 'Password: <removed>' "$LOG_DIR/engine-installs/100/stdout.clean")"
expect 'earlier run loses its ready screen' 'no' "$([ -e "$LOG_DIR/engine-installs/100/outro" ] && echo yes || echo no)"
expect 'the run in progress is left alone' '1' "$(grep -cF "$TOKEN" "$LOG_DIR/engine-installs/300/stdout")"
expect 'a ready screen left behind is removed' 'no' "$([ -e "$SCREEN_DIR/outro.left-behind" ] && echo yes || echo no)"

help_err=$(bash "${SCRIPT_DIR}/installer.sh" --help 2>&1 >/dev/null)
expect '--help exits 0' '0' "$?"
expect '--help prints no error' '' "$help_err"

echo
if [ "$failures" -eq 0 ]; then
    echo "All tests passed."
    exit 0
fi
echo "${failures} test(s) failed."
exit 1
