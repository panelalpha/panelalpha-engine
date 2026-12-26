#!/usr/bin/env bash

export DEBIAN_FRONTEND=noninteractive
export NEEDRESTART_MODE=a

default_color='\e[39m'
red_color='\e[31m'
green_color='\e[32m'
yellow_color='\e[33m'

die() {
    exit_code=$?
    # exit_with_deploy_status passes the code of an install that finished.
    [ $# -eq 0 ] || exit_code=$1
    # A second signal must not cut a rollback short.
    trap '' HUP INT TERM
    if [[ ${exit_code} -ne 0 ]]; then
        echo -e "${yellow_color}${BASH_COMMAND} ${red_color}command failed with exit code ${yellow_color}${exit_code}${default_color}"
    fi
    ! declare -F rollback_engine_update >/dev/null || rollback_engine_update "$exit_code" || true
    ! declare -F resume_core_background >/dev/null || resume_core_background
    ! declare -F leave_engine_maintenance >/dev/null || leave_engine_maintenance
    ! declare -F start_core_tenant_network >/dev/null || start_core_tenant_network
    ! declare -F resume_broker_rotation >/dev/null || resume_broker_rotation
    ! declare -F rollback_migration >/dev/null || rollback_migration "$exit_code" || true
    ! declare -F rollback_import_1x >/dev/null || rollback_import_1x "$exit_code" || true
    ! declare -F record_run_outcome >/dev/null || record_run_outcome "$exit_code" || true
    ! declare -F finish_shell_run_record >/dev/null || finish_shell_run_record "$exit_code" || true
    ! declare -F send_update_status >/dev/null || send_update_status "$exit_code" || true
}

set -e
trap 'last_command=$current_command; current_command=$BASH_COMMAND' DEBUG
trap die EXIT
# Killed without these, the exit trap would see status 0 and take the run for a success.
trap 'exit 129' HUP
trap 'exit 130' INT
trap 'exit 143' TERM

# A caller's umask 077 (panelalpha-installer.sh sets one) would leave the whole tree
# root-only, and php-fpm (www-data) then answers every request "File not found".
umask 022

# N letters and digits, read from a bounded amount of /dev/urandom at a time. A pipe that reads /dev/urandom until
# its reader exits (cat /dev/urandom | tr | head) never ends where SIGPIPE is ignored, as under a systemd unit
# (IgnoreSIGPIPE=yes), which is how the Hub's worker runs this script.
random_alnum() { # [length]
    local want="${1:-32}" out=''
    while [ "${#out}" -lt "$want" ]; do
        out+=$(head -c 512 /dev/urandom | tr -dc 'a-zA-Z0-9')
    done
    printf '%s\n' "${out:0:$want}"
}

random-string() {
    random_alnum "${1:-32}"
}

# Empty means "not passed": resolved from PANELALPHA_ENGINE_VERSION env or defaults.
PANELALPHA_ENGINE_VERSION="${PANELALPHA_ENGINE_VERSION:-}"
# Accepted from get.* for ABI compatibility; unused (engine installs from git only).
PACKAGE_HOST=''
MONITORING_HOST="${PANELALPHA_MONITORING_HOST:-monitoring.panelalpha.com}"
STARTED_AT=$(date +%s || echo 0)
REF=""
# Git URL for the engine tree. Default is the public GitHub mirror. Credentials may
# be embedded (https://user:token@host/...). Empty is invalid — use get.panelalpha.com/engine.
if [ "${PANELALPHA_ENGINE_REPO+x}" = x ]; then
    ENGINE_REPO="${PANELALPHA_ENGINE_REPO}"
else
    ENGINE_REPO='https://github.com/panelalpha/engine.git'
fi
# A core run from the tree (--from-source) needs the vendor directory a clone lacks; composer install fills it, run by
# the core image's PHP. Composer itself is the one file (the phar) of this image.
COMPOSER_BIN_IMAGE='composer/composer:2.9-bin'
# The composer images earlier releases ran composer in; an update removes them.
RETIRED_COMPOSER_IMAGES=('ghcr.io/panelalpha/engine-composer:v2.3.1-20261119' 'panelalpha/engine-composer:local')
# The engine's core image, as prepare_engine_images made it current.
ENGINE_CORE_IMAGE=''
# Services the API, MCP and a first deploy do not need. A first install leaves them to start-optional-services.sh,
# which pulls and starts them in the background once the install has finished; an update brings them up to date with
# the rest.
OPTIONAL_SERVICES=(mail metrics ftp sftp sites-phpmyadmin lighthouse)
# The optional services this run leaves to the background, or none.
DEFERRED_SERVICES=()
# The panel release an --edition install falls back to when GHCR cannot say which release is the newest.
PANEL_IMAGE_TAG_DEFAULT='v2.0.0'
# Single files under the engine tree that this update replaced while a running container
# mounted them. A rollback of the update touches them so the services that mount them
# restart onto the copies it put back (restart_services_mounting_changed_files reads a
# file newer than the container).
ENGINE_MOUNTED_FILES_REPLACED=()

# composer <args> on a core tree, in the engine's core image: the PHP and the extensions core runs on, so composer's
# platform check is the real one, and no composer image of its own is pulled.
composer_in_core_image() { # <core image> <core dir> <composer args...>
    local image="$1" core="$2" bin id='' status=0
    shift 2
    bin=$(mktemp -d) || return 1
    if { docker image inspect "$COMPOSER_BIN_IMAGE" >/dev/null 2>&1 || docker pull -q "$COMPOSER_BIN_IMAGE" >/dev/null; } &&
        id=$(docker create "$COMPOSER_BIN_IMAGE" /composer) && docker cp "$id:/composer" "$bin/composer" >/dev/null 2>&1; then
        docker run --rm -e COMPOSER_ALLOW_SUPERUSER=1 -v "$core:/app" -v "$bin/composer:/usr/local/bin/composer:ro" \
            -w /app --entrypoint php "$image" /usr/local/bin/composer "$@" || status=$?
    else
        echo ">>> Could not take composer out of ${COMPOSER_BIN_IMAGE}" >&2
        status=1
    fi
    [ -z "$id" ] || docker rm -f "$id" >/dev/null 2>&1
    rm -rf "$bin"
    return "$status"
}

DEBUG_MODE=0
NO_LOCAL_IP=0
NO_DISK_SPACE_CHECK=0
ENABLE_NAT=0
# The name the engine is served on, and the name its certificate is issued for.
# Falls back to --hostname when that is a DNS name. Empty means the engine is
# served on its public IP address instead.
DOMAIN=''
CERT_EMAIL=''
# Monitoring / contact email from the TUI wrapper (--email). Not Let's Encrypt.
INSTALL_EMAIL=''
# Obtain nothing from Let's Encrypt during the install. --domain is still
# recorded, so `pae-artisan ssl:engine-cert:request` picks it up later.
NO_CERT_REQUEST=0
# Filled by request_certificates with the name the certificate was issued for.
ENGINE_CERT_DOMAIN=''
# The address the served certificate is for, when it is the IP one.
ENGINE_CERT_IP=''
# Empty means "not passed", so --in-container can fill only the gaps below,
# regardless of flag order.
INSTALL_SYSBOX=''
HARDEN=''
UPGRADE=''
# Filesystem quota on /home; PANELALPHA_QUOTA=0 in the environment also opts out.
QUOTA="${PANELALPHA_QUOTA:-}"
DIND_RUNTIME=''
DOCKER_NETWORK_MTU=''
# 1 when the command line names --dind-runtime / --mtu. The two values above get
# load-time defaults on every run, so only these say the operator asked for one.
ASKED_DIND_RUNTIME=0
ASKED_NETWORK_MTU=0
IN_CONTAINER=0
# 1 with --from-source: core runs the tree's core/ with its dev packages, not the code built into its image.
FROM_SOURCE=0
# Populated by the TUI wrapper (panelalpha-installer.sh). Empty = no progress UI.
RUN_DIR=''
# 1 when the wrapper keeps stdout in RUN_DIR and shows the operator only its ready screen (--background).
INSTALLER_BACKGROUND=0
# A secret reaches the operator here, never the run directory: the ready screen lives
# in tmpfs for SCREEN_KEEP_SECONDS after the run ends, a foreground run writes to the terminal.
SCREEN_DIR='/run/panelalpha/installer'
SCREEN_KEEP_SECONDS=60
OPERATOR_TTY='/dev/tty'
CONFIGURE_MODE=0
# install | update — set from --software-op or detected from an existing tree.
ENGINE_OP=''
# What the copy brought as shared-hosting/version, written only when the run finishes (commit_engine_version).
ENGINE_TARGET_VERSION=''
# The PHP webserver a fresh install starts with (--php-webserver): account (Apache in each account container, the
# default), apache, nginx, litespeed or openlitespeed. An update keeps the engine's own.
PHP_WEBSERVER=''
# The repository the one-liner was asked to put on this host (--repo), and how
# to clone it. Empty means an engine install with nothing deployed into it.
DEPLOY_REPO=''
DEPLOY_BRANCH=''
DEPLOY_GIT_TOKEN=''
# owner/repo, for the lines an operator reads. Filled from DEPLOY_REPO.
DEPLOY_REPO_LABEL=''
# 1 when an engine is already here: then --repo is a project to create through
# the CLI, not a reason to install the whole engine over the top of itself.
DEPLOY_ONLY=0
# Filled by deploy_repository from what `pae project:create` reports back.
DEPLOY_PROJECT_NAME=''
DEPLOY_PROJECT_URL=''
DEPLOY_FAILED=0
# 1 when project:create --update-existing found the project already deploying --repo and
# deployed it again instead of creating another (a second run of the same install).
DEPLOY_UPDATED=0
# The image IDs the panel's container ran before and after an update of an edition image (deploy_panel_image).
PANEL_IMAGE_BEFORE=''
PANEL_IMAGE_AFTER=''
# 1 once this run started deploying the panel (run_deploy_target), so the exit sends the panel's own
# install/update event beside the engine's. PANEL_DEPLOY_OP: install or update, as deploy_panel_image found the
# project; PANEL_FROM_IMAGE: the image reference the panel ran before an update.
PANEL_DEPLOY_RAN=0
PANEL_DEPLOY_OP=''
PANEL_FROM_IMAGE=''
# Short reason from a failed project:create (stderr/stdout), for logs + outro.
DEPLOY_ERROR=''
# Deployed, but the panel did not stay up (panel_health_problem): not "not deployed".
DEPLOY_UNHEALTHY=0
# What a deploy that finished with warnings said, for the outro.
DEPLOY_WARNING=''
# Why an earlier run's install was unfinished, when this run finished it; the outro says so.
RESUMED_INSTALL=''
# Site password for the --repo project. Empty + DEPLOY_NO_PASSWORD=0 → generate.
DEPLOY_SITE_PASSWORD=''
DEPLOY_NO_PASSWORD=0
# 1 after project:set-password succeeded (outro shows the password).
DEPLOY_PASSWORD_SET=0
# 1 when --full-privileges: the --repo project is trusted with this engine, like the panel.
DEPLOY_FULL_PRIVILEGES=0
# --env-var KEY=VALUE pairs for the --repo project; values may be secrets, never printed.
DEPLOY_ENV_VARS=()
# With --full-privileges the project is the panel: --hub-code is its Hub code, made for --email.
PANEL_HUB_EMAIL=''
# --key: the licence key an edition panel uses (PANELALPHA_LICENSE_KEY).
PANEL_LICENSE_KEY=''
PANEL_HUB_CODE=''
# 1 when --update-engine: update the engine instead of only deploying. At the
# running commit it stops (stop_if_update_is_pointless) unless --reinstall.
UPDATE_ENGINE=0
# 1 when --deploy-only: with --repo on an existing host, skip the engine update.
FORCE_DEPLOY_ONLY=0
# One-time code from Connect engine in PanelAlpha Connect (--hub-code). It is a
# credential while it lives: never log it or send it to monitoring.
HUB_CODE=''
# 1 when an engine is already here and --hub-code is all there is to do.
HUB_ONLY=0
HUB_FAILED=0
HUB_ERROR=''
HUB_ACCOUNT=''
# An update installs only a newer release than the running one; these let it
# install an older one, or the running one again.
ALLOW_DOWNGRADE="${PANELALPHA_ALLOW_DOWNGRADE:-0}"
REINSTALL="${PANELALPHA_REINSTALL:-0}"
# 1 once the files an update replaces are saved: a failure after that puts them back.
ENGINE_SNAPSHOT_ARMED=0
# What a rollback after a failure achieved, for the run's record.
ENGINE_ROLLBACK=''
# 1 when a host still on Engine 1.0 may be moved to this release (--migrate-v1, or PANELALPHA_MIGRATE_V1=1):
# its data is exported, Engine 1.0 is set aside for a rollback, and this release is installed fresh.
MIGRATE_V1="${PANELALPHA_MIGRATE_V1:-0}"
# The move's tools, its export of Engine 1.0, and the before/after reports.
MIGRATION_DIR='/opt/panelalpha/migration'
# 1 from the export until the import has finished: a failure in between puts Engine 1.0 back.
MIGRATION_ARMED=0
# --import-1x SOURCE: load a PanelAlpha panel 1.x into the panel (--edition or --repo) once it is deployed. SOURCE is
# `local` (the old panel is on this host), [user@]host (its host, over SSH), or an export-panel-1x.sh archive.
IMPORT_1X="${PANELALPHA_IMPORT_1X:-}"
# 1 from stopping the old panel until its data is in the new one: a failure in between starts it again.
IMPORT_1X_ARMED=0
# The import's own summary, or why it did not happen, for the closing lines.
IMPORT_1X_RESULT=''
IMPORT_1X_NOTES=''
ENGINE_ROLLBACK_RESULT=''
# Set when an update stays on the running version but moves to another commit of it, for the run's record.
UPDATE_NOTE=''
# Set by the download when the target commit is an ancestor of the running one.
TARGET_BEHIND_RUNNING=0
IF_MISSING=0
PREPARE_IMAGE=0
UPDATE_ON_FIRST_BOOT=0
SEAL_IMAGE=0
FIRST_BOOT=0
PREPARED_IMAGE_DIR="${PANELALPHA_PREPARED_IMAGE_DIR:-/opt/panelalpha/image}"
SETUP_FILE="${PANELALPHA_SETUP_FILE:-/root/panelalpha-setup.txt}"
PANEL_SETUP_TOKEN=''

# --- edition image source (the engine-hosted PanelAlpha panel) ---------------
# An alternative to --repo: instead of cloning and building a git tree, deploy a
# prebuilt panel edition image as a compose project and make it this engine's own
# full-privileges system project (the self-project). --edition names a published
# edition; --image/--image-tag override the image reference it maps to.
DEPLOY_EDITION=''
DEPLOY_IMAGE=''
DEPLOY_IMAGE_TAG=''
# 1 when the installer picked the tag itself (2 when GHCR could not be read and it took its default): an update then
# never moves the panel to an older release.
PANEL_IMAGE_TAG_AUTO=0
# The self-project's account name. Fixed so a second run updates the one panel
# rather than adding another.
PANEL_PROJECT='panel'
# The panel's own public URL (https://panel.example). Its host becomes the main
# domain; the value becomes APP_URL in the container (https → redirect + HSTS).
PANEL_URL=''
# An extra hostname for the paid editions' Admin Area SPA (community ships none),
# from --admin-host only.
PANEL_ADMIN_HOST=''
# --no-admin-host: no Admin Area hostname and no Admin Area port.
PANEL_NO_ADMIN=0
# The port the paid editions' Admin Area answers on at the panel's own host, as
# in PanelAlpha 1.X (https://<host>:8443). --admin-port changes it; '-'
# (--no-admin-port) leaves the Admin Area at <panel URL>/admin/ only.
PANEL_ADMIN_PORT_DEFAULT=8443
PANEL_ADMIN_PORT=''
# 1 once this host answers the Admin Area on PANEL_ADMIN_PORT.
PANEL_ADMIN_PORT_OPEN=0
# The panel host and the project's main domain. Settled from the URL in
# resolve_edition_source when one is given; otherwise left empty and read back
# from the engine at deploy time (no URL is required -- the engine allocates the
# project <panel>.<ip>.panelalpha.direct). Never the engine's own DOMAIN.
PANEL_HOST=''
PANEL_DOMAIN=''
# X-Forwarded-For is trusted only from these; the engine reaches the container
# over a private/loopback hop, so the default trusts those. Overridable.
PANEL_TRUSTED_PROXIES="${PANELALPHA_TRUSTED_FRONT_PROXIES:-127.0.0.1/32,10.0.0.0/8,172.16.0.0/12,192.168.0.0/16}"
# The label an operator reads for whatever is being deployed (repo or image).
DEPLOY_TARGET_LABEL=''

usage() {
    cat <<'USAGE'
Usage: bash installer.sh [options]

  -v, --version REF        git ref (default: main)
      --reinstall          on an update, install the target even when it is
                           the running release, and redeploy a panel already
                           at its image (or PANELALPHA_REINSTALL=1)
      --allow-downgrade    on an update, install the target even when it is
                           older than the running release (or
                           PANELALPHA_ALLOW_DOWNGRADE=1). Without either an
                           update of an engine already at the target changes
                           nothing, and an older target is refused.
      --migrate-v1         on a host still on Engine 1.0, move it to this
                           release: its accounts, domains, databases,
                           certificates, crontabs and webserver are carried
                           into a fresh install, and Engine 1.0 is kept to go
                           back to (/opt/panelalpha/migration/bin/rollback-v1.sh,
                           also run on its own if the move fails). Sites are
                           down for the move, about 5-10 minutes
                           (or PANELALPHA_MIGRATE_V1=1)
      --import-1x SOURCE   with --edition, or --repo and --full-privileges (the panel), load
                           a PanelAlpha panel 1.x into it once it is deployed:
                           its admins, users, plans, services, projects and
                           settings. SOURCE is `local` when the old panel is on
                           this host (it is set aside before the install),
                           [user@]host to export it there over SSH (this host's
                           root needs key access), or an export made by
                           scripts/migrate-v1/export-panel-1x.sh. The old panel
                           is stopped, not removed, and is started again if
                           anything fails (or PANELALPHA_IMPORT_1X=SOURCE)
  -host, --hostname HOST   hostname to install under
      --domain FQDN        serve the engine on your own name. Point an A
                           record at this host first; the certificate is
                           requested for it during the install. Without one
                           the engine is served on its public IP address.
                           (--hostname counts when it is a DNS name.)
      --no-cert-request    obtain nothing from Let's Encrypt during the
                           install and stay on the self-signed certificate.
                           --domain is still recorded, so
                           `pae-artisan ssl:engine-cert:request` requests it
                           later -- for when DNS is not pointing here yet.
      --cert-email ADDR    Let's Encrypt account email (expiry warnings)
      --email ADDR         Contact/monitoring email (settings:set email)
      --ref CODE           Optional reference code
      --repo REPO          deploy a repository once the engine is up: a clone
                           URL, host/owner/repo, or a bare owner/repo, which
                           means GitHub unless the engine's default_git_host
                           setting says otherwise. The project name and the
                           domain are generated. Where an engine is already
                           installed, a newer product version prompts whether
                           to update the engine and deploy, or only deploy;
                           when already current, only the project is created.
      --branch REF         branch, tag or commit for --repo
      --git-token TOKEN    HTTPS access token for a private --repo
      --password PASS      site password for the --repo project (default: generate
                           an alphanumeric password and print it with the URL)
      --no-password        do not set a site password on the --repo project
      --full-privileges    trust the --repo project with this engine: an Engine
                           API and MCP token with full privileges, the server's own name
                           and public ports, and once it is live a system
                           project: hidden from every other API token, and
                           protected (for a panel that manages the engine).
                           The project is taken to be the PanelAlpha panel:
                           its owner creates the admin in the panel's setup
                           wizard (--email does not make one); --hub-code goes
                           to the panel (not to the engine), with --email, the
                           address the code was made for; and no site password
                           is set unless --password is given
      --env-var KEY=VALUE  environment variable for the --repo project
                           (repeatable); the value is never printed
      --update-engine      update the engine, deploying --repo/--edition after it.
                           At the running commit it says so and changes nothing;
                           --reinstall runs the update again
      --deploy-only        with --repo on an existing install, create the project
                           only (skip the engine update; set by the TUI preflight)
      --hub-code CODE      connect the engine to PanelAlpha Connect once it is up,
                           with the code from Connect engine in Connect. Where an
                           engine is already installed it is only connected; add
                           --update-engine to update it first.
      --edition NAME       deploy a prebuilt PanelAlpha panel edition image as
                           this engine's own full-privileges self-project (the
                           engine-hosted panel) instead of a --repo. One of
                           single-server-community, single-server-pro,
                           single-server-business, multi-server-business. Maps to
                           ghcr.io/panelalpha/NAME unless --image overrides it.
                           Implies --full-privileges. Paid editions also get the
                           Admin Area on https://<panel host>:8443.
      --allow-edition-change
                           accepted for older callers. Another edition over a
                           running panel always goes ahead; the run says whether
                           the panel is upgraded or downgraded.
      --image REF          image repository to deploy (overrides the edition's
                           default), e.g. ghcr.io/panelalpha/single-server-pro
      --image-tag TAG      image tag to deploy. Default with --edition: the newest
                           vX.Y.Z release of the edition's image on GHCR (the
                           release this installer ships with when GHCR cannot be
                           read); an update keeps a newer release it runs.
                           develop and other non-release tags pull the
                           development images
      --panel-url URL      the panel's own public URL, e.g. https://panel.me.
                           Its host is the main domain; the value is APP_URL in
                           the container. Falls back to --domain / --hostname.
                           Optional: with none the panel answers on this host's
                           own address, https://<public IP>, as in 1.X.
                           With --import-1x local it keeps the old panel's domain.
      --key KEY            licence key for a paid edition (from PanelAlpha); the
                           panel uses that licence from its first start
      --admin-port PORT    port the Admin Area answers on at the panel host
                           (paid editions); default 8443, as in PanelAlpha 1.X.
      --no-admin-port      no Admin Area port; it stays at <panel URL>/admin/
      --admin-host HOST    also serve the Admin Area at its own hostname
      --no-admin-host      neither an Admin Area hostname nor port
      --trusted-front-proxies CIDRS  comma-separated CIDRs the panel trusts for
                           X-Forwarded-For (default: loopback + private ranges)
      --panel-project NAME self-project account name (default: panel)
      --php-webserver NAME what serves PHP sites behind nginx-proxy on a fresh
                           install: account (Apache in each account container,
                           the default), apache, nginx, litespeed or
                           openlitespeed (one shared webserver). LiteSpeed starts
                           on its trial. An update keeps the engine's own; switch
                           it later with webserver.sh --php-webserver NAME.
  -p, --package-host HOST  accepted for get.* compatibility; ignored
      --monitoring-host H  monitoring host for install status (default: monitoring.panelalpha.com)
  -d, --debug              set -x
      --no-local-ip        resolve the public IP when the default route is private
      --enable-nat         build the NAT mapping after migrating
      --configure          TUI preflight only (exit 0); used by the wrapper
                           before the update-vs-deploy prompt (probes --repo)
      --run-dir DIR        write progress/step files for the TUI wrapper

Environment:
  PANELALPHA_ENGINE_REPO      git clone URL (default: https://github.com/panelalpha/engine.git)
  PANELALPHA_ENGINE_VERSION   branch/tag/commit (default: main when using git)
  PANELALPHA_MONITORING_HOST  monitoring hostname (same as --monitoring-host)
  PANELALPHA_HUB              PanelAlpha Connect URL for --hub-code (default: https://hub.panelalpha.com)

Working on the engine:

      --from-source        run core from the engine tree's core/, with
                           composer's dev packages, in the engine-core-dev
                           image (xdebug, composer) instead of the code built
                           into engine-core; an edit under core/ is live on the
                           next request. The image is pulled or built again
                           only when its Dockerfile changes, not with core's
                           code.
                           Kept by every later update (CORE_CODE=source in
                           .env); remove that line to go back to the image.

Building a VM image:

      --prepare-image      install everything a later install needs on a fresh
                           host and stop: packages, Docker, Sysbox, the firewall,
                           every engine and stock image, the base images, and with
                           --edition the panel's image. No certificate, no panel,
                           nothing running at the end; the secrets the run made
                           are throwaway and --seal removes them
      --update-on-first-boot
                           with --prepare-image: every server started from the
                           image updates its engine to the newest release once
                           its first boot has set it up. A server's
                           PANELALPHA_UPDATE_ENGINE=0|1 in
                           /etc/panelalpha/first-boot.env overrides it
      --seal               remove everything unique to this host (secrets, keys,
                           certificates, logs, history, machine-id) and leave it
                           ready to snapshot: the last step of an image build. On
                           its own it seals a host prepared earlier
      --first-boot         on a clone of a prepared image: make this host's
                           secrets, address and certificates and deploy the panel
                           the image holds, without downloading anything. Run once
                           by panelalpha-first-boot.service
      --if-missing         do nothing when an engine is already installed (for
                           cloud-init user data that runs on every boot)

Installing into a container (CI, dev):

      --in-container       shorthand for a host that is itself a container:
                           --no-sysbox --no-hardening --dind-runtime privileged
                           --mtu 1400. Individual flags still win.
      --no-sysbox          do not install the Sysbox runtime
      --no-hardening       skip sysctl, monit and the firewall (ufw, fail2ban)
      --no-upgrade         skip 'apt-get upgrade' and 'apt-get autoremove'
      --no-quota           leave filesystem quota off; project disk and inode
                           limits are then recorded but not enforced
      --no-disk-space-check  skip the free-disk check (20G install, 15G update)
      --dind-runtime VALUE DIND_RUNTIME for .env-core: sysbox-runc or privileged
      --mtu VALUE          MTU for pash-default-network (default 1500)
USAGE
    exit 0
}

while true; do
    case "$1" in
    -v | --version)
        PANELALPHA_ENGINE_VERSION="$2"
        shift
        shift
        ;;
    --version=*)
        PANELALPHA_ENGINE_VERSION="${1#*=}"
        shift
        ;;
    -d | --debug)
        DEBUG_MODE=1
        shift
        ;;
    -host | --hostname)
        PANELALPHA_HOST="$2"
        shift
        shift
        ;;
    -p | --package-host)
        PACKAGE_HOST="$2"
        shift
        shift
        ;;
    --package-host=*)
        PACKAGE_HOST="${1#*=}"
        shift
        ;;
    --monitoring-host)
        MONITORING_HOST="$2"
        shift
        shift
        ;;
    --monitoring-host=*)
        MONITORING_HOST="${1#*=}"
        shift
        ;;
    # --cert-domain was the old spelling, from when the name was only about
    # the certificate. It still answers, so nothing scripted against it breaks.
    --domain | --cert-domain)
        DOMAIN="$2"
        shift
        shift
        ;;
    --cert-email)
        CERT_EMAIL="$2"
        shift
        shift
        ;;
    --cert-email=*)
        CERT_EMAIL="${1#*=}"
        shift
        ;;
    --email)
        INSTALL_EMAIL="$2"
        shift
        shift
        ;;
    --email=*)
        INSTALL_EMAIL="${1#*=}"
        shift
        ;;
    --ref)
        REF="$2"
        shift
        shift
        ;;
    --ref=*)
        REF="${1#*=}"
        shift
        ;;
    --repo)
        DEPLOY_REPO="$2"
        shift
        shift
        ;;
    --repo=*)
        DEPLOY_REPO="${1#*=}"
        shift
        ;;
    --branch)
        DEPLOY_BRANCH="$2"
        shift
        shift
        ;;
    --branch=*)
        DEPLOY_BRANCH="${1#*=}"
        shift
        ;;
    --git-token)
        DEPLOY_GIT_TOKEN="$2"
        shift
        shift
        ;;
    --git-token=*)
        DEPLOY_GIT_TOKEN="${1#*=}"
        shift
        ;;
    --edition)
        DEPLOY_EDITION="$2"
        shift
        shift
        ;;
    --edition=*)
        DEPLOY_EDITION="${1#*=}"
        shift
        ;;
    --allow-edition-change)
        # Older callers pass it; an edition change always goes ahead (announce_edition_change).
        shift
        ;;
    --image)
        DEPLOY_IMAGE="$2"
        shift
        shift
        ;;
    --image=*)
        DEPLOY_IMAGE="${1#*=}"
        shift
        ;;
    --image-tag)
        DEPLOY_IMAGE_TAG="$2"
        shift
        shift
        ;;
    --image-tag=*)
        DEPLOY_IMAGE_TAG="${1#*=}"
        shift
        ;;
    --panel-url)
        PANEL_URL="$2"
        shift
        shift
        ;;
    --panel-url=*)
        PANEL_URL="${1#*=}"
        shift
        ;;
    --admin-host)
        PANEL_ADMIN_HOST="$2"
        shift
        shift
        ;;
    --admin-host=*)
        PANEL_ADMIN_HOST="${1#*=}"
        shift
        ;;
    --no-admin-host)
        PANEL_ADMIN_HOST='-'
        shift
        ;;
    --admin-port)
        PANEL_ADMIN_PORT="$2"
        shift
        shift
        ;;
    --admin-port=*)
        PANEL_ADMIN_PORT="${1#*=}"
        shift
        ;;
    --no-admin-port)
        PANEL_ADMIN_PORT='-'
        shift
        ;;
    --trusted-front-proxies)
        PANEL_TRUSTED_PROXIES="$2"
        shift
        shift
        ;;
    --trusted-front-proxies=*)
        PANEL_TRUSTED_PROXIES="${1#*=}"
        shift
        ;;
    --panel-project)
        PANEL_PROJECT="$2"
        shift
        shift
        ;;
    --panel-project=*)
        PANEL_PROJECT="${1#*=}"
        shift
        ;;
    --password)
        DEPLOY_SITE_PASSWORD="$2"
        shift
        shift
        ;;
    --password=*)
        DEPLOY_SITE_PASSWORD="${1#*=}"
        shift
        ;;
    --no-password)
        DEPLOY_NO_PASSWORD=1
        shift
        ;;
    --full-privileges)
        DEPLOY_FULL_PRIVILEGES=1
        shift
        ;;
    --env-var)
        DEPLOY_ENV_VARS+=("$2")
        shift
        shift
        ;;
    --env-var=*)
        DEPLOY_ENV_VARS+=("${1#*=}")
        shift
        ;;
    --update-engine)
        UPDATE_ENGINE=1
        shift
        ;;
    --deploy-only)
        FORCE_DEPLOY_ONLY=1
        shift
        ;;
    --hub-code)
        HUB_CODE="$2"
        shift
        shift
        ;;
    --key)
        PANEL_LICENSE_KEY="$2"
        shift
        shift
        ;;
    --key=*)
        PANEL_LICENSE_KEY="${1#*=}"
        shift
        ;;
    --hub-code=*)
        HUB_CODE="${1#*=}"
        shift
        ;;
    --no-cert-request)
        NO_CERT_REQUEST=1
        shift
        ;;
    --no-local-ip)
        NO_LOCAL_IP=1
        shift
        ;;
    --enable-nat)
        ENABLE_NAT=1
        shift
        ;;
    --in-container)
        IN_CONTAINER=1
        shift
        ;;
    --no-sysbox)
        INSTALL_SYSBOX=0
        shift
        ;;
    --no-hardening)
        HARDEN=0
        shift
        ;;
    --no-upgrade)
        UPGRADE=0
        shift
        ;;
    --no-quota)
        QUOTA=0
        shift
        ;;
    --from-source)
        FROM_SOURCE=1
        shift
        ;;
    --php-webserver)
        PHP_WEBSERVER="${2:-}"
        shift
        shift
        ;;
    --php-webserver=*)
        PHP_WEBSERVER="${1#*=}"
        shift
        ;;
    --no-disk-space-check)
        NO_DISK_SPACE_CHECK=1
        shift
        ;;
    --dind-runtime)
        DIND_RUNTIME="$2"
        ASKED_DIND_RUNTIME=1
        shift
        shift
        ;;
    --mtu)
        DOCKER_NETWORK_MTU="$2"
        ASKED_NETWORK_MTU=1
        shift
        shift
        ;;
    --configure)
        CONFIGURE_MODE=1
        shift
        ;;
    --run-dir)
        RUN_DIR="$2"
        shift
        shift
        ;;
    --run-dir=*)
        RUN_DIR="${1#*=}"
        shift
        ;;
    --software-op)
        ENGINE_OP="$2"
        shift
        shift
        ;;
    --software-op=*)
        ENGINE_OP="${1#*=}"
        shift
        ;;
    # Flags forwarded by the TUI wrapper — accept and ignore.
    --software | --entry | --self-update-url | --get-base)
        shift
        shift
        ;;
    --background)
        INSTALLER_BACKGROUND=1
        shift
        ;;
    --software=* | --entry=* | --self-update-url=* | --get-base=* | --no-tui | --no-self-update | --no-script-update | --attach | --ask-email)
        shift
        ;;
    --reinstall)
        REINSTALL=1
        shift
        ;;
    --allow-downgrade)
        ALLOW_DOWNGRADE=1
        shift
        ;;
    --migrate-v1)
        MIGRATE_V1=1
        shift
        ;;
    --import-1x)
        IMPORT_1X="${2:-}"
        shift
        shift
        ;;
    --import-1x=*)
        IMPORT_1X="${1#*=}"
        shift
        ;;
    --if-missing)
        IF_MISSING=1
        shift
        ;;
    --prepare-image)
        PREPARE_IMAGE=1
        shift
        ;;
    --seal)
        SEAL_IMAGE=1
        shift
        ;;
    --update-on-first-boot)
        UPDATE_ON_FIRST_BOOT=1
        shift
        ;;
    --first-boot)
        FIRST_BOOT=1
        shift
        ;;
    -h | --help)
        usage
        ;;
    --)
        shift
        break
        ;;
    "") break ;;
    -*)
        echo "Unknown option: $1" >&2
        trap - EXIT  # the EXIT trap would also report the failing command
        exit 1
        ;;
    *) break ;;
    esac
done

case "$PHP_WEBSERVER" in
'' | account | apache | nginx | litespeed | openlitespeed) ;;
nginx-proxy) PHP_WEBSERVER=account ;;
*)
    echo "Unknown --php-webserver '$PHP_WEBSERVER': use account, apache, nginx, litespeed or openlitespeed" >&2
    trap - EXIT
    exit 1
    ;;
esac

# An IPv4 or IPv6 address rather than a name. Defined above resolve_edition_source,
# which runs at the top level (bash knows a function only once its definition has run).
is_ip_address() { # <host>
    case "$1" in
    *:*) return 0 ;;
    *[!0-9.]* | '') return 1 ;;
    *) return 0 ;;
    esac
}

# The public address a cloud's metadata service gives this host (public-address.sh --cloud); fails off a known cloud.
cloud_public_ipv4() {
    local script="${PANELALPHA_DIR:-/opt/panelalpha}/shared-hosting/scripts/public-address.sh"
    [ -f "$script" ] || return 1
    bash "$script" --cloud 2>/dev/null
}

# The source address of the default IPv6 route. Never a link-local one: no webserver can listen on it.
route_source_ipv6() {
    ip route get to 2001:db8:: 2>/dev/null | sed -nE 's/.* src ([0-9a-f:]+).*/\1/p' | sed -E '1!d; /^fe[89ab]/d'
}

# The source address of the default route.
route_source_ipv4() {
    ip route get 8.8.8.8 2>/dev/null | sed -n '/src/{s/.*src *\([^ ]*\).*/\1/p;q}'
}

# The address the internet sees this host as; fails when icanhazip.com does not answer within 10 seconds.
public_ipv4() {
    local seen
    seen=$(curl --proto '=https' -s4 --max-time 10 https://icanhazip.com 2>/dev/null) || return 1
    seen=${seen//[[:space:]]/}
    [ -n "$seen" ] || return 1
    printf '%s' "$seen"
}

# HOST_IPV4: the address a cloud's metadata service gives, else the default route's source, or with --no-local-ip behind a private one, the address the internet sees.
# With 'warn', a public address that cannot be read keeps the route's source and only warns.
resolve_host_ipv4() { # [warn]
    local route
    HOST_IPV4=$(cloud_public_ipv4) && [ -n "$HOST_IPV4" ] && return 0
    route=$(route_source_ipv4)
    HOST_IPV4=$route
    ipcalc "$HOST_IPV4" | grep -q 'Private Internet' && [ "$NO_LOCAL_IP" = 1 ] || return 0
    HOST_IPV4=$(public_ipv4) && return 0
    HOST_IPV4=$route
    [ "${1:-}" = warn ] ||
        echo_error "Could not read this host's public address from icanhazip.com, which --no-local-ip needs"
    echo_warning "Could not read this host's public address from icanhazip.com; using ${route} for this run"
}

# An update, or an engine whose .env-core already holds APP_URL, has its address and does not stop on the lookup.
engine_has_address() {
    [ "${ENGINE_OP:-}" = update ] || grep -q '^APP_URL=.' /opt/panelalpha/shared-hosting/.env-core 2>/dev/null
}

CLOUDFLARE_RANGE_FILES=(nginx nginx-proxy apache)

# A clone takes the ranges the image was prepared with instead of downloading them again: --seal empties
# webserver-config, so --prepare-image keeps a copy beside the release. An update refreshes them.
cloudflare_address_ranges() {
    local kept="${PREPARED_IMAGE_DIR}/cloudflare" web="${PANELALPHA_DIR}/shared-hosting/webserver-config" f
    if [ "${FIRST_BOOT:-0}" = 1 ] && [ -s "$kept/nginx.conf" ]; then
        echo_info "Using the Cloudflare address ranges this image was prepared with"
        for f in "${CLOUDFLARE_RANGE_FILES[@]}"; do
            [ ! -s "$kept/$f.conf" ] || { mkdir -p "$web/$f" && cp -f "$kept/$f.conf" "$web/$f/cloudflare-realip.conf"; }
        done
        return 0
    fi
    echo_info "Fetching Cloudflare's address ranges"
    bash "${PANELALPHA_DIR}/shared-hosting/scripts/update-cloudflare-ips.sh" || true
    [ "${PREPARE_IMAGE:-0}" = 1 ] || return 0
    mkdir -p "$kept"
    for f in "${CLOUDFLARE_RANGE_FILES[@]}"; do
        [ ! -s "$web/$f/cloudflare-realip.conf" ] || cp -f "$web/$f/cloudflare-realip.conf" "$kept/$f.conf"
    done
}

prepared_image_file() {
    printf '%s' "${PREPARED_IMAGE_DIR}/prepared.env"
}

# A host made by --prepare-image whose first boot has not run yet.
prepared_image_waiting() {
    [ -f "$(prepared_image_file)" ]
}

prepared_image_value() { # <key>
    sed -n "s/^$1=//p" "$(prepared_image_file)" 2>/dev/null | tail -n 1
}

# The first boot deploys the panel the image was prepared with, and keeps its choices, unless told otherwise.
load_prepared_image_choices() {
    prepared_image_waiting || return 0
    if [ -z "$DEPLOY_EDITION$DEPLOY_IMAGE$DEPLOY_REPO" ]; then
        DEPLOY_EDITION=$(prepared_image_value EDITION)
        DEPLOY_IMAGE=$(prepared_image_value IMAGE)
        DEPLOY_IMAGE_TAG=$(prepared_image_value IMAGE_TAG)
    fi
    [ -n "$PHP_WEBSERVER" ] || PHP_WEBSERVER=$(prepared_image_value PHP_WEBSERVER)
    [ -n "$DIND_RUNTIME" ] || DIND_RUNTIME=$(prepared_image_value DIND_RUNTIME)
    [ -n "$DOCKER_NETWORK_MTU" ] || DOCKER_NETWORK_MTU=$(prepared_image_value MTU)
    [ -n "$INSTALL_SYSBOX" ] || INSTALL_SYSBOX=$(prepared_image_value INSTALL_SYSBOX)
    [ -n "$HARDEN" ] || HARDEN=$(prepared_image_value HARDEN)
    return 0
}

image_mode_flags_conflict() {
    if [ "${PREPARE_IMAGE:-0}" = 1 ] && [ "${FIRST_BOOT:-0}" = 1 ]; then
        echo "--prepare-image builds the image and --first-boot runs on its clones: use one."
    elif [ "${PREPARE_IMAGE:-0}" = 1 ] && [ -n "$DEPLOY_REPO$HUB_CODE$IMPORT_1X" ]; then
        echo "--prepare-image deploys nothing and connects nothing: leave out --repo, --hub-code and --import-1x."
    elif [ "${PREPARE_IMAGE:-0}" = 1 ] && [ "$MIGRATE_V1$DEPLOY_ONLY$UPDATE_ENGINE" != 000 ]; then
        echo "--prepare-image needs a fresh host: leave out --migrate-v1, --deploy-only and --update-engine."
    elif [ "${SEAL_IMAGE:-0}" = 1 ] && [ "${FIRST_BOOT:-0}" = 1 ]; then
        echo "--seal ends an image build; --first-boot runs on its clones."
    elif [ "${UPDATE_ON_FIRST_BOOT:-0}" = 1 ] && [ "${PREPARE_IMAGE:-0}" != 1 ]; then
        echo "--update-on-first-boot is a choice of an image build: give it with --prepare-image."
    fi
}

# --prepare-image obtains no certificate: a clone has another address and its own name.
settle_image_mode_flags() {
    local conflict
    conflict=$(image_mode_flags_conflict)
    if [ -n "$conflict" ]; then
        echo "$conflict" >&2
        return 1
    fi
    if [ "${PREPARE_IMAGE:-0}" = 1 ]; then
        NO_CERT_REQUEST=1
    fi
    if [ "${FIRST_BOOT:-0}" = 1 ]; then
        UPGRADE=0
        load_prepared_image_choices
    fi
    return 0
}

# Every tag of a public GHCR repository (panelalpha/single-server-pro), one per line. The
# registry pages the list and wants an anonymous token even for public images.
ghcr_tags() { # <repository path>
    command -v curl >/dev/null 2>&1 || return 1
    local token url next headers body
    token=$(curl -fsS --max-time 10 "https://ghcr.io/token?scope=repository:$1:pull" 2>/dev/null |
        sed -n 's/.*"token" *: *"\([^"]*\)".*/\1/p') || return 1
    [ -n "$token" ] || return 1
    headers=$(mktemp) || return 1
    url="https://ghcr.io/v2/$1/tags/list?n=1000"
    while [ -n "$url" ]; do
        if ! body=$(curl -fsS --max-time 10 -D "$headers" -H "Authorization: Bearer ${token}" "$url" 2>/dev/null); then
            rm -f "$headers"
            return 1
        fi
        printf '%s\n' "$body" | sed -n 's/.*"tags" *: *\[\([^]]*\)\].*/\1/p' | tr ',' '\n' | tr -d '" '
        next=$(tr -d '\r' <"$headers" | sed -n 's/^[Ll]ink: *<\([^>]*\)>.*rel="next".*/\1/p' | head -n 1)
        case "$next" in
        '') url='' ;;
        http*) url="$next" ;;
        *) url="https://ghcr.io${next}" ;;
        esac
    done
    rm -f "$headers"
}

# The newest stable release tag (v2.0.1) of a GHCR repository; betas, dated and
# development tags are not releases to install.
latest_panel_release_tag() { # <repository path>
    local tags latest
    tags=$(ghcr_tags "$1") || return 1
    latest=$(printf '%s\n' "$tags" | grep -E '^v[0-9]+\.[0-9]+\.[0-9]+$' | sort -V | tail -n 1)
    [ -n "$latest" ] || return 1
    printf '%s' "$latest"
}

# --- resolve the edition image source (the engine-hosted panel) -------------
# An alternative to --repo. Run before the --full-privileges/--env-var checks
# below, which it satisfies: the panel is always a full-privileges self-project
# and carries env vars. Maps --edition to its public image, decides whether the
# edition ships an Admin Area, and settles the panel URL / main domain / admin
# hostname. Reads and writes the DEPLOY_*/PANEL_* globals; a bad request exits.
resolve_edition_source() {
    [ -n "$DEPLOY_EDITION" ] || [ -n "$DEPLOY_IMAGE" ] || return 0
    if [ -n "$DEPLOY_REPO" ]; then
        echo "Use --repo or --edition/--image, not both." >&2
        return 1
    fi
    PANEL_EDITION_PAID=0
    if [ -n "$DEPLOY_EDITION" ]; then
        case "$DEPLOY_EDITION" in
        single-server-community) : ;;
        single-server-pro | single-server-business | multi-server-business) PANEL_EDITION_PAID=1 ;;
        *)
            echo "--edition must be one of: single-server-community, single-server-pro, single-server-business, multi-server-business (got '$DEPLOY_EDITION')." >&2
            return 1
            ;;
        esac
    fi
    if [ -z "$DEPLOY_IMAGE_TAG" ] && [ -n "$DEPLOY_EDITION" ] && [ -z "$DEPLOY_IMAGE" ]; then
        local released=panelalpha/${DEPLOY_EDITION}
        PANEL_IMAGE_TAG_AUTO=1
        if DEPLOY_IMAGE_TAG=$(latest_panel_release_tag "$released"); then
            echo "Panel image tag: ${DEPLOY_IMAGE_TAG} (the newest release of ghcr.io/${released})"
        else
            DEPLOY_IMAGE_TAG="$PANEL_IMAGE_TAG_DEFAULT"
            PANEL_IMAGE_TAG_AUTO=2
            echo "Panel image tag: ${DEPLOY_IMAGE_TAG} (this installer's default: the releases on ghcr.io/${released} could not be read)"
        fi
    fi
    [ -n "$DEPLOY_IMAGE_TAG" ] || DEPLOY_IMAGE_TAG="$PANEL_IMAGE_TAG_DEFAULT"
    if [ -n "$DEPLOY_EDITION" ] && [ -z "$DEPLOY_IMAGE" ]; then
        DEPLOY_IMAGE="ghcr.io/panelalpha/${DEPLOY_EDITION}"
    fi
    DEPLOY_TARGET_LABEL="${DEPLOY_IMAGE}:${DEPLOY_IMAGE_TAG}"
    # The engine-hosted panel manages this engine: always its full-privileges self-project.
    DEPLOY_FULL_PRIVILEGES=1
    # The panel's public URL: --panel-url, else --domain, else --hostname when it
    # is a name. None is required: with no URL the panel answers on this host's
    # address, settled at deploy time (deploy_panel_image).
    if [ -z "$PANEL_URL" ]; then
        if [ -n "$DOMAIN" ]; then
            PANEL_URL="$DOMAIN"
        elif printf '%s' "$PANELALPHA_HOST" | grep -q '\.'; then
            PANEL_URL="$PANELALPHA_HOST"
        fi
    fi
    if [ -n "$PANEL_URL" ]; then
        # Accept a bare host or a full URL; normalise to scheme + host.
        case "$PANEL_URL" in
        http://* | https://*) : ;;
        *) PANEL_URL="https://${PANEL_URL}" ;;
        esac
        PANEL_HOST="${PANEL_URL#*://}"
        PANEL_HOST="${PANEL_HOST%%/*}"
        # The panel URL settles the project's own main domain only, never the
        # engine's DOMAIN/cert_domain. An address is no domain: the project then
        # has none and the catch-all serves the address.
        is_ip_address "$PANEL_HOST" || PANEL_DOMAIN="$PANEL_HOST"
    fi
    # Admin Area: on a port of the panel host for a paid edition (community ships
    # no Admin Area SPA), 8443 unless --admin-port says otherwise; a hostname only
    # when --admin-host names one. --no-admin-host means neither.
    if [ "$PANEL_ADMIN_HOST" = '-' ]; then
        PANEL_ADMIN_HOST=''
        PANEL_NO_ADMIN=1
        PANEL_ADMIN_PORT='-'
    fi
    if [ "$PANEL_ADMIN_PORT" = '-' ] || [ "$PANEL_EDITION_PAID" != 1 ]; then
        PANEL_ADMIN_PORT=''
    elif [ -z "$PANEL_ADMIN_PORT" ]; then
        PANEL_ADMIN_PORT="$PANEL_ADMIN_PORT_DEFAULT"
    elif ! [[ "$PANEL_ADMIN_PORT" =~ ^[0-9]+$ ]] || [ "$PANEL_ADMIN_PORT" -lt 1 ] ||
        [ "$PANEL_ADMIN_PORT" -gt 65535 ] || [ "$PANEL_ADMIN_PORT" = 443 ] || [ "$PANEL_ADMIN_PORT" = 80 ]; then
        echo "--admin-port takes a port number other than 80 and 443 (default ${PANEL_ADMIN_PORT_DEFAULT})." >&2
        return 1
    fi
    if [ -n "$PANEL_LICENSE_KEY" ] && ! [[ "$PANEL_LICENSE_KEY" =~ ^[A-Za-z0-9-]{16,64}$ ]]; then
        echo "--key is not a licence key: copy it as PanelAlpha gave it (16-64 letters, digits or dashes)." >&2
        return 1
    fi
}
settle_image_mode_flags || {
    trap - EXIT
    exit 1
}

resolve_edition_source || {
    trap - EXIT
    exit 1
}

if [ "$DEPLOY_NO_PASSWORD" = 1 ] && [ -n "$DEPLOY_SITE_PASSWORD" ]; then
    echo "Cannot use --password and --no-password together." >&2
    trap - EXIT
    exit 1
fi

if [ "$DEPLOY_FULL_PRIVILEGES" = 1 ] && [ -z "$DEPLOY_REPO" ] && [ -z "$DEPLOY_IMAGE" ]; then
    echo "--full-privileges is for the --repo project; give --repo too." >&2
    trap - EXIT
    exit 1
fi

if [ -n "$IMPORT_1X" ]; then
    if [ "$DEPLOY_FULL_PRIVILEGES" != 1 ]; then
        echo "--import-1x loads a panel 1.x into the new panel: install the panel with it (--edition <edition>, or --repo with --full-privileges)." >&2
        trap - EXIT
        exit 1
    fi
    if [ -n "$HUB_CODE" ]; then
        echo "--import-1x brings the old panel's admins and users, and --hub-code would make an account of its own first. Leave --hub-code out." >&2
        trap - EXIT
        exit 1
    fi
fi

# Checked before anything is installed: a typo found after a ten-minute install
# costs the code, which lives only ten minutes.
if [ -n "$HUB_CODE" ] && ! printf '%s' "$HUB_CODE" | grep -Eq '^[A-Za-z0-9 -]{1,16}$'; then
    echo "--hub-code is not a connect code. Copy the command from Connect engine in PanelAlpha Connect." >&2
    trap - EXIT
    exit 1
fi

if [ "${#DEPLOY_ENV_VARS[@]}" -gt 0 ]; then
    if [ -z "$DEPLOY_REPO" ] && [ -z "$DEPLOY_IMAGE" ]; then
        echo "--env-var is for the --repo project; give --repo too." >&2
        trap - EXIT
        exit 1
    fi
    for pair in "${DEPLOY_ENV_VARS[@]}"; do
        if ! printf '%s' "${pair%%=*}" | grep -Eq '^[A-Za-z_][A-Za-z0-9_]*$' || [ "${pair#*=}" = "$pair" ]; then
            echo "--env-var takes KEY=VALUE with KEY a variable name, not '${pair%%=*}'." >&2
            trap - EXIT
            exit 1
        fi
    done
fi

# The panel, not the engine, pairs with the Hub; --email goes to it only with --hub-code.
if [ "$DEPLOY_FULL_PRIVILEGES" = 1 ]; then
    if [ -n "$HUB_CODE" ] && [ -z "$INSTALL_EMAIL" ]; then
        echo "--hub-code with --full-privileges needs --email: the address of the PanelAlpha account that made the code." >&2
        trap - EXIT
        exit 1
    fi
    PANEL_HUB_CODE="$HUB_CODE"
    HUB_CODE=''
    [ -n "$PANEL_HUB_CODE" ] && PANEL_HUB_EMAIL="$INSTALL_EMAIL"
    # A site password would put HTTP auth in front of the panel's own login.
    [ -n "$DEPLOY_SITE_PASSWORD" ] || DEPLOY_NO_PASSWORD=1
fi

# Sysbox needs host daemons and cannot nest, so accounts run privileged; nested
# daemons need the lower MTU when ICMP is filtered.
if [ "$IN_CONTAINER" = 1 ]; then
    : "${INSTALL_SYSBOX:=0}"
    : "${HARDEN:=0}"
    : "${QUOTA:=0}"
    : "${DIND_RUNTIME:=privileged}"
    : "${DOCKER_NETWORK_MTU:=1400}"
fi
: "${INSTALL_SYSBOX:=1}"
: "${HARDEN:=1}"
: "${QUOTA:=1}"
: "${UPGRADE:=1}"
: "${DOCKER_NETWORK_MTU:=1500}"

if [ "$DEBUG_MODE" = 1 ]; then
    set -x
fi

# Plain message for monitoring / failure email when echo_error exits.
INSTALLER_ERROR=""

# When each step started, as "<seconds since the epoch><tab><step>" lines in the run's record (steps), so the time a
# stage took is read from the record after the run.
record_step() { # <step>
    local dir=${RUN_DIR:-${SHELL_RUN_DIR:-}} now=${EPOCHREALTIME:-}
    [ -n "$1" ] && [ -n "$dir" ] && [ -d "$dir" ] || return 0
    [ -n "$now" ] || now=$(date +%s)
    printf '%s\t%s\n' "${now/,/.}" "$1" >>"$dir/steps" 2>/dev/null || true
}

echo_info() {
    record_step "$1"
    echo -e ">>> $green_color$1$default_color"
}
echo_warning() { echo -e ">>> $yellow_color$1$default_color"; }
echo_error() {
    echo -e ">>> $red_color$1$default_color"
    INSTALLER_ERROR="$1"
    exit 101
}

# APP_UID identifies this install to Connect and to monitoring (X-Engine-App-UID).
# A value already in .env-core wins, then one a provisioning script exported as
# APP_UID; only when neither exists is one generated. Never overwritten.
read_app_uid() {
    [ -f "$1" ] || return 0
    { grep '^APP_UID=' "$1" || true; } | tail -n1 | cut -d '=' -f2- | tr -d "\"' \r"
}

resolve_app_uid() {
    local existing
    existing=$(read_app_uid /opt/panelalpha/shared-hosting/.env-core)
    if [ -n "$existing" ]; then
        APP_UID="$existing"
    elif [ -z "${APP_UID:-}" ]; then
        APP_UID=$(cat /proc/sys/kernel/random/uuid)
    fi
    if ! [[ "$APP_UID" =~ ^[A-Za-z0-9._:-]{1,128}$ ]]; then
        # cleared first: the exit trap reports with this header
        local bad="$APP_UID"
        APP_UID=''
        echo_error "APP_UID must be 1-128 characters from A-Z a-z 0-9 . _ : - (got '${bad}')"
    fi
}

persist_app_uid() {
    local env_core=/opt/panelalpha/shared-hosting/.env-core
    [ -n "$(read_app_uid "$env_core")" ] && return 0
    if grep -q '^APP_UID=' "$env_core"; then
        sed -i "s|^APP_UID=.*|APP_UID=${APP_UID}|" "$env_core"
    else
        [ -z "$(tail -c1 "$env_core")" ] || echo "" >>"$env_core"
        echo "APP_UID=${APP_UID}" >>"$env_core"
    fi
}

# Human-readable failure for monitoring. Prefer echo_error text over the
# DEBUG trap's current_command: the top-level command that was running, since
# the trap does not fire inside functions.
installer_error_message() { # exit_code
    local exit_code=${1:-1}
    if [ -n "${INSTALLER_ERROR:-}" ]; then
        printf '%s' "$INSTALLER_ERROR"
        return 0
    fi
    local failed_cmd="${current_command:-${last_command:-}}"
    if [ -n "$failed_cmd" ]; then
        printf 'command failed (exit %s%s): %s' "$exit_code" "$(installer_signal_name "$exit_code")" "$failed_cmd"
        return 0
    fi
    printf 'installer failed with exit_code=%s' "$exit_code"
}

# The signal behind an exit status the HUP/INT/TERM traps set, as ", <name>".
installer_signal_name() { # exit_code
    case "$1" in
    129) printf ', hangup: the session running the installer closed' ;;
    130) printf ', interrupted' ;;
    143) printf ', terminated' ;;
    esac
}

normalize_ref() {
    local raw=${1:-}
    raw=$(printf '%s' "$raw" | tr -d '\r\n' | sed 's/^[[:space:]]*//;s/[[:space:]]*$//')
    if [ -z "$raw" ] || [ "${#raw}" -gt 64 ]; then
        printf ''
        return 0
    fi
    case "$raw" in
    *[!A-Za-z0-9._-]*) printf '' ;;
    *) printf '%s' "$raw" ;;
    esac
}

redact_repo_url() {
    printf '%s' "$1" | sed -E 's#(https?://)[^/@]+@#\1***@#'
}

# Report install/update outcome to monitoring (Engine emails / probes).
# --repo's deploy_result: deployed, updated, failed or not_run; empty without --repo.
install_event_deploy_result() {
    [ -n "${DEPLOY_REPO:-}" ] || return 0
    if [ "${DEPLOY_FAILED:-0}" = 1 ]; then
        echo failed
    elif [ "${DEPLOY_UPDATED:-0}" = 1 ]; then
        echo updated
    elif [ -n "${DEPLOY_PROJECT_NAME:-}" ]; then
        echo deployed
    else
        echo not_run
    fi
}

# The run installs or updates the panel: an --edition image, or --repo/--image as the full-privileges self-project.
is_panel_deploy() {
    [ -n "${DEPLOY_EDITION:-}" ] || { [ "${DEPLOY_FULL_PRIVILEGES:-0}" = 1 ] && [ -n "${DEPLOY_REPO:-}${DEPLOY_IMAGE:-}" ]; }
}

# The tag of an image reference ("ghcr.io/panelalpha/single-server-pro:v2.5.1" → v2.5.1); empty for a digest or none.
image_ref_tag() { # <image ref>
    local ref=$1
    case "$ref" in *@* | '') return 0 ;; esac
    ref=${ref##*/}
    case "$ref" in *:*) printf '%s' "${ref#*:}" ;; esac
}

# The panel's own install/update event, beside the engine's: sent only when this run got as far as deploying the
# panel (PANEL_DEPLOY_RAN). Its exit_code is the panel's: the installer's when that failed, 1 when only the panel
# deploy failed. Monitoring routes panel.install / panel.update like engine.* (Discord installer logs) and sends no
# engine installation email for software=panel.
panel_install_event() { # <installer exit code> <started_at> <finished_at> <occurred_at> <repo> <ref>
    [ "${PANEL_DEPLOY_RAN:-0}" = 1 ] && is_panel_deploy || return 0
    local exit_code=$1 op panel_exit error to_version from_version panel_url deploy_result
    if [ "${DEPLOY_UPDATED:-0}" = 1 ]; then
        op=update
    elif [ -n "${PANEL_DEPLOY_OP:-}" ]; then
        op=$PANEL_DEPLOY_OP
    elif [ "${ENGINE_OP:-install}" = update ]; then
        op=update
    else
        op=install
    fi
    panel_exit=0
    error=''
    if [ "$exit_code" != 0 ]; then
        panel_exit=$exit_code
        error=$(installer_error_message "$exit_code")
    elif [ "${DEPLOY_FAILED:-0}" = 1 ]; then
        panel_exit=1
    fi
    if [ "${DEPLOY_FAILED:-0}" = 1 ] && [ -n "${DEPLOY_ERROR:-}" ]; then
        error=$(redact_repo_url "$DEPLOY_ERROR" | head -c 1000)
    fi
    to_version=''
    [ -z "${DEPLOY_IMAGE:-}" ] || to_version=${DEPLOY_IMAGE_TAG:-}
    from_version=$(image_ref_tag "${PANEL_FROM_IMAGE:-}")
    panel_url=${PANEL_URL:-${DEPLOY_PROJECT_URL:-}}
    # What became of the panel: failed, updated, deployed, or not_run when the installer stopped mid-deploy.
    if [ "${DEPLOY_FAILED:-0}" = 1 ]; then
        deploy_result=failed
    elif [ "${DEPLOY_UPDATED:-0}" = 1 ]; then
        deploy_result=updated
    elif [ -n "${DEPLOY_PROJECT_NAME:-}" ]; then
        deploy_result=deployed
    else
        deploy_result=not_run
    fi
    [ "$deploy_result" != not_run ] || [ "$panel_exit" != 0 ] || panel_exit=1
    jq -n \
        --arg type "panel.${op}" \
        --arg occurred_at "$4" \
        --arg started_at "$2" \
        --arg finished_at "$3" \
        --arg exit_code "$panel_exit" \
        --arg software_op "$op" \
        --arg error "$error" \
        --arg edition "${DEPLOY_EDITION:-}" \
        --arg image "${DEPLOY_IMAGE:-}" \
        --arg to_version "$to_version" \
        --arg from_version "$from_version" \
        --arg engine_version "${PANELALPHA_ENGINE_VERSION:-}" \
        --arg panel_url "$panel_url" \
        --arg deploy_result "$deploy_result" \
        --arg repo "$5" \
        --arg ref "$6" \
        --arg warning "${DEPLOY_WARNING:-}" \
        '{
          type:$type,
          occurred_at:$occurred_at,
          payload:(
            {
              started_at:$started_at,
              finished_at:$finished_at,
              exit_code:$exit_code,
              software:"panel",
              software_op:$software_op,
              error:$error,
              engine_version:$engine_version
            }
            + (if $edition != "" then {edition:$edition} else {} end)
            + (if $image != "" then {image:$image} else {} end)
            + (if $to_version != "" then {to_version:$to_version, panel_version:$to_version} else {} end)
            + (if $from_version != "" then {from_version:$from_version} else {} end)
            + (if $panel_url != "" then {panel_url:$panel_url} else {} end)
            + {deploy_result:$deploy_result}
            + (if $repo != "" then {repo:$repo} else {} end)
            + (if $ref != "" then {ref:$ref} else {} end)
            + (if $warning != "" then {warning:$warning} else {} end)
          )
        }'
}

send_update_status() {
    local exit_code=${1:-0}
    [ "${PREPARE_IMAGE:-0}" != 1 ] || return 0
    local finished_at started_at software_op email error_msg event_type ref repo software deploy_result occurred_at
    started_at=${STARTED_AT:-$(date +%s || echo 0)}
    finished_at=$(date +%s || echo 0)
    software_op="${ENGINE_OP:-install}"
    if [ "$software_op" != "update" ]; then
        software_op="install"
    fi
    if [ "$software_op" = "update" ]; then
        event_type="engine.update"
    else
        event_type="engine.install"
    fi
    email="${INSTALL_EMAIL:-}"
    error_msg=""
    if [ "$exit_code" != "0" ]; then
        error_msg=$(installer_error_message "$exit_code")
    fi
    ref=$(normalize_ref "${REF:-}")
    repo=""
    if [ -n "${DEPLOY_REPO:-}" ]; then
        repo=$(redact_repo_url "$DEPLOY_REPO")
    fi
    # The engine with the panel as its trusted project (--repo or an --edition image). Monitoring sends the engine
    # installation email only for software=engine; a panel install gets the server probe without it.
    software="engine"
    ! is_panel_deploy || software="single-server"
    # What became of --repo: the engine's own exit code stays 0 when only the project failed.
    deploy_result=$(install_event_deploy_result)
    occurred_at=$(date -u +%Y-%m-%dT%H:%M:%SZ 2>/dev/null || echo "")
    {
        # One batch: the engine event, then the panel's when this run deployed it.
        {
            jq -n \
                --arg type "$event_type" \
                --arg occurred_at "$occurred_at" \
                --arg started_at "$started_at" \
                --arg finished_at "$finished_at" \
                --arg exit_code "$exit_code" \
                --arg software "$software" \
                --arg software_op "$software_op" \
                --arg email "$email" \
                --arg error "$error_msg" \
                --arg to_version "${PANELALPHA_ENGINE_VERSION:-}" \
                --arg ref "$ref" \
                --arg repo "$repo" \
                --arg deploy_result "$deploy_result" \
                '{
                  type:$type,
                  occurred_at:$occurred_at,
                  payload:(
                    {
                      started_at:$started_at,
                      finished_at:$finished_at,
                      exit_code:$exit_code,
                      software:$software,
                      software_op:$software_op,
                      email:$email,
                      error:$error,
                      to_version:$to_version
                    }
                    + (if $ref != "" then {ref:$ref} else {} end)
                    + (if $repo != "" then {repo:$repo} else {} end)
                    + (if $deploy_result != "" then {deploy_result:$deploy_result} else {} end)
                  )
                }'
            panel_install_event "$exit_code" "$started_at" "$finished_at" "$occurred_at" "$repo" "$ref"
        } | post_install_events
    } || true
}

# Reads the events as a JSON stream; nothing is sent when there are none. The POST runs on its own, detached: the TLS
# handshake with monitoring alone can take several seconds, and the run's end must not wait for it.
post_install_events() {
    local batch
    batch=$(jq -cs '{events:.}') || return 0
    [ "$batch" != '{"events":[]}' ] || return 0
    (
        close_inherited_fds
        printf '%s' "$batch" |
            setsid -w curl -4 -sS --max-time 60 -X POST "https://${MONITORING_HOST}/api/v1/events" \
                -H "Content-Type: application/json" \
                -H "Accept: application/json" \
                -H "User-Agent: PanelAlpha-Engine/installer" \
                ${APP_UID:+-H} ${APP_UID:+"X-Engine-App-UID: ${APP_UID}"} \
                -d @- || true
    ) </dev/null >/dev/null 2>&1 &
}

# A run that only deployed the panel on an engine already up to date: the panel event alone, no engine event.
send_panel_status() {
    local started_at finished_at occurred_at ref repo=''
    started_at=${STARTED_AT:-$(date +%s || echo 0)}
    finished_at=$(date +%s || echo 0)
    occurred_at=$(date -u +%Y-%m-%dT%H:%M:%SZ 2>/dev/null || echo "")
    ref=$(normalize_ref "${REF:-}")
    [ -z "${DEPLOY_REPO:-}" ] || repo=$(redact_repo_url "$DEPLOY_REPO")
    panel_install_event 0 "$started_at" "$finished_at" "$occurred_at" "$repo" "$ref" | post_install_events || true
}

# engine | deploy — TUI two-step chrome for --repo install/update.
INSTALLER_PHASE=engine

# One field of this run's record in --run-dir, or in the record a shell update keeps itself (start_shell_run_record),
# which core reads back as latest_update.
record_run() { # <name> <value>
    local dir=${RUN_DIR:-${SHELL_RUN_DIR:-}}
    [ -n "$dir" ] && [ -d "$dir" ] || return 0
    printf '%s' "$2" >"$dir/$1"
}

# An update run from a shell has no wrapper to keep its record, so core would go on reporting the last update the
# API started as the engine's latest one. It keeps the same record the wrapper does, in the same place: the pid
# (its start), the fields record_run writes, and the exit code (finish_shell_run_record). An update still running
# keeps `latest`.
SHELL_RUN_DIR=''
start_shell_run_record() {
    [ "${ENGINE_OP:-}" = update ] && [ -z "${RUN_DIR:-}" ] || return 0
    local logs="$LOG_DIR/engine-updates" pid run
    if [ -d "$logs/latest" ] && [ ! -e "$logs/latest/exit_code" ] &&
        pid=$(tr -d '\r\n' <"$logs/latest/pid" 2>/dev/null) && [ -n "$pid" ] && kill -0 "$pid" 2>/dev/null; then
        return 0
    fi
    run="$logs/$(date +%s)-$$"
    { mkdir -p "$run" && echo "$$" >"$run/pid" && ln -sfn "$run" "$logs/latest"; } 2>/dev/null || return 0
    SHELL_RUN_DIR=$run
}

finish_shell_run_record() { # <exit code>
    [ -n "${SHELL_RUN_DIR:-}" ] && [ -d "$SHELL_RUN_DIR" ] || return 0
    echo "$1" >"$SHELL_RUN_DIR/exit_code"
}

# What the run did, beside the exit code the wrapper writes: installed, updated, rolled_back or failed, and why.
record_run_outcome() { # <exit code>
    if [ "$1" = 0 ]; then
        [ "$ENGINE_OP" = update ] && record_run result updated || record_run result installed
        [ -z "${UPDATE_NOTE:-}" ] || record_run reason "$UPDATE_NOTE"
        return 0
    fi
    record_run result "${ENGINE_ROLLBACK_RESULT:-failed}"
    record_run reason "$(installer_error_message "$1")${ENGINE_ROLLBACK:+; $ENGINE_ROLLBACK}"
}

set_installer_phase() {
    INSTALLER_PHASE="$1"
    if [ -n "${RUN_DIR:-}" ] && [ -d "$RUN_DIR" ]; then
        printf '%s\n' "$1" >"$RUN_DIR/phase"
    fi
}

update_progress() {
    local raw="$1" msg="$2" pct="$1"
    # With a repository or an image to deploy on a full install/update, compress engine work into 0–50% and
    # leave 50–100% for the deploy, so the bar never runs backwards.
    if have_deploy_target && [ "${DEPLOY_ONLY:-0}" != 1 ]; then
        case "${INSTALLER_PHASE:-engine}" in
        deploy)
            if [ "$raw" -lt 50 ]; then
                pct=$((50 + raw / 2))
            else
                pct="$raw"
            fi
            ;;
        *)
            pct=$((raw * 50 / 100))
            if [ "$pct" -lt 1 ] && [ "$raw" -gt 0 ]; then
                pct=1
            fi
            ;;
        esac
    fi
    # A shell update has no --run-dir; its own record is where core reads latest_update's progress and step from.
    local dir=${RUN_DIR:-${SHELL_RUN_DIR:-}}
    if [ -n "$dir" ] && [ -d "$dir" ]; then
        echo "$pct" >"$dir/progress"
        echo "$msg" >"$dir/step"
    fi
}

# Resolve the git ref to install.
resolve_engine_version() {
    if [ "${FIRST_BOOT:-0}" = 1 ]; then
        PANELALPHA_ENGINE_VERSION=$(prepared_image_value ENGINE_COMMIT)
        echo_info "Setting up PanelAlpha Engine ${PANELALPHA_ENGINE_VERSION:0:10} from the release this image was prepared with"
        return
    fi
    if [ -n "$PANELALPHA_ENGINE_VERSION" ]; then
        return
    fi

    if [ -z "$ENGINE_REPO" ]; then
        echo_error "No engine source configured. Set PANELALPHA_ENGINE_REPO (or use: curl --proto '=https' -fsSL https://get.panelalpha.com/engine | sh)"
    fi

    PANELALPHA_ENGINE_VERSION=main
    echo_info "Installing PanelAlpha Engine ${PANELALPHA_ENGINE_VERSION} from $(redact_repo_url "$ENGINE_REPO")"
}

define_variables() {
    # Before anything is written: run as another user, the first mkdir/chmod
    # fails with a raw "Operation not permitted".
    check_root
    LOG_DIR="/opt/panelalpha/log"
    mkdir -p $LOG_DIR
    PANELALPHA_DIR="/opt/panelalpha"
    # A downloader run under umask 077 may have made it 0700, which www-data cannot enter.
    chmod go+rx "$PANELALPHA_DIR"
    INSTALL_DIR='/opt/panelalpha/tmp/engine'
    ENGINE_SNAPSHOT_DIR='/opt/panelalpha/tmp/engine-previous'
    # Set by move_front_to_nginx_proxy when this run moved a front behind nginx-proxy.
    FRONT_MOVED=0
}

# Two runs on one host share /opt/panelalpha/tmp/engine: the later one deletes the sources the earlier one is reading,
# which then fails blaming the release. The get.panelalpha.com wrapper takes a lock of its own, but this script is run
# directly too (updates, bundles). Not the wrapper's file: it holds that one while it runs this script. The holder's
# children inherit the descriptor, so a background job started here closes it (close_inherited_fds).
INSTALLER_LOCK_FILE="${INSTALLER_LOCK_FILE:-/opt/panelalpha/installer.lock}"
hold_installer_lock() {
    local holder
    exec {INSTALLER_LOCK_FD}>>"$INSTALLER_LOCK_FILE" || return 0
    if ! flock -n "$INSTALLER_LOCK_FD"; then
        holder=$(tr -cd '0-9' <"$INSTALLER_LOCK_FILE" 2>/dev/null)
        echo -e ">>> ${red_color}Another PanelAlpha installation is running on this host${holder:+ (pid ${holder})}. Wait for it to finish, then run this again.${default_color}" >&2
        # Nothing was changed: the exit trap would report this run as a failed install or update.
        trap - EXIT
        exit 101
    fi
    printf '%s\n' "$$" >"$INSTALLER_LOCK_FILE" 2>/dev/null || true
}

detect_distro() {
    if [ -f /etc/os-release ]; then
        . /etc/os-release
        OS=$NAME
        VER=$VERSION_ID
    elif type lsb_release >/dev/null 2>&1; then
        OS=$(lsb_release -si)
        VER=$(lsb_release -sr)
    elif [ -f /etc/lsb-release ]; then
        . /etc/lsb-release
        OS=$DISTRIB_ID
        VER=$DISTRIB_RELEASE
    elif [ -f /etc/debian_version ]; then
        OS=Debian
        VER=$(cat /etc/debian_version)
    else
        OS=$(uname -s)
        VER=$(uname -r)
    fi
}

check_root() {
    if [ "$EUID" -ne 0 ]; then
        echo_error "Please run as root!"
    fi
}

# Installed product version (artisan → config/system.php). Empty if unknown.
# The shared-hosting/version file holds a git commit hash, not a semver — do not
# use it here (see detect_installed_engine_commit).
detect_installed_engine_version() {
    local compose="${PANELALPHA_DIR}/shared-hosting/docker-compose.yml"
    local php_cfg="${PANELALPHA_DIR}/shared-hosting/core/config/system.php"
    local ver=""

    if [[ -f "$compose" ]]; then
        ver=$(docker compose -f "$compose" exec -T core php artisan system:version 2>/dev/null | tr -d '\r\n' || true)
    fi
    if [[ -z "$ver" || "$ver" == "unknown" ]] && [[ -f "$php_cfg" ]]; then
        ver=$(sed -nE "s/.*'version'[[:space:]]*=>[[:space:]]*'([^']+)'.*/\1/p" "$php_cfg" | head -n1 || true)
    fi
    if [[ "$ver" == "unknown" ]]; then
        ver=""
    fi
    printf '%s' "$ver"
}

# Short commit of the installed engine tree (first 8 chars of shared-hosting/version).
# Empty when the file is missing — callers treat that as "unknown" / always newer.
detect_installed_engine_commit() {
    local ver_file="${PANELALPHA_DIR}/shared-hosting/version"
    local raw=""
    if [[ -f "$ver_file" ]]; then
        raw=$(tr -d '\r\n' <"$ver_file" || true)
    fi
    if [[ -z "$raw" || "$raw" == "unknown" ]]; then
        printf '%s' ""
        return 0
    fi
    printf '%.8s' "$raw"
}

# An engine here that is not 2.x: Engine 1.0, or one whose version cannot be read.
engine_v1_installed() {
    [[ -f "${PANELALPHA_DIR}/shared-hosting/docker-compose.yml" ]] || return 1

    local ver major
    ver=$(detect_installed_engine_version)
    major="${ver%%.*}"
    ! [[ -n "$ver" && "$major" =~ ^[0-9]+$ && "$major" -ge 2 ]]
}

# Engine 1.0 is not updated in place: it is moved with --migrate-v1, or left alone.
refuse_engine_v1_to_v2_upgrade() {
    engine_v1_installed || return 0
    [ "$MIGRATE_V1" != 1 ] || return 0

    local ver panel
    ver=$(detect_installed_engine_version)
    panel=$(panel_1x_dir) || true

    echo -e ">>> ${red_color}In-place upgrade from PanelAlpha Engine 1.0 to 2.0 is not supported.${default_color}"
    if [[ -n "$ver" ]]; then
        echo -e ">>> ${red_color}Detected installed version: ${ver}${default_color}"
    else
        echo -e ">>> ${red_color}Could not determine the installed Engine version.${default_color}"
        echo -e ">>> ${red_color}If this host is already on Engine 2.x, start the containers and retry.${default_color}"
    fi
    echo -e ">>> ${red_color}Keep Engine 1.0 on the legacy updater from license.panelalpha.com:${default_color}"
    echo -e ">>> ${yellow_color}  wget --https-only --max-redirect=0 -N -P /opt/panelalpha https://license.panelalpha.com/engine-updater.sh${default_color}"
    echo -e ">>> ${yellow_color}  bash /opt/panelalpha/engine-updater.sh --key 'YOUR_LICENSE_KEY'${default_color}"
    echo -e ">>> ${red_color}Or move it to this release, its sites, databases and settings carried over and Engine 1.0 kept to go back to:${default_color}"
    if [ -n "$panel" ]; then
        echo -e ">>> ${red_color}The PanelAlpha panel 1.x in ${panel} moves with it, into the new panel:${default_color}"
        echo -e ">>> ${yellow_color}  curl --proto '=https' -fsSL https://get.panelalpha.com/engine | sh -s -- --migrate-v1 --edition multi-server-business --import-1x local${default_color}"
    else
        echo -e ">>> ${yellow_color}  curl --proto '=https' -fsSL https://get.panelalpha.com/engine | sh -s -- --migrate-v1${default_color}"
    fi
    echo -e ">>> ${red_color}See product documentation for Engine 1.0 and 2.0 install paths.${default_color}"
    echo_error "Refusing Engine 1.0 → 2.0 in-place upgrade"
}

# The panel 1.x on this host. Set aside by export-panel-1x.sh --set-aside it is app-1x/, which does not count.
panel_1x_dir() {
    [ -f "${PANELALPHA_DIR}/app/.env-api" ] || return 1
    printf '%s' "${PANELALPHA_DIR}/app"
}

# Installed over, the panel 1.x would lose its ports to the Engine and keep managing its servers beside the new panel.
refuse_over_panel_1x() {
    [ -z "$IMPORT_1X" ] || return 0
    local panel
    panel=$(panel_1x_dir) || return 0

    echo -e ">>> ${red_color}A PanelAlpha panel 1.x is installed on this host (${panel}).${default_color}"
    echo -e ">>> ${red_color}This installer does not install over it. Upgrade it with --import-1x local: the panel 1.x is set aside, its data is loaded into the new panel, and it is started again if anything fails:${default_color}"
    echo -e ">>> ${yellow_color}  curl --proto '=https' -fsSL https://get.panelalpha.com/engine | sh -s -- --edition multi-server-business --import-1x local${default_color}"
    echo -e ">>> ${red_color}Or keep the panel 1.x on the legacy updater from license.panelalpha.com:${default_color}"
    echo -e ">>> ${yellow_color}  wget --https-only --max-redirect=0 -N -P /opt/panelalpha https://license.panelalpha.com/updater.sh${default_color}"
    echo -e ">>> ${yellow_color}  bash /opt/panelalpha/updater.sh${default_color}"
    echo_error "Refusing to install over a PanelAlpha panel 1.x without --import-1x"
}

# Engine 1.0 -> this release, step 1 (--migrate-v1): record what it holds, export it and set it aside,
# so the rest of this run is a fresh install. The tools come from the release being installed.
migrate_v1_export() {
    [ -z "$DEPLOY_REPO" ] || echo_error "--migrate-v1 moves Engine 1.0 and deploys nothing; run --repo once the move is done"
    echo_info "Moving Engine ${1:-1.0} to this release"
    if [ "$NO_DISK_SPACE_CHECK" = 0 ]; then
        check_disk_space
    fi
    download_panelalpha_engine
    mkdir -p "$MIGRATION_DIR"
    chmod 700 "$MIGRATION_DIR"
    rm -rf "$MIGRATION_DIR/bin" "$MIGRATION_DIR/before" "$MIGRATION_DIR/after"
    cp -R "$INSTALL_DIR/src/scripts/migrate-v1" "$MIGRATION_DIR/bin"
    if [ -e "$MIGRATION_DIR/v1" ]; then
        mv "$MIGRATION_DIR/v1" "$MIGRATION_DIR/v1-$(date +%Y%m%d%H%M%S)"
    fi

    echo_info "Recording what Engine 1.0 holds"
    bash "$MIGRATION_DIR/bin/inventory.sh" "$MIGRATION_DIR/before" --no-files >/dev/null 2>&1 ||
        echo_warning "Could not record Engine 1.0's state; the move goes on without a before/after report"

    migrate_v1_prepare_images
    # Again after the images: pulled or built, they took their space, and the check the install repeats after the
    # export would otherwise stop the move with every site down and put Engine 1.0 back.
    if [ "$NO_DISK_SPACE_CHECK" = 0 ]; then
        check_disk_space
    fi

    echo_info "Exporting Engine 1.0 and setting it aside (sites are down from here until the import)"
    MIGRATION_ARMED=1
    bash "$MIGRATION_DIR/bin/export-v1.sh" "$MIGRATION_DIR/v1"
    ENGINE_OP=install
}

# Before the freeze, while Engine 1.0 still serves: this release's images for the flow the move ends in (1.0's
# webserver at the edge, nginx-proxy behind it, or nginx-proxy alone), and the account image of that webserver's PHP
# stack. Pulled, or built for a release that publishes none, they are what the install and the switch after the
# export would otherwise fetch with every site down. The links live in a scratch copy of the host state; 1.0's own
# tree is not touched.
migrate_v1_prepare_images() {
    local scratch="$MIGRATION_DIR/prepare-host" webserver stack image
    webserver=$(basename "$(readlink -f "$PANELALPHA_DIR/shared-hosting/docker-compose.yml-webserver" 2>/dev/null)" | sed 's/^docker-compose\.yml-//')
    rm -rf "$scratch"
    mkdir -p "$scratch"
    case "$webserver" in
    apache | nginx | litespeed | openlitespeed)
        cp "$INSTALL_DIR/src/docker-compose.yml-$webserver" "$scratch/docker-compose.yml-webserver"
        ln -s docker-compose.yml-proxy-internal-nginx-proxy "$scratch/docker-compose.yml-proxy-internal"
        ;;
    *) webserver=account ;;
    esac
    echo_info "Preparing this release's images while Engine 1.0 still serves"
    prepare_engine_images "$scratch"
    rm -rf "$scratch"
    case "$webserver" in
    account) stack=fpm-apache ;;
    litespeed | openlitespeed) stack=ls ;;
    *) stack=fpm ;;
    esac
    image=$(sed -n 's/^ *image: *\([^ ]*\).*/\1/p' "$INSTALL_DIR/src/templates/user/default/project/docker-compose.yml-$stack.blade.php" 2>/dev/null | head -n1)
    if [ -n "$image" ] && ! docker image inspect "$image" >/dev/null 2>&1; then
        docker pull -q "$image" >/dev/null 2>&1 || echo_warning "Could not pull ${image} ahead; the move pulls it later"
    fi
}

# Step 2, once this release is installed: load Engine 1.0's data, put its webserver back, and compare.
migrate_v1_import() {
    echo_info "Moving Engine 1.0's accounts into this release"
    bash "$MIGRATION_DIR/bin/import-v2.sh" "$MIGRATION_DIR/v1"
    MIGRATION_ARMED=0

    if [ -d "$MIGRATION_DIR/before" ] &&
        bash "$MIGRATION_DIR/bin/inventory.sh" "$MIGRATION_DIR/after" --no-files --columns-from "$MIGRATION_DIR/before" >/dev/null 2>&1; then
        bash "$MIGRATION_DIR/bin/compare.sh" "$MIGRATION_DIR/before" "$MIGRATION_DIR/after" >"$MIGRATION_DIR/compare.txt" 2>&1 || true
        echo_info "Compared with Engine 1.0: $(grep -c ' SAME' "$MIGRATION_DIR/compare.txt") areas the same, $(grep -c ' DIFFERENT' "$MIGRATION_DIR/compare.txt") different ($MIGRATION_DIR/compare.txt; scripts/migrate-v1/README.md lists the expected differences)"
    else
        echo_warning "Could not compare with Engine 1.0's state; the move itself finished"
    fi
    if [ -s "$MIGRATION_DIR/v1/not-rebuilt.txt" ]; then
        echo_warning "These accounts could not be rebuilt and their sites may be down: $(paste -sd' ' "$MIGRATION_DIR/v1/not-rebuilt.txt")"
        echo_warning "'pae project:rebuild --project=<name>' retries one; $MIGRATION_DIR/v1/rebuild.log says why it failed"
    fi
    echo_info "Engine 1.0 is kept in ${PANELALPHA_DIR}/shared-hosting-v1 and the volumes v1backup_*"
    echo_info "To go back to it: bash $MIGRATION_DIR/bin/rollback-v1.sh"
}

# --import-1x, before anything is installed: the export tools of the release being installed, a check that
# the old panel can be read, and on its own host its export, with the old panel set aside so the install
# finds its ports free.
import_1x_prepare() {
    [ -n "$IMPORT_1X" ] || return 0
    [ -n "$PANELALPHA_ENGINE_VERSION" ] || PANELALPHA_ENGINE_VERSION=main
    download_panelalpha_engine
    mkdir -p "$MIGRATION_DIR"
    chmod 700 "$MIGRATION_DIR"
    rm -rf "$MIGRATION_DIR/bin"
    cp -R "$INSTALL_DIR/src/scripts/migrate-v1" "$MIGRATION_DIR/bin"
    [ "$DEPLOY_ONLY" != 1 ] || rm -rf "$INSTALL_DIR"

    case "$IMPORT_1X" in
    local)
        [ -f /opt/panelalpha/app/.env-api ] || grep -qs '^APP_SINGLE_SERVER=1' /opt/panelalpha/app-lite/.env ||
            echo_error "--import-1x local: there is no PanelAlpha panel 1.x on this host (/opt/panelalpha/app or /opt/panelalpha/app-lite)"
        if [ "$NO_DISK_SPACE_CHECK" = 0 ]; then
            check_disk_space
        fi
        if [ -e "$MIGRATION_DIR/panel-1x" ] || [ -e "$MIGRATION_DIR/panel-1x.tar.gz" ]; then
            local stamp
            stamp=$(date +%Y%m%d%H%M%S)
            [ ! -e "$MIGRATION_DIR/panel-1x" ] || mv "$MIGRATION_DIR/panel-1x" "$MIGRATION_DIR/panel-1x-$stamp"
            [ ! -e "$MIGRATION_DIR/panel-1x.tar.gz" ] || mv "$MIGRATION_DIR/panel-1x.tar.gz" "$MIGRATION_DIR/panel-1x-$stamp.tar.gz"
        fi
        echo_info "Exporting the panel 1.x and setting it aside (it is down from here until the import)"
        IMPORT_1X_ARMED=1
        bash "$MIGRATION_DIR/bin/export-panel-1x.sh" --set-aside "$MIGRATION_DIR/panel-1x"
        ;;
    *.tar.gz | */*)
        [ -f "$IMPORT_1X" ] || echo_error "--import-1x: there is no export at ${IMPORT_1X}"
        ;;
    *)
        echo_info "Checking the panel 1.x on ${IMPORT_1X}"
        import_1x_ssh test -f /opt/panelalpha/app/.env-api ||
            echo_error "--import-1x: could not read a PanelAlpha panel 1.x on ${IMPORT_1X} over SSH. This host's root needs key access to it (ssh-copy-id ${IMPORT_1X}), and the old panel must be in /opt/panelalpha/app there."
        ;;
    esac
}

import_1x_ssh() {
    ssh -o BatchMode=yes -o StrictHostKeyChecking=accept-new -o ConnectTimeout=15 "$IMPORT_1X" "$@"
}

import_1x_remote() {
    case "$IMPORT_1X" in
    local | *.tar.gz | */*) return 1 ;;
    esac
}

# --import-1x, once the panel is deployed: the export (now, on another host), loaded into the panel, and the
# copy inside the panel deleted. A failure starts the old panel again and stops the run.
import_1x_run() {
    [ -n "$IMPORT_1X" ] || return 0
    if [ "${DEPLOY_FAILED:-0}" = 1 ] || [ -z "$DEPLOY_PROJECT_NAME" ]; then
        import_1x_fail "the panel was not deployed"
    fi

    local archive="$IMPORT_1X"
    if [ "$IMPORT_1X" = local ]; then
        archive="$MIGRATION_DIR/panel-1x.tar.gz"
    elif import_1x_remote; then
        archive="$MIGRATION_DIR/panel-1x.tar.gz"
        local out
        out="/opt/panelalpha/panel-export-$(date +%Y%m%d%H%M%S)"
        echo_info "Exporting the panel 1.x on ${IMPORT_1X} and stopping it (its database stays up)"
        IMPORT_1X_ARMED=1
        import_1x_ssh "bash -s -- $out" <"$MIGRATION_DIR/bin/export-panel-1x.sh" ||
            import_1x_fail "the export on ${IMPORT_1X} failed"
        (umask 077 && import_1x_ssh "cat $out.tar.gz" >"$archive") ||
            import_1x_fail "could not copy the export from ${IMPORT_1X}"
    fi

    local panel
    panel=$(import_1x_panel_container) || import_1x_fail "no running panel in project ${DEPLOY_PROJECT_NAME}"
    echo_info "Loading the panel 1.x into ${DEPLOY_PROJECT_NAME}"
    local in_panel=/app/data/import-1x.tar.gz output ec=0
    docker exec -i "$DEPLOY_PROJECT_NAME" docker exec -i "$panel" sh -c "umask 077 && cat > $in_panel && chown www-data:www-data $in_panel" <"$archive" ||
        import_1x_fail "could not copy the export into the panel"
    # A panel this run created holds only what it made on its first start (a paid single-server edition makes its
    # default user): --force lets the old panel's users replace it. A panel that ran before keeps the refusal.
    local force=()
    [ "${DEPLOY_UPDATED:-0}" = 1 ] || force=(--force)
    output=$(docker exec "$DEPLOY_PROJECT_NAME" docker exec -u www-data -w /app/backend "$panel" \
        php artisan panel:import-1x "$in_panel" "${force[@]}" 2>&1) || ec=$?
    docker exec "$DEPLOY_PROJECT_NAME" docker exec "$panel" rm -f "$in_panel" >/dev/null 2>&1 || true
    printf '%s\n' "$output"
    if [ "$ec" -ne 0 ]; then
        local reason
        reason=$(printf '%s\n' "$output" | grep -E 'ERROR|Error|error' | head -n1 | sed -E 's/^[[:space:]]+//; s/^ERROR[[:space:]]+//' | cut -c1-300)
        [ -n "$reason" ] || reason=$(printf '%s\n' "$output" | sed '/^[[:space:]]*$/d' | tail -n1 | cut -c1-300)
        import_1x_fail "$reason"
    fi
    IMPORT_1X_ARMED=0
    IMPORT_1X_RESULT=$(printf '%s\n' "$output" | grep -oE 'Imported [0-9]+ rows.*' | tail -n1)
    : "${IMPORT_1X_RESULT:=imported}"
    echo_info "The panel 1.x: ${IMPORT_1X_RESULT}"
    IMPORT_1X_NOTES=$(import_1x_notes "$output")
}

# What the operator has to know after the import, one per line.
import_1x_notes() { # <the import's output>
    local servers backups
    servers=$(printf '%s\n' "$1" | sed -nE 's/.*Server #[0-9]+ (".*" \([^)]*\)): this panel manages only.*/\1/p' | sed ':a;N;$!ba;s/\n/, /g')
    [ -z "$servers" ] || echo "Servers that were not moved, with their accounts and sites, as this panel manages only PanelAlpha Engines: ${servers}. They keep running. To go back to the panel 1.x: bash $MIGRATION_DIR/bin/restore-panel-1x.sh $MIGRATION_DIR/panel-1x"
    servers=$(printf '%s\n' "$1" | sed -nE 's/.*Server #[0-9]+ (".*") added as a new Engine.*/\1/p' | sed ':a;N;$!ba;s/\n/, /g')
    [ -z "$servers" ] || echo "Engine servers now managed by this panel: ${servers}. It needs Engine 2 on each; on one that still runs 1.0: curl --proto '=https' -fsSL https://get.panelalpha.com/engine | sh -s -- --migrate-v1"
    backups=$(printf '%s\n' "$1" | grep -c 'Automatic backups of project #.*its server refused the schedule') || true
    [ "$backups" = 0 ] || echo "Automatic backups are OFF for ${backups} projects: their schedules could not be set during the move. Once the licence is active and their servers run Engine 2, set them again in each project's Backups; the old schedules are in $MIGRATION_DIR/panel-1x/tables/automatic_backups.jsonl"
    if [ "$IMPORT_1X" = local ] && is_ip_address "$(url_host "$PANEL_URL")"; then
        echo "The panel 1.x's settings name no domain, so the panel answers on $(url_host "$PANEL_URL") only. If you open it at a domain, run: $(panel_move_command 'https://<domain>')"
    fi
}

# The panel's container inside its project: the one holding the panel's backend.
import_1x_panel_container() {
    local name
    for name in panelalpha-single-server $(docker exec "$DEPLOY_PROJECT_NAME" docker ps --format '{{.Names}}' 2>/dev/null); do
        if docker exec "$DEPLOY_PROJECT_NAME" docker exec "$name" test -f /app/backend/artisan >/dev/null 2>&1; then
            printf '%s' "$name"
            return 0
        fi
    done
    return 1
}

import_1x_fail() { # <reason>
    IMPORT_1X_RESULT="not imported: ${1:-the import failed}"
    echo_warning "The panel 1.x was not imported: ${1:-the import failed}"
    import_1x_put_back
    echo_error "The panel 1.x was not imported: ${1:-the import failed}"
}

# The old panel as it was before this run: started again on its host, or on this one moved back, which
# stops the Engine this run installed (both need ports 80 and 443).
import_1x_put_back() {
    [ "$IMPORT_1X_ARMED" = 1 ] || return 0
    IMPORT_1X_ARMED=0
    if [ "$IMPORT_1X" = local ]; then
        echo_warning "Putting the panel 1.x back; this stops the Engine installed on this host"
        bash "$MIGRATION_DIR/bin/restore-panel-1x.sh" "$MIGRATION_DIR/panel-1x" ||
            echo_warning "Putting it back failed as well; run: bash $MIGRATION_DIR/bin/restore-panel-1x.sh $MIGRATION_DIR/panel-1x"
    elif import_1x_ssh 'cd /opt/panelalpha/app && docker compose up -d' >/dev/null 2>&1; then
        echo_warning "The panel 1.x on ${IMPORT_1X} is running again"
    else
        echo_warning "Could not start the panel 1.x on ${IMPORT_1X} again; there: cd /opt/panelalpha/app && docker compose up -d"
    fi
}

# The exit trap's part of a failed --import-1x: the old panel back.
rollback_import_1x() { # <exit code>
    [ "$1" != 0 ] || return 0
    import_1x_put_back
}

# The exit trap's part of a failed move: Engine 1.0 back, as it was at the export.
rollback_migration() { # <exit code>
    [ "$1" != 0 ] && [ "$MIGRATION_ARMED" = 1 ] || return 0
    MIGRATION_ARMED=0
    echo_warning "The move to this release failed; putting Engine 1.0 back"
    if bash "$MIGRATION_DIR/bin/rollback-v1.sh" "$MIGRATION_DIR/v1"; then
        ENGINE_ROLLBACK='Engine 1.0 was put back'
        ENGINE_ROLLBACK_RESULT=rolled_back
    else
        ENGINE_ROLLBACK="putting Engine 1.0 back failed as well; run: bash $MIGRATION_DIR/bin/rollback-v1.sh"
    fi
    echo_warning "$ENGINE_ROLLBACK"
}

# apt-get with the dpkg lock wait; a failure sets INSTALLER_ERROR to its step and apt's first error line.
apt_get() {
    local out status
    local -a st
    out=$(mktemp 2>/dev/null) || out=''
    { apt-get -o DPkg::Lock::Timeout=300 "$@" 2>&1 | tee "${out:-/dev/null}"; st=("${PIPESTATUS[@]}"); } || true
    status=${st[0]:-1}
    if [ "$status" -ne 0 ]; then
        INSTALLER_ERROR="$(apt_get_failure "$status" "$out" "$@")"
        echo -e ">>> $red_color${INSTALLER_ERROR}$default_color"
    fi
    [ -z "$out" ] || rm -f "$out"
    return "$status"
}

# "apt-get <step> failed (exit N): <apt's first E: line>", the step being the first non-option argument.
apt_get_failure() { # status output_file apt-get-args...
    local status="$1" out="$2" step='' arg reason=''
    shift 2
    for arg in "$@"; do
        case "$arg" in -*) ;; *) step="$arg"; break ;; esac
    done
    [ -z "$out" ] || reason=$(grep -m1 '^E: ' "$out" 2>/dev/null | cut -c1-300)
    printf 'apt-get %s failed (exit %s)%s' "${step:-command}" "$status" "${reason:+: ${reason}}"
}

# The run's one `apt-get update`: the scripts it runs skip theirs once it has (PANELALPHA_APT_UPDATED).
apt_update() {
    [ "${PANELALPHA_APT_UPDATED:-0}" = 1 ] && return 0
    apt_get update -y || return
    export PANELALPHA_APT_UPDATED=1
}

# A source this run added, read alone: the others were read by apt_update.
apt_update_source() { # <sources.list.d file>
    apt_get update -y -o Dir::Etc::sourcelist="$1" -o Dir::Etc::sourceparts=- -o APT::Get::List-Cleanup=0
}

ensure_packages() {
    local pkg install_packages=()
    for pkg in "$@"; do
        if ! dpkg -s "$pkg" >/dev/null 2>&1; then
            install_packages+=("$pkg")
        fi
    done
    if (( ${#install_packages[@]} )); then
        apt_get install -y "${install_packages[@]}"
    fi
}

check_disk_space() {
    local required_gb=15
    # A prepared image's clone already holds the engine and its images; what is left is the panel's deploy.
    if [ "$MIGRATE_V1" = 1 ] || [ "${FIRST_BOOT:-0}" = 1 ]; then
        required_gb=10
    elif [ "$ENGINE_OP" != update ]; then
        required_gb=20
    fi
    local required_bytes=$((required_gb * 1024 * 1024 * 1024))
    local available_bytes
    available_bytes=$(df -B1 / 2>/dev/null | awk 'NR==2 {print $4}')
    if [[ -z "$available_bytes" ]]; then
        echo_warning "Unable to determine available disk space."
        return 0
    fi
    if (( available_bytes < required_bytes )); then
        echo_error "Not enough disk space. Required: ${required_gb}G, available: $((available_bytes / 1024 / 1024 / 1024))G"
    fi
    echo_info "Disk space check passed (${required_gb}G required)."
}

before_install() {
    check_root
    echo_info "Updating repositories"

    apt_update
    if [ "$ENGINE_OP" != update ] && [ "$UPGRADE" = 1 ]; then
        apt_get upgrade -y
        apt_get autoremove -y
    elif [ "$UPGRADE" = 0 ]; then
        echo_warning "Skipping apt-get upgrade (--no-upgrade)"
    fi
    ensure_packages jq unzip lsb-release apt-transport-https ca-certificates curl ipcalc quota at
    # nft binds each port of the accounts' network to its container.
    # The package's own nftables.service ships disabled and must stay so: its
    # default config flushes every rule on the host, Docker's and ufw's too.
    ensure_packages nftables

    detect_distro

    echo_info "Detecting Linux Distribution"

    case $OS' '$VER in
    *"Debian GNU/Linux 12"*)
        echo_warning "Debian distribution detected: $OS $VER"
        SYSTEM='debian'
        ;;
    *"Debian GNU/Linux 13"*)
        echo_warning "Debian distribution detected: $OS $VER"
        SYSTEM='debian'
        ;;
    *"Ubuntu 22.04"*)
        echo_warning "Ubuntu distribution detected: $OS $VER"
        SYSTEM='ubuntu'
        ;;
    *"Ubuntu 24.04"*)
        echo_warning "Ubuntu distribution detected: $OS $VER"
        SYSTEM='ubuntu'
        ;;
    *"Ubuntu 26.04"*)
        echo_warning "Ubuntu distribution detected: $OS $VER"
        SYSTEM='ubuntu'
        ;;
    *)
        echo_error "Unsupported operating system. Supported systems: Debian GNU/Linux 12/13, Ubuntu 22.04/24.04/26.04. Detected system: $OS $VER"
        ;;
    esac

    echo_info "Preparing Installation Script"
}

get_hostname() {
    if [ -z "$PANELALPHA_HOST" ]; then
        PANELALPHA_HOST=$(hostname -I | cut -d' ' -f1)
        if [ "$PANELALPHA_HOST" = "" ]; then
            PANELALPHA_HOST=$(hostname 2>/dev/null)
            if [ "$PANELALPHA_HOST" = "" ]; then
                PANELALPHA_HOST=$(public_ipv4) || PANELALPHA_HOST=''
            fi
        fi
    fi

    if [ "$PANELALPHA_HOST" = "" -o "$PANELALPHA_HOST" = "(none)" ]; then
        echo_error "Unable to determine the hostname of your system!. Please consult the documentation for your system."
    fi

    echo_info "Found hostname: $PANELALPHA_HOST"
    if [ -z "$DOMAIN" ] && [[ "$PANELALPHA_HOST" == *.* ]] && ! echo "$PANELALPHA_HOST" | grep -qE '^[0-9a-fA-F:.]+$'; then
        DOMAIN="$PANELALPHA_HOST"
        echo_info "The Let's Encrypt certificate will be requested for ${DOMAIN}"
    fi
}

install_docker_engine() {
    local pkg missing=0
    for pkg in docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin; do
        if ! dpkg -s "$pkg" >/dev/null 2>&1; then
            missing=1
            break
        fi
    done
    if [ "$missing" = 0 ]; then
        echo_info "Docker is already installed."
        return 0
    fi
    apt_update
    ensure_packages ca-certificates curl gnupg
    mkdir -m 0755 -p /etc/apt/keyrings
    curl --proto '=https' --http1.1 -fsSL https://download.docker.com/linux/$SYSTEM/gpg | gpg --dearmor -o /etc/apt/keyrings/docker.gpg --yes
    echo \
        "deb [arch="$(dpkg --print-architecture)" signed-by=/etc/apt/keyrings/docker.gpg] https://download.docker.com/linux/$SYSTEM \
    "$(. /etc/os-release && echo "$VERSION_CODENAME")" stable" |
        tee /etc/apt/sources.list.d/docker.list >/dev/null
    apt_update_source sources.list.d/docker.list
    ensure_packages docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin
}

# Git URL for the engine tree. Prefer PANELALPHA_ENGINE_REPO (credentials may be
# embedded).
download_engine_from_repository() {
    local safe
    safe=$(redact_repo_url "$ENGINE_REPO")
    echo_warning "Please wait, cloning ${safe} (ref ${PANELALPHA_ENGINE_VERSION})..."
    mkdir -p "$INSTALL_DIR"
    rm -rf "$INSTALL_DIR/src"

    command -v git >/dev/null 2>&1 || apt_get install git -y

    export GIT_TERMINAL_PROMPT=0
    # The whole history, without old file contents: list_dropped_engine_files reads it.
    if take_handed_engine_clone "$INSTALL_DIR/src"; then
        echo_info "Using the clone the downloader made (${PANELALPHA_ENGINE_CLONE})"
    elif ! git clone --filter=blob:none --single-branch --branch "$PANELALPHA_ENGINE_VERSION" \
        "$ENGINE_REPO" "$INSTALL_DIR/src" >/dev/null 2>&1; then
        echo_error "Could not clone ${safe} (ref ${PANELALPHA_ENGINE_VERSION})"
    fi
    # Persist the tip commit for update comparisons (v1 zip packages shipped this
    # file; git installs must recreate it before .git is removed).
    local tip_sha
    tip_sha=$(git -C "$INSTALL_DIR/src" rev-parse HEAD 2>/dev/null | tr -d '\r\n' || true)
    TARGET_BEHIND_RUNNING=0
    if engine_tree_on_host; then
        list_dropped_engine_files "$INSTALL_DIR/src" "$INSTALL_DIR/dropped-files"
        ! target_behind_running_commit "$INSTALL_DIR/src" || TARGET_BEHIND_RUNNING=1
        list_shipped_modsecurity_rules "$INSTALL_DIR/src" "$INSTALL_DIR/modsecurity-shipped"
    else
        : >"$INSTALL_DIR/dropped-files"
        : >"$INSTALL_DIR/modsecurity-shipped"
    fi
    rm -rf "$INSTALL_DIR/src/.git"
    if [ -n "$tip_sha" ]; then
        printf '%s\n' "$tip_sha" >"$INSTALL_DIR/src/version"
    fi
    echo_info "Success! Package has been downloaded"
}

# The clone the downloader (panelalpha-installer.sh) made to read this installer from, PANELALPHA_ENGINE_CLONE, moved
# into place instead of cloning the engine a second time. Taken only when it is what this run would clone: the same
# repository and ref, its whole history, the whole tree checked out and unchanged, and readable by
# everyone (a downloader run under umask 077 makes it readable by root alone, which core cannot serve).
take_handed_engine_clone() { # <where the clone goes>
    local dir=${PANELALPHA_ENGINE_CLONE:-} ref=$PANELALPHA_ENGINE_VERSION target
    [ -n "$dir" ] && [ -d "$dir/.git" ] || return 1
    [ "$(git -C "$dir" remote get-url origin 2>/dev/null)" = "$ENGINE_REPO" ] || return 1
    [ "$(git -C "$dir" rev-parse --is-shallow-repository 2>/dev/null)" = false ] || return 1
    [ "$(git -C "$dir" config --bool core.sparseCheckout 2>/dev/null)" != true ] || return 1
    target=$(git -C "$dir" rev-parse -q --verify "refs/remotes/origin/${ref}^{commit}" 2>/dev/null ||
        git -C "$dir" rev-parse -q --verify "refs/tags/${ref}^{commit}" 2>/dev/null) || return 1
    [ "$(git -C "$dir" rev-parse HEAD 2>/dev/null)" = "$target" ] || return 1
    [ -z "$(git -C "$dir" status --porcelain 2>/dev/null)" ] || return 1
    [ -z "$(find "$dir" -path "$dir/.git" -prune -o ! -perm -o=r -print -quit 2>/dev/null)" ] || return 1
    mkdir -p "$(dirname "$1")" && rm -rf "$1" && mv "$dir" "$1"
}

# An engine tree is on this host, so the history tells what an earlier release left and whether this one is older.
# A first install has none: nothing to drop, no ruleset to bring up to date, nothing running to compare with.
engine_tree_on_host() {
    [ -n "$(ls -A "${PANELALPHA_DIR}/shared-hosting" 2>/dev/null)" ]
}

# True when the clone's commit is an ancestor of the running one; unknown or diverged is false.
target_behind_running_commit() { # <clone>
    local running
    running=$(tr -d '\r\n' 2>/dev/null <"${PANELALPHA_DIR}/shared-hosting/version") || return 1
    [[ $running =~ ^[0-9a-f]{40}$ ]] || return 1
    [ "$(git -C "$1" rev-parse HEAD 2>/dev/null)" != "$running" ] || return 1
    git -C "$1" cat-file -e "${running}^{commit}" 2>/dev/null ||
        git -C "$1" fetch -q --filter=blob:none origin "$running" >/dev/null 2>&1 || return 1
    git -C "$1" merge-base --is-ancestor HEAD "$running" 2>/dev/null
}

# core runs the tree's core/ instead of the code built into its image: CORE_CODE=source in .env, which --from-source
# writes and every later run keeps.
core_runs_from_tree() {
    [ "${FROM_SOURCE:-0}" = 1 ] || grep -qE "^CORE_CODE=[\"']?source" "$PANELALPHA_DIR/shared-hosting/.env" 2>/dev/null
}

# The vendor tree a core run from the tree needs, dev packages included, as bootstrap-from-source.sh installs it. A
# core run from its image has its packages built in, and needs none.
install_composer_dependencies() {
    remove_retired_composer_images
    core_runs_from_tree || return 0
    echo_info "Installing core's composer packages for the tree it runs from"
    [ -n "$ENGINE_CORE_IMAGE" ] || echo_error "The engine's core image is not known, so composer cannot run"
    composer_in_core_image "$ENGINE_CORE_IMAGE" "$PANELALPHA_DIR/shared-hosting/core" \
        install --no-interaction --no-progress --optimize-autoloader ||
        echo_error "composer install failed; core has no vendor tree"
}

# --from-source: the engine's .env says so, and every later run keeps running core from the tree.
record_core_runs_from_tree() { # <.env>
    [ "${FROM_SOURCE:-0}" = 1 ] || return 0
    sed -i '/^#\?CORE_CODE=/d' "$1"
    [ -z "$(tail -c1 "$1")" ] || echo "" >>"$1"
    echo "CORE_CODE=source" >>"$1"
}

# The composer images earlier releases ran composer in, 800 MB each, once no container uses them.
remove_retired_composer_images() {
    local image
    for image in "${RETIRED_COMPOSER_IMAGES[@]}"; do
        docker image inspect "$image" >/dev/null 2>&1 || continue
        [ -z "$(docker ps -aq --filter "ancestor=${image}" 2>/dev/null)" ] || continue
        docker rmi "$image" >/dev/null 2>&1 && echo_info "Removed ${image}, which composer no longer runs in"
    done
    return 0
}

download_panelalpha_engine() {
    if [ "${FIRST_BOOT:-0}" = 1 ]; then
        take_prepared_engine_source
        return
    fi
    if [ -z "$ENGINE_REPO" ]; then
        echo_error "No engine source configured. Set PANELALPHA_ENGINE_REPO (or use: curl --proto '=https' -fsSL https://get.panelalpha.com/engine | sh)"
    fi
    download_engine_from_repository
    [ "${PREPARE_IMAGE:-0}" != 1 ] || keep_engine_source_for_image
}

# The release --prepare-image installed, kept so the first boot installs it again without a download.
keep_engine_source_for_image() {
    rm -rf "$PREPARED_IMAGE_DIR/engine-src"
    mkdir -p "$PREPARED_IMAGE_DIR"
    cp -a "$INSTALL_DIR/src" "$PREPARED_IMAGE_DIR/engine-src"
}

take_prepared_engine_source() {
    [ -d "$PREPARED_IMAGE_DIR/engine-src" ] ||
        echo_error "${PREPARED_IMAGE_DIR}/engine-src is missing: this host was not prepared with --prepare-image"
    echo_info "Using the release this image was prepared with"
    mkdir -p "$INSTALL_DIR"
    rm -rf "$INSTALL_DIR/src"
    cp -a "$PREPARED_IMAGE_DIR/engine-src" "$INSTALL_DIR/src"
    : >"$INSTALL_DIR/dropped-files"
    : >"$INSTALL_DIR/modsecurity-shipped"
    TARGET_BEHIND_RUNNING=0
}

# Host state: never deleted by an update, whatever an older release shipped at
# that path. The same paths deploy-from-source.sh keeps out of its upload.
ENGINE_HOST_STATE=(
    .git .idea .aider-desk .aider.input.history .github .claude
    .env .env-core version crt
    core/.env core/.env.backup core/.env.pae-backup
    users logs webserver-logs webserver-config
    nginx-proxy-conf.d nginx-proxy-logs
    pureftpd data awstats-config awstats-data litespeed-config build
    scripts/monit.conf scripts/monit-script.sh
    docker-compose.yml-webserver docker-compose.override.yml
    docker-compose.yml-php-server docker-compose.yml-webserver.pre-php-server
    docker-compose.yml-proxy-internal
    config/logrotate config/exim config/modsecurity config/sftp config/pure-ftpd
    config/tenant-api-access
    core/config/logrotate core/config/exim core/config/modsecurity
    core/config/sftp core/config/pure-ftpd
    core/vendor core/storage core/bootstrap/cache
    tests/coverage
    tests/api/node_modules tests/api/.playwright tests/api/test-results tests/api/playwright-report
    tests/api/env/.env 'tests/api/env/.env.*'
    scripts/tools/dind-test/vendor
)

engine_host_state() { # <path relative to the engine dir>
    local s
    for s in "${ENGINE_HOST_STATE[@]}"; do
        # shellcheck disable=SC2053 # a pattern, as rsync reads it
        [[ $1 == $s || $1 == $s/* ]] && return 0
    done
    return 1
}

# Every path this release's history tracked that the release itself does not,
# with each version of it the history holds ("<mode> <blob id> <path>", NUL
# ended): what an earlier release can have left on the host, and what its copy
# looks like. Needs the clone's .git, but only commits and trees, no contents.
list_dropped_engine_files() { # <clone> <list to write>
    local meta path side
    local -a f
    local -A current=() seen=()
    rm -f "$2"
    # -m: a merge can drop a file only its second parent had.
    if [ "$(git -C "$1" rev-parse --is-shallow-repository 2>/dev/null)" != false ] ||
        ! git -C "$1" ls-tree -r -z --name-only HEAD >"$2.current" 2>/dev/null ||
        ! git -C "$1" rev-list HEAD >"$2.revs" 2>/dev/null ||
        ! git -C "$1" diff-tree --stdin -r -m --root -z --raw --no-abbrev --no-commit-id \
            <"$2.revs" >"$2.raw" 2>/dev/null; then
        rm -f "$2.current" "$2.revs" "$2.raw"
        echo_warning "Could not read the engine's history; files earlier releases shipped and this one does not stay in place"
        return 0
    fi
    while IFS= read -r -d '' path; do current[$path]=1; done <"$2.current"
    # Each change is ":<old mode> <new mode> <old id> <new id> <status>", then the path.
    while IFS= read -r -d '' meta && IFS= read -r -d '' path; do
        [ -n "$path" ] && [ -z "${current[$path]+x}" ] || continue
        f=(${meta#:})
        for side in "${f[0]} ${f[2]}" "${f[1]} ${f[3]}"; do
            case "$side" in 000000* | 160000* | *" 0000000000000000000000000000000000000000") continue ;; esac
            [ -z "${seen[$side $path]+x}" ] || continue
            seen[$side $path]=1
            printf '%s\0' "$side $path"
        done
    done <"$2.raw" >"$2"
    rm -f "$2.current" "$2.revs" "$2.raw"
}

# "<blob id> <path>" for every version of each ModSecurity ruleset file in the clone's history.
list_shipped_modsecurity_rules() { # <clone> <list to write>
    local rulesets=templates/config/modsecurity/rulesets meta path side
    local -a f
    rm -f "$2"
    if [ "$(git -C "$1" rev-parse --is-shallow-repository 2>/dev/null)" != false ] ||
        ! git -C "$1" rev-list HEAD >"$2.revs" 2>/dev/null ||
        ! git -C "$1" diff-tree --stdin -r -m --root -z --raw --no-abbrev --no-commit-id \
            -- "$rulesets" <"$2.revs" >"$2.raw" 2>/dev/null; then
        rm -f "$2.revs" "$2.raw"
        echo_warning "Could not read the engine's history; ModSecurity rule files an earlier release shipped are not brought up to date"
        return 0
    fi
    while IFS= read -r -d '' meta && IFS= read -r -d '' path; do
        f=(${meta#:})
        for side in "${f[0]} ${f[2]}" "${f[1]} ${f[3]}"; do
            case "$side" in 100644\ * | 100755\ *) printf '%s %s\n' "${side#* }" "${path#"$rulesets"/}" ;; esac
        done
    done <"$2.raw" | LC_ALL=C sort -u >"$2"
    rm -f "$2.revs" "$2.raw"
}

# Host paths running containers bind-mount, resolved.
running_bind_sources() {
    local src
    docker ps -q 2>/dev/null |
        xargs -r docker inspect -f '{{range .Mounts}}{{if eq .Type "bind"}}{{println .Source}}{{end}}{{end}}' 2>/dev/null |
        while IFS= read -r src; do
            [ -z "$src" ] || realpath -m -- "$src"
        done
}

# cp writes into an existing file, so a library a running service has loaded changes under it and every worker
# crashes. A file a running container mounts is renamed into place instead, or left alone when it is the same.
place_mounted_engine_files() { # <src> <engine dir>
    local root src rel
    [ -d "$2" ] || return 0
    root=$(cd "$2" && pwd -P)
    while IFS= read -r src; do
        case "$src" in "$root"/*) ;; *) continue ;; esac
        rel=${src#"$root"/}
        [ -f "$1/$rel" ] && [ ! -L "$1/$rel" ] && [ -f "$src" ] && [ ! -L "$src" ] || continue
        if ! cmp -s -- "$1/$rel" "$src"; then
            cp --preserve=mode -- "$1/$rel" "$src.pa-new" && mv -f -- "$src.pa-new" "$src" || continue
            # The rename gives the file a new inode; the container keeps the one it started
            # with until it is restarted.
            ENGINE_MOUNTED_FILES_REPLACED+=("$src")
            echo "Replaced $rel, which a running container mounts"
        fi
        rm -f -- "${1:?}/$rel"
    done < <(running_bind_sources)
}

# Copying a release over the old tree keeps every file the release dropped, and
# dropped code keeps running. Removes those files, and folders they leave empty,
# but only a file that is still a copy some release shipped: operator files,
# host state, anything reached through a link and files a running container
# mounts stay.
# Docker makes an empty folder where a file it bind-mounts is missing, and cp cannot put a file over a folder.
folders_at_shipped_files() { # <src> <engine dir>
    local rel
    [ -d "$1" ] && [ -d "$2" ] || return 0
    while IFS= read -r -d '' rel; do
        rel=${rel#./}
        engine_host_state "$rel" && continue
        [ -d "$2/$rel" ] && [ ! -L "$2/$rel" ] && printf '%s\0' "$rel"
    done < <(cd "$1" && find . ! -type d -print0)
}

# Before anything is changed: a folder there holding more than files earlier releases shipped stops the update.
refuse_folders_at_shipped_files() { # <src> <engine dir> <dropped list>
    local rel rec path
    local -a full=()
    local -A dropped=()
    if [ -s "$3" ]; then
        while IFS= read -r -d '' rec; do
            path=${rec#* } path=${path#* }
            dropped[$path]=1
        done <"$3"
    fi
    while IFS= read -r -d '' rel; do
        while IFS= read -r -d '' path; do
            path=${path#./}
            [ -n "${dropped[$rel/$path]+x}" ] && continue
            full+=("$rel")
            break
        done < <(cd "$2/$rel" && find . ! -type d -print0)
    done < <(folders_at_shipped_files "$1" "$2")
    [ "${#full[@]}" = 0 ] ||
        echo_error "This release ships a file where the engine has a folder that is not empty: ${full[*]}. Move it out of ${2} and run the update again; nothing was changed"
}

remove_empty_folders_at_shipped_files() { # <src> <engine dir>
    local rel
    while IFS= read -r -d '' rel; do
        rmdir -- "${2:?}/$rel" 2>/dev/null && echo "Removed the empty folder $rel, where this release ships a file"
    done < <(folders_at_shipped_files "$1" "$2")
}

# cp writes a file through a link at its place, into whatever the link names.
replace_links_shipped_as_files() { # <src> <engine dir>
    local rel
    [ -d "$1" ] && [ -d "$2" ] || return 0
    while IFS= read -r -d '' rel; do
        rel=${rel#./}
        engine_host_state "$rel" && continue
        [ -L "$2/$rel" ] || continue
        rm -f -- "${2:?}/$rel" && echo "Replaced the link $rel with the file this release ships"
    done < <(cd "$1" && find . -type f -print0)
}

remove_dropped_engine_files() { # <list> <engine dir>
    local root rec mode oid path dir real have src removed=0 kept=0
    local -a order=()
    local -A shipped=() mounted=()
    [ -s "$1" ] && [ -d "$2" ] || return 0
    root=$(cd "$2" && pwd -P)
    while IFS= read -r src; do
        mounted[$src]=1
    done < <(running_bind_sources)
    while IFS= read -r -d '' rec; do
        mode=${rec%% *} rec=${rec#* }
        oid=${rec%% *} path=${rec#* }
        [ -n "${shipped[$path]+x}" ] || order+=("$path")
        shipped[$path]+=" $mode:$oid"
    done <"$1"
    for path in "${order[@]}"; do
        case "/$path/" in */../* | */./* | *//*) continue ;; esac
        engine_host_state "$path" && continue
        [ -f "$root/$path" ] || [ -L "$root/$path" ] || continue
        # ${path%/*}, not $(dirname): a command substitution drops a name's last newline.
        dir=.
        [ "${path#*/}" = "$path" ] || dir=${path%/*}
        real=$(cd "$root/$dir" 2>/dev/null && pwd -P && echo x) || continue
        real=${real%$'\n'x}
        [ "$dir" = . ] && have=$root || have=$root/$dir
        if [ "$real" != "$have" ]; then
            echo "Kept $path: its folder is reached through a link"
            kept=$((kept + 1))
            continue
        fi
        if [ -n "${mounted[$root/$path]+x}" ]; then
            echo "Kept $path: a running container mounts it"
            kept=$((kept + 1))
            continue
        fi
        # GIT_DIR: never the repository of the directory the installer runs from;
        # a broken worktree or a sha256 one there would fail or miss every hash.
        if [ -L "$root/$path" ]; then
            have=$(printf '%s' "$(readlink "$root/$path")" | GIT_DIR=/nonexistent git hash-object --stdin 2>/dev/null) &&
                have="120000:$have" || have=''
        else
            have=$(GIT_DIR=/nonexistent git hash-object --no-filters "$root/$path" 2>/dev/null) || have=''
            case "${shipped[$path]} " in *" 100755:$have "*) have="100755:$have" ;; *) have="100644:$have" ;; esac
            [ "$have" != 100644: ] || have=''
        fi
        if [ -z "$have" ]; then
            echo "Kept $path: could not hash it"
            kept=$((kept + 1))
            continue
        fi
        case "${shipped[$path]} " in
        *" $have "*) ;;
        *)
            echo "Kept $path: not a copy any release shipped"
            kept=$((kept + 1))
            continue
            ;;
        esac
        rm -f -- "$root/$path" || continue
        echo "Removed $path"
        removed=$((removed + 1))
        while [ "$dir" != . ] && rmdir -- "$root/$dir" 2>/dev/null; do
            [ "${dir#*/}" = "$dir" ] && dir=. || dir=${dir%/*}
        done
    done
    [ "$removed" = 0 ] || echo_info "Removed ${removed} file(s) that earlier releases shipped and this one does not"
    [ "$kept" = 0 ] || echo_info "Kept ${kept} file(s) at paths earlier releases used, for the reasons above"
}

# A clone's first boot finds the release it installs already in place: --prepare-image installed it and --seal keeps the
# engine's own files, removing only host state, where a release ships nothing but .gitkeep.
image_release_in_place() {
    [ "${FIRST_BOOT:-0}" = 1 ] || return 1
    local prepared
    prepared=$(prepared_image_value ENGINE_COMMIT)
    [ -n "$prepared" ] &&
        [ "$(tr -d '\r\n' <"$PANELALPHA_DIR/shared-hosting/version" 2>/dev/null)" = "$prepared" ] &&
        [ "$(tr -d '\r\n' <"$INSTALL_DIR/src/version" 2>/dev/null)" = "$prepared" ]
}

unzip_panelalpha_engine() {
    if image_release_in_place; then
        echo_info "The release this image was prepared with is already in place"
        return 0
    fi
    if [ ! -d "$INSTALL_DIR/src" ]; then
        echo_error "Engine tree missing under ${INSTALL_DIR}/src (expected a git clone)"
    fi
    # The repository's agent setup is for people working on the engine, not for
    # a host, and a .claude/skills folder an older release left cannot take the
    # link this one has. The host's own .claude is host state and stays.
    rm -rf "$INSTALL_DIR/src/.claude"
    refuse_folders_at_shipped_files "$INSTALL_DIR/src" "$PANELALPHA_DIR/shared-hosting" "$INSTALL_DIR/dropped-files"
    if [ "${ENGINE_OP:-}" = update ]; then
        snapshot_engine_tree "$INSTALL_DIR/src" "$PANELALPHA_DIR/shared-hosting" "$INSTALL_DIR/dropped-files" "$ENGINE_SNAPSHOT_DIR" ||
            echo_error "Could not save the files the update replaces; the engine was not changed"
        ENGINE_SNAPSHOT_ARMED=1
    fi
    # Before the copy: a file that became a folder, or the other way round,
    # would stop cp.
    remove_dropped_engine_files "$INSTALL_DIR/dropped-files" "$PANELALPHA_DIR/shared-hosting"
    remove_empty_folders_at_shipped_files "$INSTALL_DIR/src" "$PANELALPHA_DIR/shared-hosting"
    replace_links_shipped_as_files "$INSTALL_DIR/src" "$PANELALPHA_DIR/shared-hosting"
    replace_running_updaters "$INSTALL_DIR/src" "$PANELALPHA_DIR/shared-hosting"
    place_mounted_engine_files "$INSTALL_DIR/src" "$PANELALPHA_DIR/shared-hosting"
    hold_engine_version "$PANELALPHA_DIR/shared-hosting" "$INSTALL_DIR/src"
    # --preserve=mode also repairs files an earlier run left with the wrong mode;
    # a plain cp keeps the existing file's mode.
    cp -Rf --preserve=mode "$INSTALL_DIR/src/." "$PANELALPHA_DIR/shared-hosting/"
    put_held_engine_version "$PANELALPHA_DIR/shared-hosting"
    hand_engine_files_to_root "$PANELALPHA_DIR"
}

# shared-hosting/version names the release that finished installing. The copy keeps the running release's file (an
# install has none yet); commit_engine_version writes the new one once the run has finished, so a run stopped before
# that is repeated by the next one.
hold_engine_version() { # <engine dir> <src>
    ENGINE_TARGET_VERSION=$(cat "$2/version" 2>/dev/null || true)
    ENGINE_HELD_VERSION=''
    ENGINE_HELD_VERSION_PRESENT=0
    if [ -f "$1/version" ]; then
        ENGINE_HELD_VERSION=$(cat "$1/version")
        ENGINE_HELD_VERSION_PRESENT=1
    fi
}

put_held_engine_version() { # <engine dir>
    [ -n "${ENGINE_TARGET_VERSION:-}" ] || return 0
    if [ "${ENGINE_HELD_VERSION_PRESENT:-0}" = 1 ]; then
        printf '%s\n' "$ENGINE_HELD_VERSION" >"$1/version"
    else
        rm -f -- "$1/version"
    fi
}

commit_engine_version() {
    [ -n "${ENGINE_TARGET_VERSION:-}" ] || return 0
    printf '%s\n' "$ENGINE_TARGET_VERSION" >"$PANELALPHA_DIR/shared-hosting/version"
}

# The root broker refuses engine files anyone but root can write, and runs its own code from dockerfiles/; links are
# skipped, chown follows them.
hand_engine_files_to_root() { # <panelalpha dir>
    local engine="$1/shared-hosting"
    {
        chown root:root "$1" "$engine" && chmod go-w "$1" "$engine" &&
            find "$engine/scripts" ! -type l -exec chown root:root {} + -exec chmod go-w {} + &&
            { [ ! -d "$engine/dockerfiles" ] ||
                find "$engine/dockerfiles" ! -type l -exec chown root:root {} + -exec chmod go-w {} +; } &&
            hand_engine_host_files_to_root "$engine"
    } || echo_warning "Could not leave the engine's scripts and compose files in ${engine} writable by root alone; the root broker refuses them until it is"
}

# The files the broker reads beside the engine's compose file, and the account compose files below users/. A release
# ships none of them but users/.gitkeep, so a source deploy (bootstrap-from-source.sh) runs this too: its upload skips
# them and they keep whatever mode an earlier upload, a workstation's tar or a 002 umask gave them.
hand_engine_host_files_to_root() { # <engine dir>
    find "$1" -mindepth 1 -maxdepth 1 -type f \( -name '*.sh' -o -name '*compose*.y*ml*' -o -name .env \) \
        -exec chown root:root {} + -exec chmod go-w {} + &&
        hand_account_compose_files "$1/users"
}

hand_account_compose_files() { # <users dir>
    [ -d "$1" ] || return 0
    hand_engine_written_directory "$1" &&
        find "$1" -maxdepth 1 -type d -exec chmod go-w {} + &&
        find "$1" -mindepth 2 -maxdepth 2 -type f -name docker-compose.yml -exec chmod go-w {} +
}

# A directory the root broker reads compose files through must belong to root or to the engine (www-data, 33). A tree
# uploaded from a workstation can leave it at the workstation's uid, and `cp -Rf --preserve=mode` keeps an existing
# directory's owner. Handing it to root is safe: the broker makes each account's directory below it as root.
hand_engine_written_directory() { # <dir>
    local owner
    owner=$(stat -c %u -- "$1") || return 1
    [ "$owner" = 0 ] || [ "$owner" = 33 ] || chown root:root "$1"
}

# bash reads the running updater as it goes, so it is renamed in, never rewritten. So is this installer: an update
# run as shared-hosting/scripts/installer.sh would otherwise go on reading the new release's text at the old offset.
replace_running_updaters() { # <src> <engine dir>
    local f
    for f in updater.sh scripts/updater.sh scripts/installer.sh; do
        [ -f "$1/$f" ] && [ -f "$2/$f" ] || continue
        cp --preserve=mode "$1/$f" "$2/$f.new" && mv -f "$2/$f.new" "$2/$f"
    done
}

# Rewritten after the copy rather than by it, so kept whole: Laravel's caches, by a core that runs from the tree
# (CORE_CODE=source) or by a release before this one, which did. core/vendor is no longer rewritten: core's packages are
# in its image, and the vendor/ an older release installed stays as it was, for a rollback to that release.
ENGINE_REBUILT_DIRS=(core/bootstrap/cache)

# Saves what copying <src> over <engine dir> replaces, and no more: every file the copy overwrites or the
# dropped-file pass may remove, the files and folders the copy adds, and the folders rewritten after it.
# Host state is not in a release, so storage, users and logs are never copied.
snapshot_engine_tree() { # <src> <engine dir> <dropped list> <snapshot dir>
    local path rec dir
    local -a prune=()
    rm -rf "$4"
    mkdir -p "$4/dirs" || return 1
    : >"$4/replaced"
    : >"$4/added"
    : >"$4/added-dirs"
    for dir in "${ENGINE_REBUILT_DIRS[@]}"; do prune+=(-path "./$dir" -prune -o); done
    (cd "$1" && find . -mindepth 1 "${prune[@]}" -print0) | while IFS= read -r -d '' path; do
        path=${path#./}
        if [ -d "$1/$path" ] && [ ! -L "$1/$path" ]; then
            [ -e "$2/$path" ] || [ -L "$2/$path" ] || printf '%s\0' "$path" >>"$4/added-dirs"
        elif [ -f "$2/$path" ] || [ -L "$2/$path" ]; then
            printf '%s\0' "$path" >>"$4/replaced"
        elif [ ! -e "$2/$path" ]; then
            printf '%s\0' "$path" >>"$4/added"
        fi
    done
    if [ -s "$3" ]; then
        while IFS= read -r -d '' rec; do
            path=${rec#* } path=${path#* }
            case "/$path/" in */../* | */./* | *//*) continue ;; esac
            engine_host_state "$path" && continue
            if [ -f "$2/$path" ] || [ -L "$2/$path" ]; then printf '%s\0' "$path" >>"$4/replaced"; fi
        done <"$3"
    fi
    tar -C "$2" --null -T "$4/replaced" -cf "$4/files.tar" || return 1
    for dir in "${ENGINE_REBUILT_DIRS[@]}"; do
        [ -d "$2/$dir" ] || continue
        mkdir -p "$4/dirs/$(dirname "$dir")" && cp -a "$2/$dir" "$4/dirs/$dir" || return 1
    done
    touch "$4/armed"
}

# Undoes the copy a snapshot was taken for: what it added goes, and what it replaced or removed comes back.
restore_engine_tree() { # <engine dir> <snapshot dir>
    local path dir
    [ -f "$2/armed" ] || return 0
    while IFS= read -r -d '' path; do
        rm -f -- "$1/$path"
    done <"$2/added"
    sort -zr "$2/added-dirs" | while IFS= read -r -d '' path; do
        rmdir -- "$1/$path" 2>/dev/null || true
    done
    tar -C "$1" -xpf "$2/files.tar" || return 1
    for dir in "${ENGINE_REBUILT_DIRS[@]}"; do
        [ -d "$2/dirs/$dir" ] || continue
        rm -rf -- "${1:?}/$dir" && mv -- "$2/dirs/$dir" "$1/$dir" || return 1
    done
    rm -rf -- "$2"
}

# From here a rollback restarts the stack on the restored release as well.
mark_engine_stack_touched() {
    [ "$ENGINE_SNAPSHOT_ARMED" = 1 ] || return 0
    touch "$ENGINE_SNAPSHOT_DIR/stack-touched"
}

# Puts the release a snapshot holds back in place, and its stack once the new release's had started.
restore_previous_release() {
    local touched=0 path
    enter_engine_maintenance
    [ ! -f "$ENGINE_SNAPSHOT_DIR/stack-touched" ] || touched=1
    restore_moved_front "$PANELALPHA_DIR/shared-hosting" "$ENGINE_SNAPSHOT_DIR"
    restore_engine_tree "$PANELALPHA_DIR/shared-hosting" "$ENGINE_SNAPSHOT_DIR" || return 1
    # A restored file keeps the release's mtime, which is older than the container that started on the failed
    # release's copy: restart_services_mounting_changed_files reads a newer file, so touch what this update replaced.
    if [ "$touched" = 1 ] && [ -n "${ENGINE_MOUNTED_FILES_REPLACED+x}" ]; then
        for path in "${ENGINE_MOUNTED_FILES_REPLACED[@]}"; do
            [ ! -f "$path" ] || touch -- "$path"
        done
    fi
    [ "$touched" = 0 ] || start_engine_stack
}

# A failure after the copy leaves the previous release running, not half of each.
rollback_engine_update() { # <exit code>
    [ "$1" != 0 ] && [ "$ENGINE_SNAPSHOT_ARMED" = 1 ] || return 0
    ENGINE_SNAPSHOT_ARMED=0
    echo_warning "The update failed after replacing the engine's files; putting the previous release back"
    if restore_previous_release; then
        ENGINE_ROLLBACK='the previous release was restored'
        ENGINE_ROLLBACK_RESULT=rolled_back
    else
        ENGINE_ROLLBACK="restoring the previous release failed as well; its files stay in ${ENGINE_SNAPSHOT_DIR} and the next update puts them back first"
    fi
    echo_warning "$ENGINE_ROLLBACK"
}

# An update killed after its copy leaves its snapshot behind, armed: the next one restores it before anything else.
restore_interrupted_update() {
    [ -f "$ENGINE_SNAPSHOT_DIR/armed" ] || return 0
    echo_warning "An earlier update stopped after replacing the engine's files; putting its previous release back first"
    restore_previous_release ||
        echo_error "Could not put back the release an earlier update replaced; its files are in ${ENGINE_SNAPSHOT_DIR}"
    leave_engine_maintenance
}

# The new release runs and has migrated: a later failure leaves it in place rather than roll the code back under it.
discard_engine_snapshot() {
    ENGINE_SNAPSHOT_ARMED=0
    rm -rf "$ENGINE_SNAPSHOT_DIR"
}

# The get.panelalpha.com wrapper saves this script as engine-installer.sh, the copy a host is updated with again, and
# refreshes it only when the wrapper itself runs: without this the next update runs an old installer.
# mv, not cp: this run may be that very file, and bash reads it while it runs.
refresh_saved_installer() { # [<panelalpha dir>]
    local dir=${1:-$PANELALPHA_DIR} saved release tmp
    saved="$dir/engine-installer.sh"
    release="$dir/shared-hosting/scripts/installer.sh"
    [ -f "$saved" ] && [ ! -L "$saved" ] && [ -f "$release" ] || return 0
    cmp -s -- "$release" "$saved" && return 0
    tmp="$saved.pa-new"
    if cp -- "$release" "$tmp" && chmod --reference="$saved" -- "$tmp" && mv -f -- "$tmp" "$saved"; then
        echo_info "Replaced ${saved} with this release's installer"
    else
        rm -f -- "$tmp"
        echo_warning "Could not replace ${saved} with this release's installer; run the next update through get.panelalpha.com"
    fi
}

generate_ssl_cert() {
    mkdir -p /opt/panelalpha/shared-hosting/crt
    if [[ -f /opt/panelalpha/shared-hosting/crt/server.cert && -f /opt/panelalpha/shared-hosting/crt/server.key ]]; then
        echo "SSL certificate already exists."
        return 0
    fi
    resolve_host_ipv4
    CERT_IP=$HOST_IPV4
    # The address has to appear in the SAN list, not just the CN: Node (so Claude
    # Code) and Go both verify the URL host against the SAN and reject a cert
    # that names it only in the CN. Without this, no client can reach the engine
    # over the self-signed cert except by disabling verification entirely.
    CERT_SAN="IP:${CERT_IP},IP:127.0.0.1,DNS:localhost"
    if [ ! -z "${PANELALPHA_HOST}" ] && ! echo "${PANELALPHA_HOST}" | grep -qE '^[0-9a-fA-F:.]+$'; then
        CERT_SAN="${CERT_SAN},DNS:${PANELALPHA_HOST}"
    fi
    # --domain is the name the engine's API is handed out under, and it stays on this
    # certificate until Let's Encrypt issues one for it, which a private address never gets.
    if [ -n "${DOMAIN}" ] && [ "${DOMAIN}" != "${PANELALPHA_HOST}" ] && ! is_ip_address "${DOMAIN}"; then
        CERT_SAN="${CERT_SAN},DNS:${DOMAIN}"
    fi
    openssl req -new -x509 -days 365 -nodes -out /opt/panelalpha/shared-hosting/crt/server.cert -keyout /opt/panelalpha/shared-hosting/crt/server.key -subj "/C=US/ST=ST/L=L/O=O/OU=Org/CN=${CERT_IP}" -addext "subjectAltName=${CERT_SAN}"
}

# Every artisan call talks to the core database, and it is not always ready when
# we ask: MySQL is still running initdb right after 'up -d', and any Docker
# restart takes the whole stack down with it. Bounded, so a stack that never
# comes up fails the run instead of hanging on it forever.
wait_for_database() {
    local timeout=${1:-600}
    local waited=0
    while ! docker compose -f /opt/panelalpha/shared-hosting/docker-compose.yml exec -T core php artisan system:database:test 2>/dev/null | grep -q "Test successful"; do
        if [ "$waited" -ge "$timeout" ]; then
            echo_error "The core database did not become reachable within ${timeout}s"
        fi
        echo "Waiting for the core database..."
        sleep 5
        waited=$((waited + 5))
    done
}

# Releases up to 2.5.5.2 recorded a link-local address on a host with no other IPv6.
default_ipv6_is_link_local() {
    docker compose -f /opt/panelalpha/shared-hosting/docker-compose.yml exec -T core php artisan settings:get default_ipv6 2>/dev/null |
        tr -d '\r' | tail -n 1 | grep -qiE '^fe[89ab]'
}

# nginx does not start on a configuration an earlier run rendered with that address, and the render that drops it
# comes after the start. Written in place: a container has the file mounted by its inode.
drop_link_local_listeners() { # <webserver-config dir>
    local file kept
    while IFS= read -r file; do
        kept=$(sed -E '/^[[:space:]]*listen[[:space:]]+\[[Ff][Ee][89AaBb][^]]*\]/d' "$file") || continue
        printf '%s\n' "$kept" >"$file"
        echo_info "Removed the link-local IPv6 listeners from ${file##*/webserver-config/}"
    done < <(grep -rlEi '^[[:space:]]*listen[[:space:]]+\[fe[89ab]' "$1/nginx" "$1/nginx-proxy" 2>/dev/null)
}

set_default_ip() {
    wait_for_database
    if docker compose -f /opt/panelalpha/shared-hosting/docker-compose.yml exec -T core php artisan settings:exists default_ipv4; then
        echo "Default IPv4 already set"
    else
        resolve_host_ipv4
        IPV4=$HOST_IPV4
        docker compose -f /opt/panelalpha/shared-hosting/docker-compose.yml exec -T core php artisan settings:set default_ipv4 "${IPV4}"
    fi

    if docker compose -f /opt/panelalpha/shared-hosting/docker-compose.yml exec -T core php artisan settings:exists default_ipv6 &&
        ! default_ipv6_is_link_local; then
        echo "Default IPv6 already set"
    else
        IPV6=$(route_source_ipv6)
        docker compose -f /opt/panelalpha/shared-hosting/docker-compose.yml exec -T core php artisan settings:set default_ipv6 "${IPV6}"
    fi
}

# Copies what dst lacks from src (a file or a tree), keeping every path dst
# already has. Not cp -n: coreutils changed its exit status and deprecated it,
# and uutils cp differs again.
copy_missing() { # src dst
    local src=$1 dst=$2 rel
    if [ ! -d "$src" ]; then
        [ -e "$dst" ] || [ -L "$dst" ] || cp -P "$src" "$dst"
        return
    fi
    mkdir -p "$dst"
    while IFS= read -r -d '' rel; do
        rel=${rel#./}
        [ -e "$dst/$rel" ] || [ -L "$dst/$rel" ] || cp -RP "$src/$rel" "$dst/$rel"
    done < <(cd "$src" && find . -mindepth 1 -print0)
}

# The front's webserver, from the label of docker-compose.yml-webserver, or nothing.
front_webserver() { # <engine dir>
    sed -n 's/.*com\.panelalpha\.webserver=\([a-z-]*\).*/\1/p' "$1/docker-compose.yml-webserver" 2>/dev/null | head -n1
}

# nginx-proxy is the front of every engine (2.5 and later). An engine fronted by apache, nginx, litespeed or
# openlitespeed keeps that webserver for its PHP sites, as the shared PHP webserver behind nginx-proxy; its compose
# copy is kept as docker-compose.yml-webserver.pre-php-server. Runs once. Engine 1.0 never gets here
# (refuse_engine_v1_to_v2_upgrade).
move_front_to_nginx_proxy() { # <engine dir>
    local dir=$1 front
    # An engine in edge mode (webserver.sh --proxy-server, or a host moved from Engine 1.0) keeps the customer's
    # webserver on 80/443 by choice, with nginx-proxy already working behind it: it is not a 1.x front to move.
    [ "$(internal_proxy_server "$dir")" = nginx-proxy ] && return 0
    front=$(front_webserver "$dir")
    case "$front" in
    apache | nginx | litespeed | openlitespeed) ;;
    *) return 0 ;;
    esac
    [ -f "$dir/docker-compose.yml-php-server-$front" ] || return 0
    echo_info "The ${front} webserver keeps serving PHP sites, now behind nginx-proxy, which takes 80/443 for every site, Docker project and the panel"
    record_front_move "$dir"
    cp -p "$dir/docker-compose.yml-webserver" "$dir/docker-compose.yml-webserver.pre-php-server"
    rm -f "$dir/docker-compose.yml-webserver"
    cp "$dir/docker-compose.yml-nginx-proxy" "$dir/docker-compose.yml-webserver"
    ln -sfn "$dir/docker-compose.yml-php-server-$front" "$dir/docker-compose.yml-php-server"
    FRONT_MOVED=1
}

# A failed update puts the front it moved back with the release: a snapshot taken before the copy holds what the
# PHP webserver link was, and docker-compose.yml-webserver.pre-php-server the front itself.
record_front_move() { # <engine dir>
    [ "${ENGINE_SNAPSHOT_ARMED:-0}" = 1 ] && [ -d "${ENGINE_SNAPSHOT_DIR:-}" ] || return 0
    if [ -L "$1/docker-compose.yml-php-server" ]; then
        readlink "$1/docker-compose.yml-php-server" >"$ENGINE_SNAPSHOT_DIR/front-moved"
    else
        : >"$ENGINE_SNAPSHOT_DIR/front-moved"
    fi
}

# Undoes move_front_to_nginx_proxy for a rollback: the old front's compose file and the PHP webserver link come back,
# and the PHP webserver it started goes, so the restored release starts the front it had on 80/443.
restore_moved_front() { # <engine dir> <snapshot dir>
    local dir=$1 link id
    [ -f "$2/front-moved" ] && [ -f "$dir/docker-compose.yml-webserver.pre-php-server" ] || return 0
    link=$(cat "$2/front-moved")
    echo_warning "Putting the front the update moved behind nginx-proxy back on 80/443"
    for id in $(docker ps -aq --filter "label=com.docker.compose.project=shared-hosting"         --filter "label=com.docker.compose.service=sites-backend" 2>/dev/null || true); do
        docker rm -f "$id" >/dev/null 2>&1 || true
    done
    mv -f "$dir/docker-compose.yml-webserver.pre-php-server" "$dir/docker-compose.yml-webserver"
    if [ -n "$link" ]; then
        ln -sfn "$link" "$dir/docker-compose.yml-php-server"
    else
        rm -f "$dir/docker-compose.yml-php-server"
    fi
    # A stack the update started is started again on the restored release, and compose recreates sites-http for the
    # changed front; one it had not touched still runs the old front.
}

# docker-compose.yml includes docker-compose.yml-php-server: none (Apache in each account container) unless one was
# chosen with webserver.sh --set or kept by move_front_to_nginx_proxy.
ensure_php_server_link() { # <engine dir>
    local dir=$1 server
    if [ -e "$dir/docker-compose.yml-php-server" ]; then
        server=$(shared_php_server "$dir")
        if [ "$ENGINE_OP" = update ] && [ -n "$PHP_WEBSERVER" ] && [ "$PHP_WEBSERVER" != "${server:-account}" ]; then
            echo_warning "--php-webserver chooses a fresh install's PHP webserver; this update keeps '${server:-account}'. Switch with: bash $dir/webserver.sh --php-webserver ${PHP_WEBSERVER}"
        fi
        return 0
    fi
    server=$(requested_php_server)
    ln -sfn "$dir/docker-compose.yml-php-server-${server:-account}" "$dir/docker-compose.yml-php-server"
}

# The shared PHP webserver a fresh install was asked to start with (--php-webserver), or nothing: Apache in each
# account container. No project exists yet, so choosing it here costs no switch.
requested_php_server() {
    [ "$ENGINE_OP" = update ] && return 0
    case $PHP_WEBSERVER in
    apache | nginx | litespeed | openlitespeed) printf '%s' "$PHP_WEBSERVER" ;;
    esac
}

# docker-compose.yml includes docker-compose.yml-proxy-internal: none, unless an edge server holds 80/443 and
# nginx-proxy works internally for Docker projects and the panel (webserver.sh --proxy-server <edge server>).
ensure_internal_proxy_link() { # <engine dir>
    local dir=$1
    [ -e "$dir/docker-compose.yml-proxy-internal" ] && return 0
    ln -sfn "$dir/docker-compose.yml-proxy-internal-none" "$dir/docker-compose.yml-proxy-internal"
}

# Whether nginx-proxy works internally behind an edge server (the host-state link names it), or not.
internal_proxy_server() { # <engine dir>
    local target
    target=$(readlink "$1/docker-compose.yml-proxy-internal" 2>/dev/null)
    case "$target" in
    *docker-compose.yml-proxy-internal-nginx-proxy) echo "nginx-proxy" ;;
    *) echo "none" ;;
    esac
}

# The shared PHP server's label, or nothing for Apache in each account container.
shared_php_server() { # <engine dir>
    sed -n 's/.*com\.panelalpha\.php-server=\([a-z-]*\).*/\1/p' "$1/docker-compose.yml-php-server" 2>/dev/null | head -n1 |
        grep -vx account || true
}

# The mail container's /var/log/exim4 on the host, so the failures exim logs survive an update or a recreate, and
# their rotation by the broker's logrotate: the same on a fresh install and on every update of an older host. The
# rotation is engine code, not host state, so an update brings it up to date.
prepare_exim_logs() { # <engine dir>
    mkdir -p "$1/logs/exim" "$1/config/logrotate"
    cp "$1/templates/config/logrotate/exim.conf" "$1/config/logrotate/exim.conf"
}

prepare_config_files() {
    # copy config files from templates if not exist
    mkdir -p /opt/panelalpha/shared-hosting/webserver-config
    copy_missing /opt/panelalpha/shared-hosting/templates/webserver-config /opt/panelalpha/shared-hosting/webserver-config
    mkdir -p /opt/panelalpha/shared-hosting/webserver-config/litespeed-admin
    mkdir -p /opt/panelalpha/shared-hosting/webserver-config/openlitespeed-admin
    mkdir -p /opt/panelalpha/shared-hosting/webserver-config/apache/vhosts
    mkdir -p /opt/panelalpha/shared-hosting/webserver-config/nginx/vhosts
    mkdir -p /opt/panelalpha/shared-hosting/webserver-config/nginx-proxy/vhosts
    mkdir -p /opt/panelalpha/shared-hosting/logs/litespeed
    mkdir -p /opt/panelalpha/shared-hosting/webserver-logs/litespeed
    mkdir -p /opt/panelalpha/shared-hosting/webserver-logs/openlitespeed
    mkdir -p /opt/panelalpha/shared-hosting/webserver-logs/apache
    mkdir -p /opt/panelalpha/shared-hosting/webserver-logs/nginx
    mkdir -p /opt/panelalpha/shared-hosting/webserver-logs/nginx-proxy
    copy_missing /opt/panelalpha/shared-hosting/docker-compose.yml-nginx-proxy /opt/panelalpha/shared-hosting/docker-compose.yml-webserver
    move_front_to_nginx_proxy /opt/panelalpha/shared-hosting
    ensure_php_server_link /opt/panelalpha/shared-hosting
    ensure_internal_proxy_link /opt/panelalpha/shared-hosting
    bash /opt/panelalpha/shared-hosting/scripts/refresh-webserver-image.sh /opt/panelalpha/shared-hosting ||
        echo_warning "Could not bring the webserver image tag up to date"
    mkdir -p /opt/panelalpha/shared-hosting/config/pure-ftpd
    copy_missing /opt/panelalpha/shared-hosting/templates/config/pure-ftpd /opt/panelalpha/shared-hosting/config/pure-ftpd
    # The entry point is engine code (it turns on FTPS), not host state: copy_missing would keep the installed copy.
    cp /opt/panelalpha/shared-hosting/templates/config/pure-ftpd/entrypoint.sh /opt/panelalpha/shared-hosting/config/pure-ftpd/
    chmod +x /opt/panelalpha/shared-hosting/config/pure-ftpd/entrypoint.sh
    # Until the first FTP account there is no password database, and pure-ftpd
    # answers every login 421 without logging it, so fail2ban's ftp jail sees
    # nothing. The container's entrypoint builds the database from this file.
    mkdir -p /opt/panelalpha/shared-hosting/pureftpd
    touch /opt/panelalpha/shared-hosting/pureftpd/pureftpd.passwd
    mkdir -p /opt/panelalpha/shared-hosting/config/sftp
    copy_missing /opt/panelalpha/shared-hosting/templates/config/sftp /opt/panelalpha/shared-hosting/config/sftp
    # Scripts are engine code, not host state: copy_missing would keep the installed copy.
    cp /opt/panelalpha/shared-hosting/templates/config/sftp/{entrypoint.sh,sync-logins.sh} /opt/panelalpha/shared-hosting/config/sftp/
    bash /opt/panelalpha/shared-hosting/scripts/refresh-sftp-entrypoint.sh /opt/panelalpha/shared-hosting ||
        echo_warning "Could not recreate the sftp container for a changed entry point; SFTP keeps serving the old one"
    if [ ! -f /opt/panelalpha/shared-hosting/config/sftp/ssh_host_ed25519_key ]; then
        ssh-keygen -t ed25519 -N "" -f /opt/panelalpha/shared-hosting/config/sftp/ssh_host_ed25519_key < /dev/null
    fi
    if [ ! -f /opt/panelalpha/shared-hosting/config/sftp/ssh_host_rsa_key ]; then
        ssh-keygen -t rsa -b 4096 -N "" -f /opt/panelalpha/shared-hosting/config/sftp/ssh_host_rsa_key < /dev/null
    fi
    mkdir -p /opt/panelalpha/shared-hosting/config/logrotate
    copy_missing /opt/panelalpha/shared-hosting/templates/config/logrotate /opt/panelalpha/shared-hosting/config/logrotate
    # Their postrotate reopens the webserver's logs: engine code, not host state.
    cp /opt/panelalpha/shared-hosting/templates/config/logrotate/{apache,apache-users,nginx,nginx-proxy,php}.conf /opt/panelalpha/shared-hosting/config/logrotate/
    mkdir -p /opt/panelalpha/shared-hosting/config/exim
    prepare_exim_logs /opt/panelalpha/shared-hosting
    copy_missing /opt/panelalpha/shared-hosting/templates/config/exim /opt/panelalpha/shared-hosting/config/exim
    bash /opt/panelalpha/shared-hosting/scripts/seed-modsecurity.sh /opt/panelalpha/shared-hosting "$INSTALL_DIR/modsecurity-shipped"
}

disable_systemd_resolved() {
    if systemctl list-unit-files systemd-resolved.service >/dev/null 2>&1; then
        if systemctl is-enabled systemd-resolved >/dev/null 2>&1; then
            echo "Disabling systemd-resolved (DNS proxy requires port 53)..."
            systemctl stop systemd-resolved || true
            systemctl disable systemd-resolved || true
            systemctl mask systemd-resolved || true
        fi
        if [ -L /etc/resolv.conf ] || grep -q 127.0.0.53 /etc/resolv.conf 2>/dev/null; then
            cp -a /etc/resolv.conf /etc/resolv.conf.backup
            rm -f /etc/resolv.conf
            cat >/etc/resolv.conf <<EOF
nameserver 1.1.1.1
nameserver 8.8.8.8
EOF
        fi
    fi
}

# Host hardening, and the reason it runs before the stack does: on a host
# still running CSF, firewall.sh moves its rules to ufw and uninstalls it, and
# CSF's uninstaller flushes the whole iptables ruleset, Docker's chains with it,
# so the daemon has to be restarted afterwards. Doing that with the stack up
# takes every container down with it. It needs .env, the compose
# bridge and docker0 in place, so the earliest safe point is right before 'up'.
harden_host() {
    if [ "$HARDEN" != 1 ]; then
        echo_warning "Skipping sysctl, monit and the firewall (--no-hardening)"
        return
    fi

    echo_info "Applying the kernel and monit settings"
    bash /opt/panelalpha/shared-hosting/scripts/configure-sysctl.sh
    bash /opt/panelalpha/shared-hosting/scripts/configure-monit.sh
    echo_info "Setting up the firewall"
    bash /opt/panelalpha/shared-hosting/scripts/firewall.sh --install ||
        echo_warning "Could not set up the firewall; the firewall: lines above say what protects this host now"
    restart_docker_without_its_chains
    # Host builds run on panelalpha-build. Made here, while
    # Docker's chains are fresh: after a firewall flush the engine cannot create it.
    bash /opt/panelalpha/shared-hosting/scripts/build-network-firewall.sh --create panelalpha-build || true
    # The accounts' network, likewise; the stack names it.
    apply_tenant_network_firewall
}

# Only the root broker binds pash-tenants; an empty or missing network is made and closed here.
apply_tenant_network_firewall() {
    local compose=/opt/panelalpha/shared-hosting/docker-compose.yml
    # A missing network prints an empty line.
    local on_network errors
    on_network=$(docker network inspect -f '{{len .Containers}}' pash-tenants 2>/dev/null | tr -d '[:space:]') || true
    if [ "${on_network:-0}" = 0 ]; then
        errors=$(mktemp)
        if DOCKER_NETWORK_MTU="${DOCKER_NETWORK_MTU}" bash /opt/panelalpha/shared-hosting/scripts/tenant-network-firewall.sh --create --restart-docker 2>"$errors"; then
            TENANT_NETWORK_ERROR=''
        else
            TENANT_NETWORK_ERROR=$(grep -v '^[[:space:]]*$' "$errors" | tail -n 1 | sed 's/^tenant-network-firewall: //' | cut -c 1-300)
        fi
        cat "$errors" >&2
        rm -f "$errors"
    elif [ -z "$(docker compose -f "$compose" ps -q --status running root-broker 2>/dev/null)" ] ||
        ! docker compose -f "$compose" exec -T root-broker pa-broker --host host.applyTenantNetworkFirewall -- </dev/null; then
        echo_info "The accounts' network keeps the firewall in force until the new root broker applies it"
    fi
}

# Core's scheduler and queue workers stay down from the copy until migrate has run.
CORE_BACKGROUND_PAUSED=0
core_background() { # <s6-svc flag>
    docker compose -f /opt/panelalpha/shared-hosting/docker-compose.yml exec -T core sh -c \
        'for s in /run/service/scheduler /run/service/queue-*; do [ -d "$s" ] && s6-svc '"$1"' "$s"; done; true' \
        >/dev/null 2>&1
}

pause_core_background() {
    core_background -d && CORE_BACKGROUND_PAUSED=1 && echo_info "Core's scheduler and queue workers wait for the migrations"
    return 0
}

resume_core_background() {
    [ "${CORE_BACKGROUND_PAUSED:-0}" = 1 ] || return 0
    core_background -u || true
    CORE_BACKGROUND_PAUSED=0
}

# While an update replaces the code, core's API and MCP answer 503 engine_updating (core/public/engine-updating.php): a
# request served from half of each release died with a PHP fatal, answered 500. The flag is in core's storage volume,
# which the copy leaves alone; it is removed once the new release has started and migrated, before the projects get
# their turn, or by the exit trap. A run that puts the previous release back writes it again.
ENGINE_UPDATING_FLAG=storage/framework/engine-updating
ENGINE_MAINTENANCE=0
enter_engine_maintenance() {
    docker compose -f /opt/panelalpha/shared-hosting/docker-compose.yml exec -T core \
        sh -c "mkdir -p storage/framework && touch ${ENGINE_UPDATING_FLAG}" >/dev/null 2>&1 &&
        ENGINE_MAINTENANCE=1 && echo_info "The engine's API answers 503 while its code is replaced"
    return 0
}

leave_engine_maintenance() {
    [ "${ENGINE_MAINTENANCE:-0}" = 1 ] || return 0
    docker compose -f /opt/panelalpha/shared-hosting/docker-compose.yml exec -T core rm -f "${ENGINE_UPDATING_FLAG}" >/dev/null 2>&1 ||
        echo_warning "Could not remove core's ${ENGINE_UPDATING_FLAG}; the API answers 503 until it is 30 minutes old"
    ENGINE_MAINTENANCE=0
}

engine_updating_flag_left() {
    docker compose -f "${PANELALPHA_DIR:-/opt/panelalpha}/shared-hosting/docker-compose.yml" exec -T core \
        test -e "${ENGINE_UPDATING_FLAG}" >/dev/null 2>&1
}

# A clone's first boot downloads them once the panel is up, so the download does not slow the panel's deploy; the
# engine has the ones it ships until then. It retries: the services starting beside it can cut the first download, and
# a failed one is not tried again for a day.
update_recipes_in_background() {
    docker compose -f /opt/panelalpha/shared-hosting/docker-compose.yml exec -d -T core \
        sh -c 'for try in 1 2 3; do php artisan recipes:update && exit 0; sleep 60; done' >/dev/null 2>&1 ||
        echo_warning "Could not start the app recipes' download; core's hourly check fetches them"
}

# A fresh install, and an update on a server with no store, gets a local store to back up into.
ensure_default_backup_store() {
    docker compose -f /opt/panelalpha/shared-hosting/docker-compose.yml exec -T core \
        php artisan backup:container:ensure-default ||
        echo_warning "Could not create the default backup store; 'pae backup:container:ensure-default' retries"
}

# The app recipes from the recipes repository, through core's `recipes:update`, the routine its daily job runs, into
# the same store. A failed download fails neither an install nor an update: the engine keeps the recipes it has (the
# ones it ships, on a new install) and the daily job tries again.
update_recipes() {
    [ "${FIRST_BOOT:-0}" = 1 ] && return 0
    echo_info "Updating the app recipes"
    docker compose -f /opt/panelalpha/shared-hosting/docker-compose.yml exec -T core \
        php artisan recipes:update ||
        echo_warning "Could not download the app recipes; the engine uses the ones it has and retries daily ('pae recipes:update' now)"
}

# A pre-broker core loops re-applying the tenant firewall; its process group stops before the copy.
CORE_TENANT_NETWORK_STOPPED=0
core_tenant_network() { # <script run in core's container>
    docker compose -f /opt/panelalpha/shared-hosting/docker-compose.yml exec -T core sh -c "$1" >/dev/null 2>&1
}

stop_core_tenant_network() {
    core_tenant_network 'cd /run/service/tenant-network || exit 1
        pid=$(s6-svstat -p .); s6-svc -d .
        [ "$pid" -gt 0 ] 2>/dev/null && kill -TERM "-$pid" 2>/dev/null; true' &&
        CORE_TENANT_NETWORK_STOPPED=1 && echo_info "Core's tenant firewall loop is stopped; the new root broker takes it over"
    return 0
}

start_core_tenant_network() {
    [ "${CORE_TENANT_NETWORK_STOPPED:-0}" = 1 ] || return 0
    core_tenant_network 's6-svc -u /run/service/tenant-network' || true
    CORE_TENANT_NETWORK_STOPPED=0
}

# The old broker's logrotate finishes its pass and starts no other until the new broker is up.
BROKER_ROTATION_PAUSED=0
broker_rotation() { # <script run in the broker's container>
    docker compose -f /opt/panelalpha/shared-hosting/docker-compose.yml exec -T root-broker sh -c "$1" >/dev/null 2>&1
}

pause_broker_rotation() {
    broker_rotation 'cd /run/service/logrotate && s6-svc -O . && for _ in $(seq 1 120); do
        pid=$(s6-svstat -p .); [ "$pid" -gt 0 ] 2>/dev/null || exit 0
        [ "$(cat /proc/$pid/comm 2>/dev/null)" = sleep ] && exit 0
        sleep 1
    done' && BROKER_ROTATION_PAUSED=1 && echo_info "The broker's log rotation waits for the new broker"
    return 0
}

resume_broker_rotation() {
    [ "${BROKER_ROTATION_PAUSED:-0}" = 1 ] || return 0
    broker_rotation 's6-svc -u /run/service/logrotate' || true
    BROKER_ROTATION_PAUSED=0
}

# Only a restart restores Docker's chains after a full ruleset flush, such as CSF's uninstaller.
restart_docker_without_its_chains() {
    if iptables -w -n -L DOCKER >/dev/null 2>&1 && iptables -w -t nat -n -L DOCKER >/dev/null 2>&1; then
        echo_info "Docker's iptables chains are in place; Docker keeps running"
        return
    fi
    # docker.service allows three quick restarts; an install's fourth would hit start-limit-hit.
    systemctl reset-failed docker.service 2>/dev/null || true
    service docker restart
}

# Ubuntu's cloud kernels keep quota_v2 in linux-modules-extra (about 110 MB), and on a slow mirror its download alone
# took 3 to 9 minutes of an install. It is downloaded in the background while the engine's images are pulled, and
# configure_quota installs the file; only on a host whose kernel lacks the module, and never fatal: a failed download
# leaves configure_quota to fetch the package itself.
QUOTA_PREFETCH_PID=''
QUOTA_PREFETCH_LOG=/opt/panelalpha/tmp/quota-module-prefetch.log
start_quota_module_prefetch() {
    [ "$QUOTA" = 1 ] || return 0
    modinfo quota_v2 >/dev/null 2>&1 && return 0
    [ -f "$INSTALL_DIR/src/scripts/ensure-quota-module.sh" ] || return 0
    mkdir -p "${QUOTA_PREFETCH_LOG%/*}"
    rm -f "$QUOTA_PREFETCH_LOG.status"
    # Its exit status in a file, not wait's: the run that waits for it may be another subshell than the one that started it.
    {
        bash "$INSTALL_DIR/src/scripts/ensure-quota-module.sh" --prefetch >"$QUOTA_PREFETCH_LOG" 2>&1 </dev/null
        echo $? >"$QUOTA_PREFETCH_LOG.status"
    } &
    QUOTA_PREFETCH_PID=$!
    echo_info "The kernel has no quota module: downloading its package in the background"
}

wait_quota_module_prefetch() {
    [ -n "$QUOTA_PREFETCH_PID" ] || return 0
    if [ ! -f "$QUOTA_PREFETCH_LOG.status" ] && kill -0 "$QUOTA_PREFETCH_PID" 2>/dev/null; then
        echo_info "Waiting for the quota module's download"
        while [ ! -f "$QUOTA_PREFETCH_LOG.status" ] && kill -0 "$QUOTA_PREFETCH_PID" 2>/dev/null; do
            sleep 1
        done
    fi
    if [ "$(cat "$QUOTA_PREFETCH_LOG.status" 2>/dev/null)" != 0 ]; then
        echo_warning "$(tail -n1 "$QUOTA_PREFETCH_LOG" 2>/dev/null || echo "The quota module's download failed"); fetching it now"
    fi
    QUOTA_PREFETCH_PID=''
}

# Without it every setquota the engine runs is a no-op. Never fatal: a
# host that cannot have quota still gets an engine, and is told why. The mark
# tells the root broker's daily check (ensure-quota-module.sh) that quota is
# wanted here, so a kernel update that drops the module is put right or reported.
QUOTA_WANTED_FILE=/opt/panelalpha/shared-hosting/data/quota-wanted
configure_quota() {
    if [ "$QUOTA" != 1 ]; then
        rm -f "$QUOTA_WANTED_FILE"
        echo_warning "Skipping filesystem quota (--no-quota): project disk limits will not be enforced"
        return
    fi
    echo_info "Turning on filesystem quota"
    mkdir -p "${QUOTA_WANTED_FILE%/*}" && touch "$QUOTA_WANTED_FILE"
    wait_quota_module_prefetch
    # Ubuntu's cloud kernels keep quota_v2 in linux-modules-extra, which cloud images leave out.
    bash /opt/panelalpha/shared-hosting/scripts/ensure-quota-module.sh ||
        echo_warning "The running kernel has no quota_v2 module; project disk limits will not be enforced until it has"
    bash /opt/panelalpha/shared-hosting/scripts/configure-quota.sh ||
        echo_warning "Could not turn on filesystem quota; project disk limits will not be enforced"
}

# nosuid,nodev on the account homes, where a tenant's root container leaves host-root files. Never fatal.
configure_home_mounts() {
    bash /opt/panelalpha/shared-hosting/scripts/harden-home-mounts.sh ||
        echo_warning "Could not mount the account homes nosuid,nodev"
}

# lxcfs gives each account its own /proc/meminfo, loadavg and CPUs. Never
# fatal: without it accounts start as before and see the host's.
configure_lxcfs() {
    bash /opt/panelalpha/shared-hosting/scripts/configure-lxcfs.sh ||
        echo_warning "lxcfs is not running; accounts will see the host's memory, CPUs and load in /proc"
}

# Host AppArmor profiles that attach by path also confine tenant binaries at
# that path. Run on every install and update, so profiles a new
# release ships are caught. Never fatal.
configure_apparmor() {
    bash /opt/panelalpha/shared-hosting/scripts/configure-apparmor.sh ||
        echo_warning "Could not disable the host's path-attached AppArmor profiles; tenant binaries at those paths stay confined"
}

remove_renamed_containers() {
    for old in nginx cron database-core webserver database-users phpmyadmin-users dns-proxy exim pure-ftpd redis core-redis queue-worker core-queue core-cron core-http; do
        ids=$(docker ps -aq \
            --filter "label=com.docker.compose.project=shared-hosting" \
            --filter "label=com.docker.compose.service=${old}" 2>/dev/null || true)
        if [ -n "$ids" ]; then
            echo_info "Removing container from the pre-rename stack: ${old}"
            # shellcheck disable=SC2086
            docker rm -f $ids >/dev/null 2>&1 || true
        fi
    done
}

# A container whose start failed on its network (a host port held elsewhere)
# stays Created, and Docker later "starts" it with no network at all: compose
# says Started and exits 0. Remove those so `up` creates them afresh.
remove_unstarted_containers() {
    local id
    for id in $(docker ps -aq --filter "label=com.docker.compose.project=shared-hosting" 2>/dev/null || true); do
        if docker inspect -f '{{.State.Status}} {{len .NetworkSettings.Networks}}' "$id" 2>/dev/null |
            grep -qE '^created |^running 0$'; then
            echo_info "Removing $(docker inspect -f '{{.Name}}' "$id" 2>/dev/null): its last start failed, so it would run without a network"
            docker rm -f "$id" >/dev/null 2>&1 || true
        fi
    done
}

# ": <the container's last log line>", so a report of a service that is down says why.
engine_service_last_log() { # container id
    local line
    [ -n "$1" ] || return 0
    line=$(docker logs --tail 20 "$1" 2>&1 | tr -d '\r' | grep -v '^[[:space:]]*$' | tail -n1 | cut -c1-200 || true)
    [ -z "$line" ] || printf ': %s' "$line"
}

# Every enabled service must run attached to a network; `up -d` exiting 0 does
# not say so (see above). Waits a minute for a restarting one. Services named as
# arguments are left out: sites-backend, the shared PHP webserver, starts only
# once its configuration is rendered (start_php_server), after the first check.
check_engine_stack() { # [service to leave out]...
    local compose=/opt/panelalpha/shared-hosting/docker-compose.yml
    local waited=0 services svc id state down skip
    services=$(without_deferred_services "$(docker compose -f "$compose" config --services)")
    for skip in "$@"; do
        services=$(grep -vx -- "$skip" <<<"$services" || true)
    done
    while :; do
        down=''
        for svc in $services; do
            id=$(docker ps -aq --filter "label=com.docker.compose.project=shared-hosting" \
                --filter "label=com.docker.compose.service=${svc}" \
                --filter "label=com.docker.compose.oneoff=False" 2>/dev/null | head -n1)
            state=$(docker inspect -f '{{.State.Status}} {{len .NetworkSettings.Networks}}' "$id" 2>/dev/null || true)
            case "$state" in
            '') down="${down} ${svc}(missing)" ;;
            'running 0') down="${down} ${svc}(no network)" ;;
            running\ *) ;;
            *) down="${down} ${svc}(${state% *}$(engine_service_last_log "$id"))" ;;
            esac
        done
        [ -z "$down" ] && return 0
        [ "$waited" -ge 60 ] && break
        sleep 5
        waited=$((waited + 5))
    done
    echo_error "These engine services are not running:${down}"
}

# --remove-orphans frees ports dropped services hold; sites-http is recreated last, on its own.
start_engine_stack() {
    local compose=/opt/panelalpha/shared-hosting/docker-compose.yml services others broker
    broker=$(docker compose -f "$compose" ps -q root-broker 2>/dev/null)
    services=$(docker compose -f "$compose" config --services)
    # sites-backend, the shared PHP server, starts in render_webserver_config, once its configuration is rendered.
    mapfile -t others < <(without_deferred_services "$services" | grep -vx -e sites-http -e sites-backend)
    docker compose -f "$compose" up -d --remove-orphans "${others[@]}"
    if grep -qx sites-http <<<"$services"; then
        docker compose -f "$compose" up -d sites-http
    fi
    restart_services_mounting_changed_files "${PANELALPHA_DIR:-/opt/panelalpha}/shared-hosting"
    restart_kept_broker "$broker"
}

# A single-file bind mount is resolved to the file's inode when the container starts, and `up -d` recreates only a
# container whose configuration or image changed, so a service keeps the old copy of a replaced file. Restart every
# container that mounts a shipped file newer than the container; folder mounts already see new files.
restart_services_mounting_changed_files() { # <engine dir>
    local engine id path rel started service
    local -A restarted=()
    engine=$(realpath -m -- "$1")
    while IFS= read -r id; do
        [ -n "$id" ] || continue
        started=$(docker inspect -f '{{.State.StartedAt}}' "$id" 2>/dev/null) || continue
        [ -n "$started" ] || continue
        while IFS= read -r path; do
            [ -n "$path" ] || continue
            # realpath -m resolves a mount Docker made through a link.
            path=$(realpath -m -- "$path")
            case "$path" in "$engine"/*) ;; *) continue ;; esac
            rel=${path#"$engine/"}
            [ -f "$path" ] || continue
            # Host state -- a rendered webserver config, .env-core, the keys -- is regenerated with or without a
            # change and has its own refresh path (render_webserver_config, core_sees_env_or_restart); only the
            # release's own files are restarted for here.
            engine_host_state "$rel" && continue
            [ -n "$(find "$path" -newermt "$started" -print -quit 2>/dev/null)" ] || continue
            service=$(docker inspect -f '{{index .Config.Labels "com.docker.compose.service"}}' "$id" 2>/dev/null) || continue
            [ -n "$service" ] && [ -z "${restarted[$service]+x}" ] || continue
            restarted[$service]=1
            if docker compose -f "$engine/docker-compose.yml" restart "$service" >/dev/null 2>&1; then
                echo_info "Restarted ${service}: it mounts ${rel}, which changed after its container started"
                # A restarted core starts the s6 services the update paused; they wait for the migrations again.
                [ "$service" != core ] || [ "${CORE_BACKGROUND_PAUSED:-0}" != 1 ] || core_background -d
            else
                echo_warning "Could not restart ${service}, which mounts ${rel}: 'docker compose restart ${service}' starts it on this release's copy"
            fi
        done < <(docker inspect -f '{{range .Mounts}}{{if eq .Type "bind"}}{{println .Source}}{{end}}{{end}}' "$id" 2>/dev/null || true)
    done < <(docker ps -q --filter "label=com.docker.compose.project=shared-hosting" \
        --filter "label=com.docker.compose.oneoff=False" 2>/dev/null || true)
}

# Compose keeps a root-broker container whose image is unchanged, and its services still run the broker code they
# started with; they restart onto the tree in place. A request already being served finishes in its own process.
restart_kept_broker() { # <root-broker container before compose up>
    local compose=/opt/panelalpha/shared-hosting/docker-compose.yml service
    [ -n "$1" ] && [ "$(docker compose -f "$compose" ps -q root-broker 2>/dev/null)" = "$1" ] || return 0
    for service in root-broker tenant-network; do
        if ! docker compose -f "$compose" exec -T root-broker s6-svc -T 10000 -wr -r "/run/service/$service" >/dev/null 2>&1; then
            echo_warning "The root broker's $service did not restart and still runs the previous code; 'docker compose restart root-broker' starts it on this one"
            return 0
        fi
    done
    echo_info "The root broker runs this tree's code"
}

# The build context paths a Dockerfile's COPY and ADD read, skipping COPY --from and here-documents, which are text in
# the Dockerfile itself. Given a named context, the paths its COPY --from=<name> lines read from that context instead.
engine_image_inputs() { # <dockerfile> [named context]
    awk -v from="${2:-}" '
        heredoc != "" { if ($0 == heredoc) heredoc = ""; next }
        /\\$/ { text = text substr($0, 1, length($0) - 1) " "; next }
        {
            $0 = text $0
            text = ""
            if (toupper($1) != "COPY" && toupper($1) != "ADD") next
            named = 0
            for (i = 2; i <= NF; i++) if ($i ~ /^--from=/) { if (from == "" || $i != "--from=" from) next; named = 1 }
            if (from != "" && !named) next
            for (i = 2; i < NF; i++) {
                if ($i ~ /^<</) { heredoc = $i; sub(/^<<-?/, "", heredoc); gsub(/["\047]/, "", heredoc); continue }
                if ($i !~ /^--/) print $i
            }
        }' "$1"
}

# The files the paths name in a build context, less what the context's .dockerignore leaves out, as the build reads it:
# the last pattern that matches a file or one of its folders decides, `*` and `?` stop at a `/`, `**` does not.
engine_context_files() { # <context dir> <path>...
    local dir="$1" path
    local -a paths=()
    shift
    for path in "$@"; do
        path=${path#/}
        paths+=("${path:-.}")
    done
    (
        set -o pipefail
        cd "$dir" && find "${paths[@]}" -type f -print | awk -v ignore=.dockerignore '
            function pattern(p, r, i, c, n, j) {
                r = ""
                n = length(p)
                for (i = 1; i <= n; i++) {
                    c = substr(p, i, 1)
                    if (c == "*" && substr(p, i + 1, 1) == "*") {
                        i++
                        if (substr(p, i + 1, 1) == "/") { i++; r = r "(.*/)?" } else r = r ".*"
                    } else if (c == "*") r = r "[^/]*"
                    else if (c == "?") r = r "[^/]"
                    else if (c == "[" && (j = index(substr(p, i + 1), "]")) > 0) { r = r substr(p, i, j + 1); i += j }
                    else if (c == "\\" && i < n) { i++; r = r "\\" substr(p, i, 1) }
                    else if (index(".+()|^${}[]\\", c)) r = r "\\" c
                    else r = r c
                }
                return "^" r "$"
            }
            function last(q, i, b) { b = 0; for (i = 1; i <= n; i++) if (q ~ re[i]) b = i; return b }
            BEGIN {
                n = 0
                while ((getline line < ignore) > 0) {
                    sub(/^[ \t]+/, "", line)
                    sub(/[ \t\r]+$/, "", line)
                    if (line == "" || line ~ /^#/) continue
                    neg = sub(/^![ \t]*/, "", line)
                    sub(/^(\.?\/)+/, "", line)
                    sub(/\/+$/, "", line)
                    if (line == "" || line == ".") continue
                    re[++n] = pattern(line)
                    negated[n] = neg
                }
            }
            {
                sub(/^(\.\/)+/, "")
                k = split($0, part, "/")
                folder = ""
                decided = 0
                for (j = 1; j < k; j++) {
                    parent = folder
                    folder = j == 1 ? part[1] : folder "/" part[j]
                    if (!(folder in by)) {
                        b = last(folder)
                        by[folder] = (j > 1 && by[parent] > b) ? by[parent] : b
                    }
                    decided = by[folder]
                }
                b = last($0)
                if (b > decided) decided = b
                if (decided == 0 || negated[decided]) print
            }'
    )
}

# Hash of an engine image's Dockerfile and context inputs, as its panelalpha.sources.sha256 label holds. A named context
# (<name>=<dir>, compose's additional_contexts) adds the files its COPY --from=<name> lines read from that directory.
engine_image_sources() { # <context> <dockerfile> [<name>=<dir>...]
    local context="$1" dockerfile="$2" named
    local -a inputs named_inputs
    shift 2
    mapfile -t inputs < <(cd "$context" && engine_image_inputs "$dockerfile")
    (
        set -o pipefail
        {
            (cd "$context" && find "$dockerfile" "${inputs[@]}" -name __pycache__ -prune -o -type f ! -name '*.pyc' -print |
                LC_ALL=C sort -u | xargs sha256sum) || exit 1
            for named in "$@"; do
                [ -d "${named#*=}" ] || continue
                mapfile -t named_inputs < <(cd "$context" && engine_image_inputs "$dockerfile" "${named%%=*}")
                [ "${#named_inputs[@]}" -gt 0 ] || continue
                printf -- '--from=%s\n' "${named%%=*}"
                engine_context_files "${named#*=}" "${named_inputs[@]}" | LC_ALL=C sort -u |
                    (cd "${named#*=}" && tr '\n' '\0' | xargs -0 -r sha256sum) || exit 1
            done
        } | sha256sum | cut -d' ' -f1
    )
}

engine_image_built_from() { # <image> <sources hash>
    [ "$(docker image inspect --format '{{ index .Config.Labels "panelalpha.sources.sha256" }}' "$1" 2>/dev/null)" = "$2" ]
}



# Every image the compose project builds, once each: service, image, build context, Dockerfile and then its named
# contexts as <name>=<dir> (additional_contexts), tab-separated.
engine_built_images() { # <compose command...>
    local config
    config=$("$@" config --format json) || return
    jq -er '[.services | to_entries[] | select(.value.build)] | unique_by(.value.image)[]
        | [.key, .value.image, .value.build.context, (.value.build.dockerfile // "Dockerfile")]
            + [.value.build.additional_contexts // {} | to_entries[] | "\(.key)=\(.value)"] | @tsv' <<<"$config"
}

# The published image's source hash; empty when it is not published, carries none, or the registry cannot be asked.
# A prepared image's first boot asks nothing: its images are the release's, and the clone may have no network yet.
engine_published_sources() { # <image>
    [ "${FIRST_BOOT:-0}" != 1 ] || return 0
    docker buildx imagetools inspect --format '{{ index .Image.Config.Labels "panelalpha.sources.sha256" }}' "$1" 2>/dev/null
}

# Another tag of the image's repository on the host built from these sources, e.g. the previous release's, tagged as it.
engine_retag_built_from() { # <image> <sources hash>
    local other
    [ -n "$2" ] || return 1
    other=$(docker images --filter "label=panelalpha.sources.sha256=$2" --format '{{.Repository}}:{{.Tag}}' "${1%:*}" 2>/dev/null |
        grep -vx -- "$1" | head -n1)
    [ -n "$other" ] && docker tag "$other" "$1"
}

# How many engine images this run built, pulled or retagged; prepare_engine_images says so, or that none needed it.
ENGINE_IMAGES_CHANGED=0

engine_image_id() { # <image>
    docker image inspect --format '{{.Id}}' "$1" 2>/dev/null || true
}

# ensure_engine_image_now, counting the image when it changed.
ensure_engine_image() { # <service> <image> <sources> <compose command...>
    local before rc=0
    before=$(engine_image_id "$2")
    ensure_engine_image_now "$@" || rc=$?
    [ "$(engine_image_id "$2")" = "$before" ] || ENGINE_IMAGES_CHANGED=$((ENGINE_IMAGES_CHANGED + 1))
    return "$rc"
}

# A published image built from these sources is pulled, over a local copy of that tag too, so a rebuild of them reaches the
# host; one built from other sources is never pulled; with nothing published, or the registry out of reach, the image is
# pulled only when the host's copy is not built from these sources.
engine_image_wants_pull() { # <image> <sources hash> <published sources hash>
    [ "$3" = "$2" ] || { [ -z "$3" ] && ! engine_image_built_from "$1" "$2"; }
}

# After any pull: the host's image counts only when built from these sources, else another tag built from them is tagged
# as it, else it is built here.
engine_image_keep_or_build() { # <service> <image> <sources> <compose command...>
    local service="$1" image="$2" sources="$3"
    shift 3
    engine_image_built_from "$image" "$sources" && return 0
    engine_retag_built_from "$image" "$sources" && return 0
    "$@" build --build-arg "PANELALPHA_SOURCES=${sources}" "$service" && return 0
    # A build pulls its base images and packages from several upstreams, and one dropped connection would otherwise
    # end the whole install. A second failure is real and stops it.
    echo_warning "Building the ${service} image failed; trying once more"
    sleep "${ENGINE_IMAGE_BUILD_RETRY_DELAY:-15}"
    "$@" build --build-arg "PANELALPHA_SOURCES=${sources}" "$service"
}

# One image on its own, as a kept webserver image is: pulled when engine_image_wants_pull says so, then kept, retagged or
# built.
ensure_engine_image_now() { # <service> <image> <sources> <compose command...>
    if engine_image_wants_pull "$2" "$3" "$(engine_published_sources "$2")"; then
        "${@:4}" pull --policy always --quiet --ignore-pull-failures "$1" >/dev/null 2>&1 || true
    fi
    engine_image_keep_or_build "$@"
}

# The service ensure_engine_images_at_once stopped at.
ENGINE_IMAGE_FAILED=

# ensure_engine_image for every image engine_built_images listed, with the registry's part done at once: every image's
# sources are hashed and its published label asked for in parallel, and every image to pull is pulled in one compose
# call, which pulls them concurrently. Keeping, retagging and building stay one image at a time, in the list's order.
# A source hash that cannot be read stops it (2) before anything is pulled or built, a build that fails (1) after the
# images before it; ENGINE_IMAGE_FAILED names the service. Its jobs are waited for by pid: a bare `wait` in a command
# substitution loops forever on bash 5.3 while the caller's stock pull is still running.
ensure_engine_images_at_once() { # <engine_built_images lines> <compose command...>
    local images="$1" results service image context dockerfile contexts i n kind value
    local -a services=() built=() sources=() published=() before=() pull=() named
    shift
    ENGINE_IMAGE_FAILED=
    # One line per answer, each far below the pipe's atomic write size, so the jobs' lines never mix.
    results=$(
        i=0
        jobs=()
        while IFS=$'\t' read -r service image context dockerfile contexts; do
            [ -n "$service" ] || continue
            IFS=$'\t' read -r -a named <<<"$contexts"
            { value=$(engine_image_sources "$context" "$dockerfile" "${named[@]}") && printf '%s\tsources\t%s\n' "$i" "$value"; } &
            jobs+=($!)
            { value=$(engine_published_sources "$image") || value=''; printf '%s\tpublished\t%s\n' "$i" "${value//$'\n'/ }"; } &
            jobs+=($!)
            i=$((i + 1))
        done <<<"$images"
        [ ${#jobs[@]} -eq 0 ] || wait "${jobs[@]}"
    )
    while IFS=$'\t' read -r service image context dockerfile contexts; do
        [ -n "$service" ] || continue
        services+=("$service")
        built+=("$image")
    done <<<"$images"
    while IFS=$'\t' read -r i kind value; do
        case "$kind" in
        sources) sources[i]=$value ;;
        published) published[i]=$value ;;
        esac
    done <<<"$results"
    n=${#services[@]}
    for ((i = 0; i < n; i++)); do
        if [ -z "${sources[i]:-}" ]; then
            ENGINE_IMAGE_FAILED=${services[i]}
            return 2
        fi
    done
    for ((i = 0; i < n; i++)); do
        before[i]=$(engine_image_id "${built[i]}")
        engine_image_wants_pull "${built[i]}" "${sources[i]}" "${published[i]:-}" && pull+=("${services[i]}")
    done
    # engine_built_images lists each image once, so no image is pulled twice.
    if [ "${#pull[@]}" -gt 0 ]; then
        "$@" pull --policy always --quiet --ignore-pull-failures "${pull[@]}" >/dev/null 2>&1 || true
    fi
    for ((i = 0; i < n; i++)); do
        engine_image_keep_or_build "${services[i]}" "${built[i]}" "${sources[i]}" "$@" || ENGINE_IMAGE_FAILED=${services[i]}
        [ "$(engine_image_id "${built[i]}")" = "${before[i]}" ] || ENGINE_IMAGES_CHANGED=$((ENGINE_IMAGES_CHANGED + 1))
        [ -z "$ENGINE_IMAGE_FAILED" ] || return 1
    done
}

# A first install, with nothing an earlier engine set up that they may serve, leaves the optional services to the
# background. Moving Engine 1.0's accounts in needs their FTP and SFTP logins at once, so that run does not.
defer_optional_services() {
    DEFERRED_SERVICES=()
    [ "${PREPARE_IMAGE:-0}" != 1 ] || return 0
    [ "${ENGINE_OP:-}" = install ] && [ "${MIGRATE_V1:-0}" != 1 ] || return 0
    [ "${FIRST_BOOT:-0}" = 1 ] || ! engine_tree_on_host || return 0
    DEFERRED_SERVICES=("${OPTIONAL_SERVICES[@]}")
}

# Lines of services, or of engine_built_images, less the services this run defers.
without_deferred_services() { # <lines, the service first>
    local line service
    while IFS= read -r line; do
        [ -n "$line" ] || continue
        service=${line%%$'\t'*}
        [[ " ${DEFERRED_SERVICES[*]} " == *" $service "* ]] || printf '%s\n' "$line"
    done <<<"$1"
}

# The service is left to start-optional-services.sh, which does its setup once it runs.
service_deferred() { # <service>
    [[ " ${DEFERRED_SERVICES[*]:-} " == *" $1 "* ]]
}

# The deferred services, pulled and started in the background once the run is done.
start_deferred_services() {
    [ "${#DEFERRED_SERVICES[@]}" -gt 0 ] || return 0
    bash /opt/panelalpha/shared-hosting/scripts/start-optional-services.sh "${DEFERRED_SERVICES[@]}" ||
        echo_warning "Could not start ${DEFERRED_SERVICES[*]} in the background; 'bash /opt/panelalpha/shared-hosting/scripts/start-optional-services.sh --foreground' starts them"
}

# Before the copy: every image the release builds counts only when its label holds this release's source hash. A fresh
# install reads the .env it is about to start from.
# The services the stack runs from a published image it does not build (the registries, PostgreSQL), as
# "<service>\t<image>" lines. `up` pulled them one after another while the stack started.
engine_stock_images() { # <compose command...>
    "$@" config --format json 2>/dev/null |
        jq -r '.services | to_entries[] | select(.value.build == null and .value.image != null) | "\(.key)\t\(.value.image)"'
}

# Each image the host lacks, pulled at once beside the engine's own images. One the host has is left as it is, so an
# update changes nothing here; a pull that fails is left to `up`, which tries again.
pull_stock_images() { # <engine_stock_images lines>
    local image
    local -a pulls=()
    while IFS= read -r image; do
        [ -n "$image" ] || continue
        docker image inspect "$image" >/dev/null 2>&1 && continue
        docker pull -q "$image" >/dev/null 2>&1 &
        pulls+=($!)
    done < <(cut -f2 <<<"$1" | sort -u)
    [ ${#pulls[@]} -eq 0 ] || wait "${pulls[@]}"
}

prepare_engine_images() { # [host state dir: the links the images are prepared for; default the engine's own]
    local src="$INSTALL_DIR/src" host="${1:-$PANELALPHA_DIR/shared-hosting}" images webserver php_server front internal
    local stock_pull
    local compose=(docker compose --project-directory "$src" -f "$src/docker-compose.yml") env="$host/.env"
    ! core_runs_from_tree || export CORE_CODE=source
    [ -f "$env" ] || env="$src/.env.example"
    [ -f "$env" ] && compose+=(--env-file "$env")
    # docker-compose.yml includes it, and it is host state, not in the clone.
    webserver="$host/docker-compose.yml-webserver"
    [ -f "$webserver" ] || webserver="$src/docker-compose.yml-nginx-proxy"
    cp "$webserver" "$src/docker-compose.yml-webserver"
    # docker-compose.yml includes the internal nginx-proxy too: the host's link, or none.
    internal=$(internal_proxy_server "$host")
    ln -sfn "docker-compose.yml-proxy-internal-$internal" "$src/docker-compose.yml-proxy-internal"
    # The release's own copy of the shared PHP server's variant (or none), so its image is prepared here too. A front
    # move_front_to_nginx_proxy will make is prepared as it will be: nginx-proxy in front, that webserver behind it.
    # An engine in edge mode is left as it is: its front is the customer's webserver and nginx-proxy already works
    # internally, so neither the front nor the PHP server moves.
    php_server=$(shared_php_server "$host")
    [ -n "$php_server" ] || [ -e "$host/docker-compose.yml-php-server" ] || php_server=$(requested_php_server)
    front=$(front_webserver "$src")
    if [ "$internal" = nginx-proxy ]; then
        php_server=account
    else
        case "$front" in
        apache | nginx | litespeed | openlitespeed)
            [ -n "$php_server" ] || php_server=$front
            cp "$src/docker-compose.yml-nginx-proxy" "$src/docker-compose.yml-webserver"
            ;;
        esac
    fi
    [ -f "$src/docker-compose.yml-php-server-${php_server:-account}" ] || php_server=account
    ln -sfn "docker-compose.yml-php-server-${php_server:-account}" "$src/docker-compose.yml-php-server"
    # With the release's webserver tag, as the copy will have after the update, so that image is prepared here too.
    bash "$src/scripts/refresh-webserver-image.sh" "$src" >/dev/null 2>&1 || true
    images=$(engine_built_images "${compose[@]}") ||
        echo_error "Could not read the engine images from the new docker-compose.yml"
    ENGINE_CORE_IMAGE=$(awk -F'\t' '$1 == "core" { print $2 }' <<<"$images")
    images=$(without_deferred_services "$images")
    pull_stock_images "$(without_deferred_services "$(engine_stock_images "${compose[@]}")")" &
    stock_pull=$!
    ensure_engine_images_at_once "$images" "${compose[@]}" || case $? in
    2) echo_error "Could not read the ${ENGINE_IMAGE_FAILED} image's sources from the new release" ;;
    *) echo_error "Could not build the ${ENGINE_IMAGE_FAILED} image; the engine was not changed" ;;
    esac
    wait "$stock_pull"
    prepare_kept_webserver_images "$images" "${compose[@]}"
    rm -f "$src/docker-compose.yml-webserver" "$src/docker-compose.yml-php-server" "$src/docker-compose.yml-proxy-internal"
    if [ "$ENGINE_IMAGES_CHANGED" = 0 ]; then
        echo_info "Engine images: nothing to rebuild"
    else
        echo_info "Engine images: ${ENGINE_IMAGES_CHANGED} rebuilt or pulled"
    fi
    remove_stale_engine_image_tags
}

# An engine-* tag ending in -prev (a copy kept by hand before a rebuild) that no container runs: nothing names it,
# so it only holds the old image's space. Removing the tag removes the image only when no other tag names it.
remove_stale_engine_image_tags() {
    local tag
    while read -r tag; do
        [ -n "$tag" ] || continue
        [ -z "$(docker ps -aq --filter "ancestor=${tag}" 2>/dev/null)" ] || continue
        docker rmi "$tag" >/dev/null 2>&1 && echo_info "Removed the leftover image tag ${tag}"
    done < <(docker images --format '{{.Repository}}:{{.Tag}}' 2>/dev/null | grep -E '(^|/)engine-[a-z0-9-]+:[^ ]*-prev$' || true)
    return 0
}

engine_image_present() { # <image>
    docker image inspect --format '{{ index .Config.Labels "panelalpha.sources.sha256" }}' "$1" >/dev/null 2>&1
}

# A webserver image the host keeps but does not run, left by an earlier switch, is brought to this release's sources too:
# its tag stays the same across releases and compose only pulls what is missing, so a later switch would otherwise start
# the image an older release built. One the host does not have is left to the switch that needs it.
prepare_kept_webserver_images() { # <images prepared> <compose command...>
    local prepared=$'\n'"$(cut -f2 <<<"$1")"$'\n' src="$INSTALL_DIR/src" variant images service image context dockerfile sources contexts
    local -a named
    shift
    ln -sfn docker-compose.yml-php-server-account "$src/docker-compose.yml-php-server"
    for variant in apache nginx openlitespeed litespeed; do
        [ -f "$src/docker-compose.yml-$variant" ] || continue
        cp "$src/docker-compose.yml-$variant" "$src/docker-compose.yml-webserver"
        images=$(engine_built_images "$@") || continue
        while IFS=$'\t' read -r service image context dockerfile contexts; do
            [[ "$prepared" == *$'\n'"$image"$'\n'* ]] && continue
            prepared+="$image"$'\n'
            engine_image_present "$image" || continue
            IFS=$'\t' read -r -a named <<<"$contexts"
            sources=$(engine_image_sources "$context" "$dockerfile" "${named[@]}") || continue
            ensure_engine_image "$service" "$image" "$sources" "$@" ||
                echo_warning "Could not rebuild the ${service} image ${image}; a switch to ${variant} builds it"
        done <<<"$images"
    done
}

# A project deployed once by an engine before 2.5.5 repeats its install commands, which can empty its database, on every
# restart. Before any step that may restart a project.
keep_installs_from_repeating() {
    docker compose -f /opt/panelalpha/shared-hosting/docker-compose.yml exec -T core php artisan projects:install-once --all ||
        echo_warning "A restart of some projects may still repeat their install commands; 'pae projects:install-once --all' retries"
}

# Accounts from before it leave core's network for pash-tenants, live. Already-moved and stopped ones are left alone,
# and one that cannot move keeps working where it is, so it never fails the update. A fresh install has no project.
move_projects_off_core_network() {
    docker compose -f /opt/panelalpha/shared-hosting/docker-compose.yml exec -T core php artisan project:network:move --all ||
        echo_warning "Some projects may still be on the engine's own network; 'pae project:network:move --all' retries"
}

# What an update rewrites on every existing project; a fresh install has none, and each command costs a PHP boot.
# One site must not take every sites-db connection. PHP errors reach a project's own file only once its ini and pool
# carry the directives, and the PHP handlers whose files changed are restarted so they read them now. Each account's
# stored CPU limit goes on its compose file and container, live. The config mounts apply on each container's next
# recreate; no site restarts. Stored NAT maps for docker0 and the engine's bridges go, whether or not NAT is rebuilt.
# Projects allowed to use the Engine API move to its local address, keeping their tokens; only those restart.
refresh_project_configuration() {
    docker compose -f /opt/panelalpha/shared-hosting/docker-compose.yml exec -T core php artisan mysql:users:cap-connections ||
        echo_warning "Some MySQL users may still open connections without limit; 'pae mysql:users:cap-connections' retries"
    docker compose -f /opt/panelalpha/shared-hosting/docker-compose.yml exec -T core php artisan mysql:grants:repair ||
        echo_warning "Some MySQL database grants may still match other projects' databases; 'pae mysql:grants:repair' retries"
    docker compose -f /opt/panelalpha/shared-hosting/docker-compose.yml exec -T core php artisan projects:php-config:refresh --all || true
    docker compose -f /opt/panelalpha/shared-hosting/docker-compose.yml exec -T core php artisan project:cpu-limit:apply --all || true
    docker compose -f /opt/panelalpha/shared-hosting/docker-compose.yml exec -T core php artisan projects:domain-config:refresh --all ||
        echo_warning "Could not rewrite the domain vhosts of every PHP hosting project; 'pae projects:domain-config:refresh --all' retries"
    docker compose -f /opt/panelalpha/shared-hosting/docker-compose.yml exec -T core php artisan projects:wp-config:restrict --all ||
        echo_warning "Could not restrict the wp-config.php of every PHP hosting project; 'pae projects:wp-config:restrict --all' retries"
    docker compose -f /opt/panelalpha/shared-hosting/docker-compose.yml exec -T core php artisan projects:config-mounts:restrict --all ||
        echo_warning "Could not make the config mounts of every PHP hosting project read-only; 'pae projects:config-mounts:restrict --all' retries"
    docker compose -f /opt/panelalpha/shared-hosting/docker-compose.yml exec -T core php artisan system:nat:prune || true
    docker compose -f /opt/panelalpha/shared-hosting/docker-compose.yml exec -T core php artisan system:api-access:refresh ||
        echo_warning "Projects allowed to use the Engine API may still use its public address; 'pae system:api-access:refresh' retries"
}

install_panelalpha_engine() {

    if engine_has_address; then resolve_host_ipv4 warn; else resolve_host_ipv4; fi
    PUBLIC_HOST=$HOST_IPV4
    CORE_URL="https://${PUBLIC_HOST}:2011"
    API_URL="${CORE_URL}/api"
    # The MCP server is mounted at the root, not under /api - see routes/mcp.php.
    MCP_URL="${CORE_URL}/mcp"

    # create .env file based on example, only if not exists
    copy_missing /opt/panelalpha/shared-hosting/.env.example /opt/panelalpha/shared-hosting/.env
    record_core_runs_from_tree /opt/panelalpha/shared-hosting/.env
    # Root's alone before any password goes in (sed -i keeps the mode); the SFTP logins beside it hold every account's
    # password hash.
    bash /opt/panelalpha/shared-hosting/scripts/secure-engine-secrets.sh /opt/panelalpha/shared-hosting ||
        echo_warning "Could not make the engine's .env and SFTP logins readable by root alone"

    # Optional services sit behind compose profiles, so an .env without
    # COMPOSE_PROFILES would bring up the control plane alone: backfill 'full'.
    # An operator's own list is kept.
    if ! grep -q '^COMPOSE_PROFILES=' /opt/panelalpha/shared-hosting/.env; then
        if [ -n "$(tail -c1 /opt/panelalpha/shared-hosting/.env)" ]; then
            echo "" >>/opt/panelalpha/shared-hosting/.env
        fi
        echo "COMPOSE_PROFILES=full" >>/opt/panelalpha/shared-hosting/.env
    fi

    # core's data lives in core.sqlite by default; the legacy-mysql-core
    # profile (also used by int-updater.sh) keeps it on core-db.
    CORE_PROFILES=$(grep '^COMPOSE_PROFILES=' /opt/panelalpha/shared-hosting/.env | cut -d '=' -f2-)
    case ",${CORE_PROFILES}," in
    *,legacy-mysql-core,*)
        if ! grep -q '^CORE_DB_CONNECTION=' /opt/panelalpha/shared-hosting/.env; then
            if [ -n "$(tail -c1 /opt/panelalpha/shared-hosting/.env)" ]; then
                echo "" >>/opt/panelalpha/shared-hosting/.env
            fi
            cat >>/opt/panelalpha/shared-hosting/.env <<'EOF'
CORE_DB_CONNECTION=mysql
CORE_DB_HOST=database-core.shared-hosting.palocal
CORE_DB_DATABASE=core
CORE_DB_USERNAME=core
EOF
        fi

        # core-db's own password (unrelated to USERS_MYSQL_ROOT_PASSWORD
        # below): kept when the host has one, generated otherwise.
        CORE_MYSQL_PASSWORD=$(grep ^CORE_MYSQL_PASSWORD= /opt/panelalpha/shared-hosting/.env | cut -d '=' -f2-)
        if [ -z "${CORE_MYSQL_PASSWORD}" ]; then
            CORE_MYSQL_PASSWORD=$(random-string 12)
            sed -i 's/CORE_MYSQL_PASSWORD=/CORE_MYSQL_PASSWORD='$CORE_MYSQL_PASSWORD'/' /opt/panelalpha/shared-hosting/.env
        fi
        ;;
    esac

    # generate users mysql root password if not set
    USERS_MYSQL_ROOT_PASSWORD=$(grep ^USERS_MYSQL_ROOT_PASSWORD= /opt/panelalpha/shared-hosting/.env | cut -d '=' -f2-)
    if [ -z "${USERS_MYSQL_ROOT_PASSWORD}" ]; then
        USERS_MYSQL_ROOT_PASSWORD=$(random-string 12)
        sed -i 's/USERS_MYSQL_ROOT_PASSWORD=/USERS_MYSQL_ROOT_PASSWORD='$USERS_MYSQL_ROOT_PASSWORD'/' /opt/panelalpha/shared-hosting/.env
    fi

    # sites-pgsql's superuser password. An .env from before sites-pgsql has no
    # line for it, so it is appended rather than filled in. PostgreSQL keeps
    # the password it was first started with; this only ever sets it once.
    USERS_PGSQL_ROOT_PASSWORD=$(grep ^USERS_PGSQL_ROOT_PASSWORD= /opt/panelalpha/shared-hosting/.env | cut -d '=' -f2-)
    if [ -z "${USERS_PGSQL_ROOT_PASSWORD}" ]; then
        USERS_PGSQL_ROOT_PASSWORD=$(random-string 24)
        if grep -q '^USERS_PGSQL_ROOT_PASSWORD=' /opt/panelalpha/shared-hosting/.env; then
            sed -i 's/^USERS_PGSQL_ROOT_PASSWORD=.*/USERS_PGSQL_ROOT_PASSWORD='$USERS_PGSQL_ROOT_PASSWORD'/' /opt/panelalpha/shared-hosting/.env
        else
            if [ -n "$(tail -c1 /opt/panelalpha/shared-hosting/.env)" ]; then
                echo "" >>/opt/panelalpha/shared-hosting/.env
            fi
            echo "USERS_PGSQL_ROOT_PASSWORD=${USERS_PGSQL_ROOT_PASSWORD}" >>/opt/panelalpha/shared-hosting/.env
        fi
    fi

    # create .env-core files based on example, only if not exists
    copy_missing /opt/panelalpha/shared-hosting/.env-core.example /opt/panelalpha/shared-hosting/.env-core
    # 0640 root:www-data before any secret goes in; sed -i keeps both.
    bash /opt/panelalpha/shared-hosting/scripts/secure-env-core.sh /opt/panelalpha/shared-hosting/.env-core
    # retired settings
    sed -i '/^PRIVILEGED_\(BROKER_AREAS\|TRANSPORT\)=/d' /opt/panelalpha/shared-hosting/.env-core

    # set APP_URL in .env-core if not set
    CORE_APP_URL=$(grep ^APP_URL= /opt/panelalpha/shared-hosting/.env-core | cut -d '=' -f2-)
    if [ -z "${CORE_APP_URL}" ]; then
        sed -i 's#APP_URL=#APP_URL='$CORE_URL'#' /opt/panelalpha/shared-hosting/.env-core
    fi

    # Generate the Laravel key before the stack starts. Queue workers read the
    # empty APP_KEY at boot and keep it, so a key written after
    # `up -d` never reaches them until core restarts.
    if ! grep -q '^APP_KEY=.\+' /opt/panelalpha/shared-hosting/.env-core; then
        APP_KEY="base64:$(head -c 32 /dev/urandom | base64 | tr -d '\n')"
        if grep -q '^APP_KEY=' /opt/panelalpha/shared-hosting/.env-core; then
            sed -i "s|^APP_KEY=.*|APP_KEY=${APP_KEY}|" /opt/panelalpha/shared-hosting/.env-core
        else
            if [ -n "$(tail -c1 /opt/panelalpha/shared-hosting/.env-core)" ]; then
                echo "" >>/opt/panelalpha/shared-hosting/.env-core
            fi
            echo "APP_KEY=${APP_KEY}" >>/opt/panelalpha/shared-hosting/.env-core
        fi
    fi

    persist_app_uid

    # how account containers are isolated; empty leaves the app default (sysbox)
    if [ -n "$DIND_RUNTIME" ]; then
        if grep -q '^DIND_RUNTIME=' /opt/panelalpha/shared-hosting/.env-core; then
            sed -i "s#^DIND_RUNTIME=.*#DIND_RUNTIME=${DIND_RUNTIME}#" /opt/panelalpha/shared-hosting/.env-core
        else
            # a hand-edited .env-core may not end in a newline
            if [ -n "$(tail -c1 /opt/panelalpha/shared-hosting/.env-core)" ]; then
                echo "" >>/opt/panelalpha/shared-hosting/.env-core
            fi
            echo "DIND_RUNTIME=${DIND_RUNTIME}" >>/opt/panelalpha/shared-hosting/.env-core
        fi
        echo_warning "Account containers will use DIND_RUNTIME=${DIND_RUNTIME}"
    fi

    prepare_config_files
    # Again, for the SFTP logins and the FTP password file a fresh install has only now.
    bash /opt/panelalpha/shared-hosting/scripts/secure-engine-secrets.sh /opt/panelalpha/shared-hosting ||
        echo_warning "Could not make the engine's SFTP logins and FTP password file readable by root alone"

    cloudflare_address_ranges

    # create docker network if not exists
    echo_info "Creating the engine's networks"
    bash /opt/panelalpha/shared-hosting/scripts/ensure-docker-network.sh "${DOCKER_NETWORK_MTU}"
    # The accounts' network; sites-db and the registries join it.
    apply_tenant_network_firewall
    # Closed before every Docker start until the root broker binds it.
    bash /opt/panelalpha/shared-hosting/scripts/tenant-network-firewall.sh --install-units ||
        echo_warning "Could not install the tenant network's boot unit; after a reboot accounts run unfiltered until the root broker starts"

    # make sure systemd-resolved is disabled / no conflicts with sites-dns
    disable_systemd_resolved || true

    # firewall the host before anything listens on it
    harden_host

    # Containers under the old compose service keys (nginx, webserver, cron, ...)
    # are orphans; installer.sh never runs `down --remove-orphans`, and the old
    # host-networked `webserver` would hold :80/:443 against sites-http. Drop
    # them by service label before starting.
    mark_engine_stack_touched
    remove_renamed_containers
    bash /opt/panelalpha/shared-hosting/scripts/retire-dockerhub-mirror.sh /opt/panelalpha/shared-hosting/.env

    # sites-db and the registries join pash-tenants: without it the
    # stack cannot start, so stop here and say why rather than at compose.
    if ! docker network inspect pash-tenants >/dev/null 2>&1; then
        [ -n "${TENANT_NETWORK_ERROR:-}" ] ||
            echo_error "The accounts' network pash-tenants could not be created; the tenant-network-firewall messages above say why"
        echo_error "The accounts' network pash-tenants could not be created: ${TENANT_NETWORK_ERROR}"
    fi

    remove_unstarted_containers
    bash /opt/panelalpha/shared-hosting/scripts/keep-mail-queue.sh /opt/panelalpha/shared-hosting ||
        echo_warning "Mail that was waiting for delivery could not be kept"
    drop_link_local_listeners "${PANELALPHA_DIR:-/opt/panelalpha}/shared-hosting/webserver-config"
    echo_info "Starting the engine's services"
    start_engine_stack
    check_engine_stack sites-backend
    resume_broker_rotation

    # run database migrations
    wait_for_database
    # A re-run keeps core/bootstrap/cache; the app cache stays, it holds scheduler locks.
    docker compose -f /opt/panelalpha/shared-hosting/docker-compose.yml exec -T core php artisan optimize:clear --except=cache
    echo_info "Migrating the engine's database"
    docker compose -f /opt/panelalpha/shared-hosting/docker-compose.yml exec -T core php artisan migrate --force
    # A front moved behind nginx-proxy in this run serves nothing until the sites are rendered for nginx-proxy and the
    # PHP webserver runs on 127.0.0.1:8098: do it as soon as core can, not at the end of the update.
    if [ "${FRONT_MOVED:-0}" = 1 ]; then
        render_webserver_config
    fi
    resume_core_background
    # What is left takes seconds per project, and the new release already serves them.
    discard_engine_snapshot
    leave_engine_maintenance
    ensure_default_backup_store
    update_recipes
    if [ "$ENGINE_OP" = update ]; then
        echo_info "Bringing every project's configuration up to date"
        keep_installs_from_repeating
        move_projects_off_core_network
    fi
    # With the accounts off core's network, the sites database's root signs in from there only, not from
    # pash-tenants, where every account reaches it.
    bash /opt/panelalpha/shared-hosting/scripts/restrict-sites-db-root.sh /opt/panelalpha/shared-hosting/docker-compose.yml ||
        echo_warning "The sites database's root may still sign in from the accounts' network; the update retries it"
    [ "$ENGINE_OP" != update ] || refresh_project_configuration
    # Exim listens on docker0's gateway, which differs per host (bip, or a
    # 172.17 clash), and on pash-tenants' gateway, the PA_SMTP_HOST container
    # projects get, and relays for pash-tenants; all are read from Docker.
    service_deferred mail ||
        docker compose -f /opt/panelalpha/shared-hosting/docker-compose.yml exec -T core php artisan system:exim:rebuild --networks || true
    if [ "$ENABLE_NAT" = 1 ]; then
        docker compose -f /opt/panelalpha/shared-hosting/docker-compose.yml exec -T core php artisan system:nat:build --replace-default-ipv4 || true
    fi
}

clean_installer() {
    rm -rf "$INSTALL_DIR"
}

# The engine's served certificate, crt/server.cert on :2011.
# A name (--domain or the recorded cert_domain) gets Let's Encrypt, no name the IP certificate.
# The name is a core setting either way, so `pae-artisan ssl:engine-cert:request`
# and the renewal cron keep using it.
request_certificates() {
    if [ -n "$DOMAIN" ]; then
        docker compose -f /opt/panelalpha/shared-hosting/docker-compose.yml exec -T core php artisan settings:set cert_domain "$DOMAIN" >/dev/null \
            || echo_warning "Could not record the cert_domain setting"
    fi
    if [ -n "$CERT_EMAIL" ]; then
        docker compose -f /opt/panelalpha/shared-hosting/docker-compose.yml exec -T core php artisan settings:set cert_email "$CERT_EMAIL" >/dev/null \
            || echo_warning "Could not record the cert_email setting"
    fi

    local cert_name="$DOMAIN"
    if [ -z "$cert_name" ]; then
        cert_name=$(docker compose -f /opt/panelalpha/shared-hosting/docker-compose.yml exec -T core php artisan settings:get cert_domain 2>/dev/null | tr -d '\r' | tail -n 1)
    fi

    if [ "$NO_CERT_REQUEST" = 1 ]; then
        if [ -n "$cert_name" ]; then
            echo_info "Not requesting a certificate (--no-cert-request). Point ${cert_name} at this host, then:"
            echo_info "  pae-artisan ssl:engine-cert:request"
        else
            echo_info "Not requesting a certificate (--no-cert-request); staying on the self-signed one."
            echo_info "  pae-artisan ssl:engine-cert:request --domain panel.example.com"
        fi

        return
    fi

    # Resolve the address here: set_default_ip is the only other writer of
    # $IPV4, and an unset one tests as public. A private address means Let's
    # Encrypt cannot reach :80 -- unless --no-local-ip says the public one
    # forwards here, or the administrator named a domain that does.
    IPV4=$(cloud_public_ipv4) || IPV4=$(route_source_ipv4)
    local private=0
    if [ -z "$IPV4" ] || ipcalc "$IPV4" | grep -q 'Private Internet'; then
        private=1
        if [ "$NO_LOCAL_IP" = 1 ]; then
            IPV4=$(public_ipv4) || IPV4=''
            [ -n "$IPV4" ] && ! ipcalc "$IPV4" | grep -q 'Private Internet' && private=0
        fi
    fi
    if [ "$private" = 1 ] && [ -z "$cert_name" ]; then
        echo_warning "Skipping Let's Encrypt for ${IPV4:-an unknown address}: not a public address, and no --domain"
        return
    fi

    # No name was asked for, so the address is the name: an IP certificate does
    # not draw on the shared .panelalpha.direct weekly allowance. It lives about
    # six days (short-lived profile), so the six-hourly renewal is required.
    if [ -z "$cert_name" ]; then
        if [ "$private" = 0 ]; then
            if bash /opt/panelalpha/shared-hosting/scripts/letsencrypt-request-ip-cert.sh "$IPV4" --install; then
                ENGINE_CERT_IP="$IPV4"
            else
                echo_warning "Could not obtain the Let's Encrypt IP certificate; staying on the self-signed one"
            fi
        fi
    else
        # An administrator named the engine, so the certificate is for that
        # name. The IP certificate is still obtained and kept beside it,
        # unserved, as the fallback when the name cannot be validated.
        if [ "$private" = 0 ]; then
            bash /opt/panelalpha/shared-hosting/scripts/letsencrypt-request-ip-cert.sh "$IPV4" \
                || echo_warning "Could not obtain the Let's Encrypt IP certificate"
        fi

        # The script detects the public address itself when none is passed.
        local ip_arg=''
        [ "$private" = 0 ] && ip_arg="--ip=${IPV4}"
        if bash /opt/panelalpha/shared-hosting/scripts/letsencrypt-request-cert.sh $ip_arg; then
            ENGINE_CERT_DOMAIN=$(docker compose -f /opt/panelalpha/shared-hosting/docker-compose.yml exec -T core php artisan settings:get cert_domain 2>/dev/null | tr -d '\r' | tail -n 1)
        else
            echo_warning "Could not obtain a Let's Encrypt certificate for ${cert_name}"
            if [ "$private" = 0 ] && [ -f /etc/letsencrypt/live/panelalpha-engine-ip-cert/fullchain.pem ]; then
                bash /opt/panelalpha/shared-hosting/scripts/letsencrypt-request-ip-cert.sh "$IPV4" --install \
                    && ENGINE_CERT_IP="$IPV4" \
                    || echo_warning "Staying on the self-signed certificate"
            else
                echo_warning "Staying on the self-signed certificate"
            fi
        fi
    fi

    # The script moved APP_URL onto the certificate's name; the URLs printed
    # at the end follow it too.
    local served="${ENGINE_CERT_DOMAIN:-$ENGINE_CERT_IP}"
    if [ -n "$served" ]; then
        CORE_URL="https://${served}:2011"
        API_URL="${CORE_URL}/api"
        MCP_URL="${CORE_URL}/mcp"
    fi
}

# A hash of sites-http's config directory; fails when the webserver is unknown.
webserver_config_state() {
    local host="$PANELALPHA_DIR/shared-hosting" variant
    variant=$(sed -n 's/.*com\.panelalpha\.webserver=\([a-z-]*\).*/\1/p' "$host/docker-compose.yml-webserver" 2>/dev/null | head -n1)
    [ -n "$variant" ] && [ -d "$host/webserver-config/$variant" ] || return 1
    (cd "$host/webserver-config/$variant" && set -o pipefail && find . -type f -print0 | LC_ALL=C sort -z | xargs -0r sha256sum | sha256sum | cut -d' ' -f1)
}

webserver_running() {
    docker compose -f "$PANELALPHA_DIR/shared-hosting/docker-compose.yml" ps --services --filter status=running 2>/dev/null | grep -qx sites-http
}

# What a reload cannot always move on a running sites-http: the addresses it listens on (nginx keeps its own wildcard
# socket and cannot bind an address-specific one beside it). A hash of those lines alone; fails when the webserver is
# unknown. Vhost addresses that are not listeners, (Open)LiteSpeed's extProcessor ones, are not read.
webserver_listen_state() {
    local host="$PANELALPHA_DIR/shared-hosting" variant dir pattern
    local -a files
    variant=$(sed -n 's/.*com\.panelalpha\.webserver=\([a-z-]*\).*/\1/p' "$host/docker-compose.yml-webserver" 2>/dev/null | head -n1)
    dir="$host/webserver-config/$variant"
    [ -n "$variant" ] && [ -d "$dir" ] || return 1
    case "$variant" in
    nginx | nginx-proxy) pattern='^[[:space:]]*listen[[:space:]]' files=("$dir") ;;
    apache) pattern='^[[:space:]]*Listen[[:space:]]' files=("$dir") ;;
    litespeed) pattern='<address>' files=("$dir/httpd_config.xml") ;;
    openlitespeed) pattern='^[[:space:]]*address[[:space:]]' files=("$dir/httpd_config.conf") ;;
    *) return 1 ;;
    esac
    { grep -rhE "$pattern" "${files[@]}" 2>/dev/null || true; } | sed 's/^[[:space:]]*//; s/[[:space:]]*$//' |
        LC_ALL=C sort -u | sha256sum | cut -d' ' -f1
}

# The render reloads every webserver onto what it wrote (system:webserver:render --reload fails when the front's reload
# does). An install restarts sites-http anyway: the shipped wildcard `listen 80` moves to the host's addresses, which a
# reload cannot rebind. An update restarts it only when a reload is not enough -- the render or its reload failed, it
# is not running, or its listeners moved -- since a restart takes the panel and every site off 80/443 for seconds.
render_webserver_config() {
    local before listen_before rendered=1
    before=$(webserver_config_state) || before=''
    listen_before=$(webserver_listen_state) || listen_before=''
    seed_php_server_config
    if ! docker compose -f /opt/panelalpha/shared-hosting/docker-compose.yml exec -T core php artisan system:webserver:render --reload; then
        echo_warning "Could not rebuild the webserver configuration"
        rendered=0
    fi
    start_php_server
    if [ "$ENGINE_OP" = update ] && [ -n "$before" ] && webserver_running; then
        if [ "$(webserver_config_state)" = "$before" ]; then
            echo_info "nginx-proxy already runs this configuration on 80/443; no restart needed"
            return 0
        fi
        if [ "$rendered" = 1 ] && [ -n "$listen_before" ] && [ "$(webserver_listen_state)" = "$listen_before" ]; then
            echo_info "sites-http reloaded onto the new configuration; it listens where it did, so no restart needed"
            return 0
        fi
    fi
    docker compose -f /opt/panelalpha/shared-hosting/docker-compose.yml restart sites-http \
        || echo_warning "Could not restart the webserver"
}

# The render writes into the shared (Open)LiteSpeed's own configuration, so a first one is copied from its image
# before it, or the render fails and the server starts on the image's default, which does not listen on 8098.
seed_php_server_config() {
    local dir=${PANELALPHA_DIR:-/opt/panelalpha}/shared-hosting server
    server=$(shared_php_server "$dir")
    [ -n "$server" ] || return 0
    seed_litespeed_config "$dir" "$server" ||
        echo_warning "Could not copy the default ${server} configuration from its image"
}

# The shared PHP server behind nginx-proxy, started once its configuration is rendered (127.0.0.1:8098 only), so a
# configuration left from a front on 80/443 never competes with nginx-proxy. A running one already took the
# render's reload. Nothing to start when Apache runs in each account container.
start_php_server() {
    local dir=/opt/panelalpha/shared-hosting server waited=0
    server=$(shared_php_server "$dir")
    [ -n "$server" ] || return 0
    if ! docker compose -f "$dir/docker-compose.yml" up -d sites-backend; then
        echo_warning "Could not start the PHP webserver behind nginx-proxy (sites-backend)"
        return 0
    fi
    until php_server_listening; do
        if [ "$waited" -ge 60 ]; then
            echo_warning "The ${server} PHP webserver is not listening on 127.0.0.1:8098; PHP sites answer 502 until it does"
            return 0
        fi
        sleep 2
        waited=$((waited + 2))
    done
}

# A connection to 127.0.0.1:8098 with bash's own /dev/tcp, as webserver.sh checks it.
php_server_listening() {
    (exec 3<>/dev/tcp/127.0.0.1/8098) 2>/dev/null
}

# (Open)LiteSpeed's image copies its default configuration only into an empty conf directory, and the engine writes
# files there first (update-cloudflare-ips.sh, serial.no): copied from the image while the real config file is
# missing, keeping those files.
seed_litespeed_config() { # <engine dir> <server>
    local config
    case $2 in
    litespeed) config="$1/webserver-config/litespeed/httpd_config.xml" ;;
    openlitespeed) config="$1/webserver-config/openlitespeed/httpd_config.conf" ;;
    *) return 0 ;;
    esac
    [ -f "$config" ] && return 0
    mkdir -p "$(dirname "$config")"
    docker compose -f "$1/docker-compose.yml" run --rm --no-deps --entrypoint sh sites-backend \
        -c 'cp -Rn /usr/local/lsws/.conf/. /usr/local/lsws/conf/' >/dev/null || return 1
    [ -f "$config" ]
}

post_install_config() {
    # Hardening ran before the stack came up, in harden_host.
    set_default_ip
    configure_quota
    configure_home_mounts
    configure_lxcfs
    configure_apparmor
    # Before request_certificates: an ACME HTTP-01 challenge is answered through
    # this webserver, so take its restart before any challenge is in flight.
    echo_info "Rendering the webserver configuration"
    render_webserver_config
    # After set_default_ip: the certificate name is a core setting, so the
    # database has to answer first.
    request_certificates
    # The name exim sends as comes from default_ipv4 or the certificate name, neither of which a fresh install had when
    # install_panelalpha_engine rebuilt exim: without this its own-sender router stays empty until the first update, and
    # every bounce to that name is frozen in the queue instead of dropped.
    service_deferred mail ||
        docker compose -f /opt/panelalpha/shared-hosting/docker-compose.yml exec -T core php artisan system:exim:rebuild --networks ||
        echo_warning "Could not rebuild the mail config for this server's sending name; 'pae system:exim:rebuild --networks' retries"
    bash /opt/panelalpha/shared-hosting/scripts/pae-command.sh register || echo_warning "Could not install the pae command"
    if [ -n "$INSTALL_EMAIL" ]; then
        docker compose -f /opt/panelalpha/shared-hosting/docker-compose.yml exec -T core php artisan settings:set email "$INSTALL_EMAIL" >/dev/null \
            || echo_warning "Could not record the email setting"
    fi
    if [ "${PREPARE_IMAGE:-0}" = 1 ]; then
        echo_info "Building and pulling the base images deploys need"
        bash /opt/panelalpha/shared-hosting/scripts/prewarm-images.sh --foreground ||
            echo_error "Could not prepare the base images; the image would download them on every clone"
        return 0
    fi
    # Register notification email + probe URL with monitoring (best-effort), detached so the run's end does not wait.
    (
        close_inherited_fds
        exec setsid docker compose -f /opt/panelalpha/shared-hosting/docker-compose.yml exec -T core php artisan telemetry:enable
    ) </dev/null >/dev/null 2>&1 &
    # Build the shared PHP base images now, in the background: without this the
    # ~150s per PHP minor is paid by whichever customer deploys that minor first.
    bash /opt/panelalpha/shared-hosting/scripts/prewarm-images.sh || echo_warning "Could not start image prewarm"
}

# owner/repo out of whatever spelling was passed, for the lines an operator
# reads. Credentials in a URL are dropped with the rest of it.
repo_label() {
    printf '%s' "$1" |
        sed -E 's#^[a-z][a-z0-9+.-]*://##; s#^[^/@]+@##; s#\.git$##; s#/+$##' |
        awk -F/ '{ if (NF >= 2) printf "%s/%s", $(NF-1), $NF; else printf "%s", $0 }'
}

# Expand owner/repo / schemeless hosts like engine GitRepoInput.
normalize_deploy_repo_url() {
    local raw="$1"
    raw="${raw#"${raw%%[![:space:]]*}"}"
    raw="${raw%"${raw##*[![:space:]]}"}"
    case "$raw" in
    '' | ssh://* | git@*)
        printf '%s' "$raw"
        return 0
        ;;
    esac
    if [[ "$raw" =~ ^[a-zA-Z][a-zA-Z0-9+.-]*:// ]]; then
        printf '%s' "$raw"
        return 0
    fi
    if [[ "$raw" =~ ^[^/\ .]+/[^/\ ]+$ ]]; then
        printf 'https://github.com/%s' "$raw"
        return 0
    fi
    printf 'https://%s' "${raw#/}"
}

# Classify git ls-remote stderr (GitRemoteProbe signatures).
classify_git_ls_remote_failure() { # stderr_text has_token(0|1)
    local stderr="$1" has_token="${2:-0}"
    local low
    low=$(printf '%s' "$stderr" | tr '[:upper:]' '[:lower:]')

    case "$low" in
    *'could not resolve host'* | *'could not resolve proxy'* | *'failed to connect'* | \
        *'connection refused'* | *'connection timed out'* | *'network is unreachable'* | \
        *'ssl certificate problem'* | *'gnutls_handshake'* | *'empty reply from server'*)
        printf '%s' 'unreachable'
        return 0
        ;;
    esac

    case "$low" in
    *'could not read username'* | *'authentication failed'* | *'invalid username or password'* | \
        *'terminal prompts disabled'* | *'http basic: access denied'* | *'403 forbidden'* | \
        *'401 unauthorized'*)
        if [ "$has_token" = 1 ]; then
            printf '%s' 'rejected'
        else
            printf '%s' 'requires_token'
        fi
        return 0
        ;;
    esac

    case "$low" in
    *'repository not found'* | *'not found: did you run git update-server-info'* | \
        *'the project you were looking for could not be found'* | \
        *'does not appear to be a git repository'*)
        if [ "$has_token" != 1 ]; then
            printf '%s' 'requires_token'
        else
            printf '%s' 'not_found'
        fi
        return 0
        ;;
    esac

    printf '%s' 'unreadable'
}

# Fail before install/update when --repo cannot be read (private without token).
validate_deploy_repo_access() {
    [ -n "$DEPLOY_REPO" ] || return 0

    local url token has_token=0 err outcome host askpass="" workspace="" rc
    url=$(normalize_deploy_repo_url "$DEPLOY_REPO")
    token="$DEPLOY_GIT_TOKEN"

    case "$url" in
    ssh://* | git@*)
        echo_error "SSH repository URLs are not supported. Use an HTTPS URL and pass --git-token for private repositories."
        ;;
    esac

    if [[ "$url" =~ ^[a-zA-Z][a-zA-Z0-9+.-]*://[^/@]+@ ]]; then
        has_token=1
    fi
    if [ -n "$token" ]; then
        has_token=1
    fi

    if ! command -v git >/dev/null 2>&1; then
        echo_warning "git is not installed; skipping early --repo reachability check."
        return 0
    fi

    workspace=$(mktemp -d 2>/dev/null || true)
    if [ -n "$token" ] && [ -n "$workspace" ]; then
        askpass="$workspace/askpass.sh"
        {
            printf '#!/bin/sh\n'
            printf "printf '%%s' '"
            printf '%s' "$token" | sed "s/'/'\\\\''/g"
            printf "'\n"
        } >"$askpass"
        chmod 700 "$askpass" || askpass=""
    fi

    set +e
    if [ -n "$askpass" ]; then
        if command -v timeout >/dev/null 2>&1; then
            err=$(timeout 10 env GIT_TERMINAL_PROMPT=0 GIT_ASKPASS="$askpass" SSH_ASKPASS="$askpass" \
                LC_ALL=C LANG=C git -c credential.helper= -c core.askpass= ls-remote --heads -- "$url" 2>&1 >/dev/null)
        else
            err=$(env GIT_TERMINAL_PROMPT=0 GIT_ASKPASS="$askpass" SSH_ASKPASS="$askpass" \
                LC_ALL=C LANG=C git -c credential.helper= -c core.askpass= ls-remote --heads -- "$url" 2>&1 >/dev/null)
        fi
    else
        if command -v timeout >/dev/null 2>&1; then
            err=$(timeout 10 env GIT_TERMINAL_PROMPT=0 GIT_ASKPASS=/bin/false SSH_ASKPASS=/bin/false \
                LC_ALL=C LANG=C git -c credential.helper= -c core.askpass= ls-remote --heads -- "$url" 2>&1 >/dev/null)
        else
            err=$(env GIT_TERMINAL_PROMPT=0 GIT_ASKPASS=/bin/false SSH_ASKPASS=/bin/false \
                LC_ALL=C LANG=C git -c credential.helper= -c core.askpass= ls-remote --heads -- "$url" 2>&1 >/dev/null)
        fi
    fi
    rc=$?
    set -e
    [ -n "$workspace" ] && rm -rf "$workspace"

    [ "$rc" -eq 0 ] && return 0

    if [ "$rc" -eq 124 ]; then
        host=$(printf '%s' "$url" | sed -E 's#^[a-zA-Z][a-zA-Z0-9+.-]*://([^/@]+@)?([^/]+).*#\2#')
        echo_error "${host:-The repository host} did not answer within 10s. Check the address and network, then retry."
    fi

    outcome=$(classify_git_ls_remote_failure "$err" "$has_token")
    host=$(printf '%s' "$url" | sed -E 's#^[a-zA-Z][a-zA-Z0-9+.-]*://([^/@]+@)?([^/]+).*#\2#')
    : "${host:=the repository host}"

    case "$outcome" in
    requires_token)
        echo_error "This repository is private, or does not exist. Pass a read token as --git-token, or check the address."
        ;;
    rejected)
        echo_error "The token was refused by ${host}. Check it has not expired and that it grants read access to this repository."
        ;;
    not_found)
        echo_error "No such repository on ${host}, or the token cannot see it."
        ;;
    unreachable)
        echo_error "Could not reach ${host}. This host must be able to open an HTTPS connection to it."
        ;;
    *)
        local first
        first=$(printf '%s\n' "$err" | sed '/^[[:space:]]*$/d' | head -n1 | cut -c1-300)
        echo_error "The repository could not be read: ${first:-no output from git}"
        ;;
    esac
}

# TUI --configure writes this so the background worker does not ls-remote again.
mark_deploy_repo_access_ok() {
    [ -n "${RUN_DIR:-}" ] && [ -d "$RUN_DIR" ] || return 0
    : >"$RUN_DIR/repo_access_ok"
}

# Probe once: --configure for TUI, or main path when --no-tui / direct installer.
ensure_deploy_repo_access() {
    [ -n "$DEPLOY_REPO" ] || return 0
    if [ -n "${RUN_DIR:-}" ] && [ -f "$RUN_DIR/repo_access_ok" ]; then
        return 0
    fi
    validate_deploy_repo_access
    mark_deploy_repo_access_ok
}


# One field out of `project:create --json`. jq where the host has it (the
# installer installs it), a narrow sed where a deploy-only run on an older
# host does not.
json_field() { # json_field <name> <json>
    if command -v jq >/dev/null 2>&1; then
        printf '%s' "$2" | jq -r --arg k "$1" '.data[$k] // empty' 2>/dev/null
        return 0
    fi
    printf '%s' "$2" | sed -n "s/.*\"$1\":\"\\([^\"]*\\)\".*/\\1/p" | head -n1
}

# The reason project:create gave: its first unindented line (the deploy log it
# streams is indented, and the reason follows it on stderr), else the log's
# "Deploy failed: …", else the last non-empty line. Never the "Deploy log:"
# hint, nor the "In <file> line <n>:" header artisan puts above an exception.
deploy_error_reason() {
    local out="$1" line reason="" failed=""
    while IFS= read -r line; do
        case "$line" in
        '' | [[:space:]]* | 'Deploy log:'* | 'In '*' line '*':') ;;
        *)
            [ -n "$reason" ] || reason=$(printf '%s' "$line" | sed -E 's/[[:space:]]+$//')
            ;;
        esac
        case "$line" in
        *'Deploy failed:'*)
            failed=$(printf '%s' "$line" | sed -E 's/.*Deploy failed:[[:space:]]*//; s/[[:space:]]+$//')
            ;;
        esac
    done <<EOF
$out
EOF
    [ -n "$reason" ] || reason="$failed"
    if [ -z "$reason" ]; then
        reason=$(printf '%s\n' "$out" | sed '/^[[:space:]]*$/d' | tail -n1 | sed -E 's/^[[:space:]]+//; s/[[:space:]]+$//')
    fi
    printf '%s' "$reason"
}

# Whether the running core's project:create knows --tunnel (Engine 2.5.1 and later).
core_create_takes_tunnel() {
    docker compose -f /opt/panelalpha/shared-hosting/docker-compose.yml exec -T core \
        php artisan project:create --help 2>/dev/null | grep -q -- '--tunnel'
}

# Whether the running core's project:create knows --no-domain (Engine 2.5.1 and later).
core_create_takes_no_domain() {
    docker compose -f /opt/panelalpha/shared-hosting/docker-compose.yml exec -T core \
        php artisan project:create --help 2>/dev/null | grep -q -- '--no-domain'
}

# Whether the running core knows project:domain:withdraw (Engine 2.5.1 and later).
core_has_domain_withdraw() {
    core_artisan project:domain:withdraw --help >/dev/null 2>&1
}

# Whether the running core's project:create knows --update-existing (Engine 2.3.0 and later).
core_create_updates_existing() {
    docker compose -f /opt/panelalpha/shared-hosting/docker-compose.yml exec -T core \
        php artisan project:create --help 2>/dev/null | grep -q -- '--update-existing'
}

# Edition image source: deploy a prebuilt panel image as this engine's own
# full-privileges self-project, a one-service compose project exposing 80 with
# its state on an /app/data volume. The engine delivers PANELALPHA_ENGINE_URL/
# _TOKEN/_CA itself, so only the panel's own env is passed.

core_artisan() {
    docker compose -f /opt/panelalpha/shared-hosting/docker-compose.yml exec -T core \
        php artisan "$@"
}

have_deploy_target() {
    [ "${PREPARE_IMAGE:-0}" != 1 ] || return 1
    [ -n "$DEPLOY_REPO" ] || [ -n "$DEPLOY_IMAGE" ]
}

run_deploy_target() {
    ! is_panel_deploy || PANEL_DEPLOY_RAN=1
    if [ -n "$DEPLOY_IMAGE" ]; then
        deploy_panel_image
    else
        deploy_repository
    fi
}

# True when the caller already passed KEY among its --env-var pairs.
panel_has_env() {
    local key="$1" pair
    for pair in "${DEPLOY_ENV_VARS[@]+"${DEPLOY_ENV_VARS[@]}"}"; do
        [ "${pair%%=*}" = "$key" ] && return 0
    done
    return 1
}

# The main domain of the panel project, read from the engine's domain list (its
# earliest-created, i.e. first, row for the project). Empty when it cannot be read.
panel_primary_domain() {
    core_artisan domain:list "--project=${PANEL_PROJECT}" 2>/dev/null | awk -F'|' '
        /^[[:space:]]*\+/ { next }
        NF < 7 { next }
        { d = $3; gsub(/^[[:space:]]+|[[:space:]]+$/, "", d) }
        d == "" || d == "Domain" { next }
        { print d; exit }
    '
}

# Whether the panel project has a main domain; one served on this host's
# address alone has none.
panel_has_main_domain() {
    local d
    for d in $(core_artisan domain:list "--project=${PANEL_PROJECT}" 2>/dev/null | awk -F'|' '
        /^[[:space:]]*\+/ { next }
        NF < 7 { next }
        { d = $3; gsub(/^[[:space:]]+|[[:space:]]+$/, "", d) }
        d == "" || d == "Domain" { next }
        { print d }
    '); do
        core_artisan domain:show "$d" 2>/dev/null | grep -Eq '^\|[[:space:]]*Type[[:space:]]*\|[[:space:]]*main[[:space:]]*\|' && return 0
    done
    return 1
}

# The panel answers on this host's address alone, so a main domain an earlier
# install had the engine generate for it (on a certificate browsers refuse, with
# the engine's names sent there) goes. A name someone gave it stays. Never fails
# the run.
panel_withdraw_generated_domain() {
    [ -z "$PANEL_DOMAIN" ] || return 0
    is_ip_address "$(url_host "$PANEL_URL")" || return 0
    core_has_domain_withdraw || return 0
    local name out
    name=$(panel_primary_domain)
    [ -n "$name" ] || return 0
    if out=$(core_artisan project:domain:withdraw "--project=${PANEL_PROJECT}" 2>&1); then
        case "$out" in
        *"nothing to do"*) : ;;
        *) echo_info "The panel is served on $(url_host "$PANEL_URL") only: removed its generated name ${name}" ;;
        esac
    else
        echo_warning "The panel keeps the name ${name}: $(printf '%s\n' "$out" | grep -v '^[[:space:]]*$' | tail -n 1)"
    fi
}

# Adopt <domain> as the panel's host/URL/main domain. Does not overwrite a URL
# the caller gave.
panel_adopt_domain() {
    local d="$1"
    [ -n "$d" ] || return 0
    PANEL_HOST="$d"
    PANEL_DOMAIN="$d"
    [ -n "$PANEL_URL" ] || PANEL_URL="https://${d}"
}

# The address the panel answers on when no --panel-url names one: the source
# address of the default route when it is public. Behind NAT, the public address
# when it leads back to this host (bound here, or serving this host's certificate
# on 443) or --no-local-ip says it forwards here. Otherwise this host's own
# address: a public address that does not lead here names a router, and Sanctum
# starts no session for an origin browsers do not use. Empty when none is read.
panel_host_address() {
    local ip public
    ip=$(cloud_public_ipv4) || ip=''
    if [ -n "$ip" ]; then
        printf '%s' "$ip"
        return 0
    fi
    ip=$(route_source_ipv4)
    if [ -z "$ip" ] || ipcalc "$ip" 2>/dev/null | grep -q 'Private Internet'; then
        public=$(public_ipv4) || public=''
        if [ -n "$public" ] && { [ "${NO_LOCAL_IP:-0}" = 1 ] || [ -z "$ip" ] || address_leads_here "$public"; }; then
            ip=$public
        fi
    fi
    printf '%s' "$ip"
}

# Whether <address> reaches this host: bound on one of its interfaces, or
# answering 443 with the certificate this host's own 443 answers with.
address_leads_here() { # <address>
    local here
    ip -o addr show 2>/dev/null | awk '{print $4}' | cut -d/ -f1 | grep -qxF -- "$1" && return 0
    here=$(tls_fingerprint 127.0.0.1)
    [ -n "$here" ] && [ "$(tls_fingerprint "$1")" = "$here" ]
}

tls_fingerprint() { # <address>
    echo | timeout 8 openssl s_client -connect "${1}:443" 2>/dev/null |
        openssl x509 -noout -fingerprint -sha256 2>/dev/null || true
}

# The command that moves the panel to another address: the install one-liner run
# again with --panel-url. The URL is kept in the engine's own record of the
# panel's env, which every render of its .env reads, so a re-run, not an edit of
# that .env, changes it.
panel_move_command() { # <url>
    if [ -n "$DEPLOY_EDITION" ]; then
        printf "curl --proto '=https' -fsSL https://get.panelalpha.com/%s | sh -s -- --panel-url %s" "$DEPLOY_EDITION" "$1"
    else
        printf 'installer.sh --image %s --image-tag %s --panel-url %s' "$DEPLOY_IMAGE" "$DEPLOY_IMAGE_TAG" "$1"
    fi
}

# Say which address the panel was given and why, when it is not simply the
# public address of this host's network card.
panel_address_note() { # <address chosen>
    local chosen="$1" route public
    [ -n "$chosen" ] || return 0
    route=$(route_source_ipv4)
    [ -n "$route" ] && ! ipcalc "$route" 2>/dev/null | grep -q 'Private Internet' && return 0
    if [ "$chosen" != "$route" ]; then
        echo_info "The panel answers on ${chosen}, the public address this host is reached at (its own is ${route:-unknown})."
        return 0
    fi
    public=$(public_ipv4) || public=''
    if [ -n "$public" ] && [ "$public" != "$chosen" ]; then
        echo_info "The panel answers on ${chosen}, this host's own address: ${public}, the address its network is seen at from the internet, does not lead back to this host (NAT with no forward of 443)."
    else
        echo_info "The panel answers on ${chosen}, a private address."
    fi
    echo_info "To move it to a name or address others reach, run: $(panel_move_command 'https://<name or address>')"
}

# The domain the panel 1.x of `--import-1x local` was opened at: its Client Area's or Admin Area's URL, else the
# one name its certificate is for. 1.x answered on any name and set those URLs to its address on install. Empty when
# none is a name that resolves: no one could open the panel there.
panel_1x_domain() {
    [ "$IMPORT_1X" = local ] || return 0
    local host
    for host in "$(panel_1x_setting userapp.url)" "$(panel_1x_setting adminapp.url)" "$(panel_1x_certificate_name)"; do
        host=$(url_host "$host" | tr '[:upper:]' '[:lower:]')
        [[ "$host" =~ ^[a-z0-9-]+(\.[a-z0-9-]+)+$ ]] || continue
        ! is_ip_address "$host" || continue
        getent ahosts "$host" >/dev/null 2>&1 || continue
        printf '%s' "$host"
        return 0
    done
}

# The panel 1.x keeps its URLs in the table `settings`; `system_settings` holds the licence and the revision.
panel_1x_setting() { # <name>
    local settings="$MIGRATION_DIR/panel-1x/tables/settings.jsonl"
    [ -f "$settings" ] || return 0
    sed -n "/\"name\": *\"${1//./\\.}\"/s/.*\"value\": *\"\\([^\"]*\\)\".*/\\1/p" "$settings" | head -n 1 | tr -d '\\'
}

# The file a certificate setting of the panel 1.x's .env names; relative ones are in its directory, now set aside.
panel_1x_certificate_file() { # <SSL_CERT_FULLCHAIN | SSL_CERT_PRIVKEY>
    local was file
    was=$(cat "$MIGRATION_DIR/panel-1x/app-dir" 2>/dev/null) || return 0
    [ -f "${was}-1x/.env" ] || return 0
    file=$(sed -nE "s/^$1=\"?([^\"]*)\"?\$/\\1/p" "${was}-1x/.env" | tail -n 1 | tr -d '\r')
    case "$file" in
    '') return 0 ;;
    "$was"/*) file="${was}-1x/${file#"$was"/}" ;;
    /*) : ;;
    *) file="${was}-1x/${file#./}" ;;
    esac
    [ ! -f "$file" ] || printf '%s' "$file"
}

# The name the panel 1.x's certificate is for. Empty for one with several names or a wildcard: which of them the
# panel had is not known.
panel_1x_certificate_name() {
    local cert names
    cert=$(panel_1x_certificate_file SSL_CERT_FULLCHAIN)
    [ -n "$cert" ] || return 0
    names=$(openssl x509 -in "$cert" -noout -ext subjectAltName 2>/dev/null | tr ',' '\n' | sed -nE 's/^[[:space:]]*DNS:([^[:space:]]+).*/\1/p') || return 0
    [ "$(printf '%s\n' "$names" | wc -l)" = 1 ] || return 0
    printf '%s' "$names"
}

# The panel 1.x's own certificate goes on with its domain, so a proxy that checks it (Cloudflare's Full (strict))
# still reaches the panel. Not one it signed itself, nor one that is for another name or about to expire.
keep_panel_1x_certificate() {
    [ "$IMPORT_1X" = local ] && [ -n "$PANEL_DOMAIN" ] || return 0
    local cert key
    cert=$(panel_1x_certificate_file SSL_CERT_FULLCHAIN)
    key=$(panel_1x_certificate_file SSL_CERT_PRIVKEY)
    [ -n "$cert" ] && [ -n "$key" ] || return 0
    [ "$(openssl x509 -in "$cert" -noout -subject_hash 2>/dev/null)" != "$(openssl x509 -in "$cert" -noout -issuer_hash 2>/dev/null)" ] || return 0
    openssl x509 -in "$cert" -noout -checkhost "$PANEL_DOMAIN" 2>/dev/null | grep -q 'does match' || return 0
    openssl x509 -in "$cert" -noout -checkend 86400 >/dev/null 2>&1 || return 0
    if cat "$cert" <(echo) "$key" | core_artisan ssl:project-cert:install "$PANEL_DOMAIN" >/dev/null 2>&1; then
        echo_info "Panel hostname ${PANEL_DOMAIN} keeps the panel 1.x's certificate, valid until $(openssl x509 -in "$cert" -noout -enddate | cut -d= -f2). The engine does not renew it."
        case "${DEPLOY_WARNING:-}" in "https://${PANEL_DOMAIN} is served a certificate browsers will refuse"*) DEPLOY_WARNING='' ;; esac
    else
        echo_warning "Could not install the panel 1.x's certificate for ${PANEL_DOMAIN}. Until the domain has a trusted one, a proxy that checks certificates cannot reach it: cat ${cert} ${key} | pae ssl:project-cert:install ${PANEL_DOMAIN}"
    fi
}

# PANEL_URL when no --panel-url names one. A redeploy keeps the running panel's
# APP_URL, since working the address out again can give a different answer
# behind NAT; a panel 1.x moved on this host keeps its domain; otherwise this
# host's own address. Sets PANEL_URL, so not to be called inside $().
panel_default_url() {
    local kept host_address old_domain
    kept=$(panel_running_url)
    if [ -z "$kept" ] || is_ip_address "$(url_host "$kept")"; then
        old_domain=$(panel_1x_domain)
        if [ -n "$old_domain" ]; then
            panel_adopt_domain "$old_domain"
            echo_info "The panel keeps the panel 1.x's domain ${old_domain}. To move it, run: $(panel_move_command 'https://<name or address>')"
            return 0
        fi
    fi
    if [ -n "$kept" ]; then
        PANEL_URL=$kept
        echo_info "The panel keeps its address ${kept}. To move it, run: $(panel_move_command 'https://<name or address>')"
        return 0
    fi
    host_address=$(panel_host_address)
    [ -n "$host_address" ] && PANEL_URL="https://${host_address}"
    panel_address_note "$host_address"
}

# This host's addresses: its own (hostname -I) and the one the internet sees.
this_host_addresses() {
    hostname -I 2>/dev/null | tr ' ' '\n'
    public_ipv4 || true
    echo
}

# Warn when --panel-url names a host that does not lead here: the panel only
# finishes its setup and logs in at that URL (APP_URL), so a name that does not
# resolve, or resolves elsewhere, leaves a panel no one can open.
check_panel_url_host() { # <host>
    local host="$1" resolved mine
    [ -n "$host" ] || return 0
    is_ip_address "$host" && return 0
    resolved=$(getent ahosts "$host" 2>/dev/null | awk '{print $1}' | sort -u)
    if [ -z "$resolved" ]; then
        echo_warning "--panel-url ${host} does not resolve. The panel finishes its setup and logs in only at https://${host}: point its DNS at this host before opening it."
        return 0
    fi
    mine=$(this_host_addresses | sort -u)
    if [ -z "$(comm -12 <(printf '%s\n' "$resolved") <(printf '%s\n' "$mine"))" ]; then
        echo_warning "--panel-url ${host} resolves to $(printf '%s' "$resolved" | paste -sd, -), not to this host. The panel finishes its setup and logs in only at https://${host}: point its DNS here before opening it."
    fi
}

# The panel answers on the name --panel-url gave: a domain of the panel project
# for it, added when the project was made before with another one (create makes
# it the main domain), and made its main domain when it had none (one served on
# this host's address), so the name gets its certificate and the engine's names
# lead there. Not for an address: the catch-all serves those.
ensure_panel_url_domain() {
    [ -n "$PANEL_DOMAIN" ] || return 0
    is_ip_address "$PANEL_DOMAIN" && return 0
    if core_artisan domain:show "$PANEL_DOMAIN" >/dev/null 2>&1; then
        return 0
    fi
    local out
    if out=$(core_artisan domain:create "$PANEL_DOMAIN" "--project=${PANEL_PROJECT}" \
        --type=addon --proxy-to=80 --force 2>&1); then
        echo_info "Panel hostname ${PANEL_DOMAIN} -> ${PANEL_PROJECT}:80"
    else
        echo_warning "Could not add the panel hostname ${PANEL_DOMAIN}: $(printf '%s' "$out" | tail -n 1) (try: pae domain:create ${PANEL_DOMAIN} --project=${PANEL_PROJECT} --type=addon --proxy-to=80 --force)"
        return 0
    fi
    panel_has_main_domain && return 0
    if ! out=$(core_artisan project:domain:main "$PANEL_DOMAIN" "--project=${PANEL_PROJECT}" 2>&1); then
        echo_warning "Could not make ${PANEL_DOMAIN} the panel's main domain: $(printf '%s' "$out" | tail -n 1) (try: pae project:domain:main ${PANEL_DOMAIN} --project=${PANEL_PROJECT})"
    fi
}

# The panel's name gets its trusted certificate during the install, not up to five
# minutes later from the scheduler: the panel and the Hub send the owner straight
# to it, and a browser refuses the self-signed certificate a new domain starts on.
# A name whose DNS does not lead here yet stays self-signed and is said so; the
# engine tries again every few minutes. Not for an address.
ensure_panel_url_certificate() {
    [ -n "$PANEL_DOMAIN" ] || return 0
    is_ip_address "$PANEL_DOMAIN" && return 0
    local out line
    out=$(core_artisan ssl:project-cert:auto "--domain=${PANEL_DOMAIN}" 2>&1) || true
    line=$(printf '%s\n' "$out" | grep -v '^[[:space:]]*$' | tail -n 1)
    case "$line" in
    "issued ${PANEL_DOMAIN}")
        echo_info "Panel hostname ${PANEL_DOMAIN} has a trusted certificate" ;;
    "skipped ${PANEL_DOMAIN}: it already has a certificate"*) : ;;
    *"Automatic certificates are off"*)
        echo_info "Panel hostname ${PANEL_DOMAIN} is on a self-signed certificate: automatic certificates are off (request one: pae ssl:project-cert:request ${PANEL_DOMAIN})" ;;
    *)
        echo_warning "Panel hostname ${PANEL_DOMAIN} is on a self-signed certificate for now: ${line#*"${PANEL_DOMAIN}": }. The engine tries again every few minutes (now: pae ssl:project-cert:request ${PANEL_DOMAIN})" ;;
    esac
}

# The host of a URL, without scheme, path or port.
url_host() { # <url>
    local h="${1#*://}"
    h="${h%%/*}"
    printf '%s' "${h%%:*}"
}

# Where the Admin Area answers: its port on the panel's host (1.X's :8443) when
# it is open, else its own hostname when there is one, else /admin/ under the
# panel URL (the panel serves it there on every host).
panel_admin_url() {
    if [ "${PANEL_ADMIN_PORT_OPEN:-0}" = 1 ]; then
        printf 'https://%s:%s/' "$(url_host "$PANEL_URL")" "$PANEL_ADMIN_PORT"
    elif [ -n "$PANEL_ADMIN_HOST" ]; then
        printf 'https://%s/' "$PANEL_ADMIN_HOST"
    else
        printf '%s/admin/' "${PANEL_URL%/}"
    fi
}

# The ports `project:domain:https-ports` reports for a domain ("x answers HTTPS
# on 443, 8443; its main port is 443."), comma-separated, and its main one.
https_ports_list() { sed -n 's/.* answers HTTPS on \([0-9, ]*\);.*/\1/p' | tr -d ' ' | head -n 1; }
https_ports_main() { sed -n 's/.*its main port is \([0-9]*\).*/\1/p' | head -n 1; }

# Set KEY=VALUE in core's .env-core, replacing the line or adding one. Written
# in place: core bind-mounts this file, and a new inode (sed -i) would leave the
# running container reading the old one.
env_core_set() { # <key> <value>
    local file="${ENV_CORE_FILE:-/opt/panelalpha/shared-hosting/.env-core}" tmp
    tmp=$(mktemp)
    if grep -q "^$1=" "$file"; then
        sed "s#^$1=.*#$1=$2#" "$file" >"$tmp"
    else
        cat "$file" >"$tmp"
        [ -z "$(tail -c1 "$tmp")" ] || echo "" >>"$tmp"
        echo "$1=$2" >>"$tmp"
    fi
    cat "$tmp" >"$file"
    rm -f "$tmp"
}

# Core reads .env-core through a single-file bind mount, so a file replaced on
# disk since core started (an editor, sed -i) is not what it sees. Restart core
# when the whole file it reads differs from the one on disk.
core_sees_env_or_restart() {
    local file="${ENV_CORE_FILE:-/opt/panelalpha/shared-hosting/.env-core}" seen
    seen=$(docker compose -f /opt/panelalpha/shared-hosting/docker-compose.yml exec -T core \
        cat /var/www/html/.env 2>/dev/null) && [ "$seen" = "$(cat "$file" 2>/dev/null)" ] && return 0
    echo_info "Restarting core so it reads the updated .env-core"
    # A restart mounts the file again; containers are started only in start_engine_stack.
    docker compose -f /opt/panelalpha/shared-hosting/docker-compose.yml restart core >/dev/null 2>&1 || true
    local i
    for i in $(seq 1 30); do
        core_artisan --version >/dev/null 2>&1 && return 0
        sleep 2
    done
    return 0
}

# A panel domain answering HTTPS on the Admin Area port (as earlier installers set
# it up) shadows this host's own listener there, so take it off.
panel_drop_admin_https_port() {
    local domain shown ports main kept
    domain="${PANEL_DOMAIN:-$(panel_primary_domain)}"
    [ -n "$domain" ] || return 0
    shown=$(core_artisan project:domain:https-ports "$domain" "--project=${PANEL_PROJECT}" 2>/dev/null) || return 0
    ports=$(printf '%s\n' "$shown" | https_ports_list)
    main=$(printf '%s\n' "$shown" | https_ports_main)
    case ",${ports}," in
    *",${PANEL_ADMIN_PORT_DEFAULT},"* | *",${PANEL_ADMIN_PORT:-none},"*) : ;;
    *) return 0 ;;
    esac
    kept=$(printf '%s' "$ports" | tr ',' '\n' | grep -v -x -e "$PANEL_ADMIN_PORT_DEFAULT" -e "${PANEL_ADMIN_PORT:-none}" | paste -sd, -)
    [ -n "$kept" ] || kept=443
    case ",${kept}," in *",${main},"*) : ;; *) main="${kept%%,*}" ;; esac
    core_artisan project:domain:https-ports "$domain" "--project=${PANEL_PROJECT}" \
        "--ports=${kept}" "--main=${main}" >/dev/null 2>&1 || true
}

# The panel answers on this host's own address, as PanelAlpha 1.X did: the
# engine's catch-all on 80/443 (the bare IP and the engine's own names; any other
# name answers 404) proxies to the panel, and
# a paid edition's Admin Area answers on PANEL_ADMIN_PORT (8443) of every name.
# It is the engine's 1.X front (APP_LITE_PROXY_*, core's .env-core) pointed at
# the self-project; the engine opens the Admin Area port in the firewall.
# Idempotent; a failure is reported, not fatal.
ensure_panel_host_routing() {
    PANEL_ADMIN_PORT_OPEN=0
    [ -f "${ENV_CORE_FILE:-/opt/panelalpha/shared-hosting/.env-core}" ] || return 0
    panel_drop_admin_https_port
    env_core_set APP_LITE_PROXY_ENABLED 1
    env_core_set APP_LITE_PROXY_CA_HOST "$PANEL_PROJECT"
    env_core_set APP_LITE_PROXY_CA_PORT 80
    env_core_set APP_LITE_PROXY_AA_HOST "$PANEL_PROJECT"
    env_core_set APP_LITE_PROXY_AA_PORT 80
    env_core_set APP_LITE_CA_PORT ''
    env_core_set APP_LITE_CA_DOMAIN ''
    env_core_set APP_LITE_AA_DOMAIN ''
    env_core_set APP_LITE_AA_PORT "${PANEL_ADMIN_PORT:-}"
    core_sees_env_or_restart
    # Long-running workers would render the webserver from the old settings.
    core_artisan optimize:clear --except=cache >/dev/null 2>&1 || true
    core_artisan queue:restart >/dev/null 2>&1 || true
    if core_artisan system:domain:rebuild >/dev/null 2>&1; then
        [ -n "${PANEL_ADMIN_PORT:-}" ] && PANEL_ADMIN_PORT_OPEN=1
        echo_info "This host's address on 80/443 leads to the panel; open it at ${PANEL_URL}${PANEL_ADMIN_PORT:+, its Admin Area on port ${PANEL_ADMIN_PORT}}"
    else
        echo_warning "Could not point this host's address at the panel (try: pae system:domain:rebuild); it answers at ${PANEL_URL}"
    fi
}

# Where the first admin is made when no one was given: a paid edition's
# Admin Area setup wizard, or Community's first-run setup on the panel itself.
panel_setup_url() {
    if [ -n "${PANEL_SETUP_TOKEN:-}" ]; then
        printf '%s/setup/%s' "${DEPLOY_PROJECT_URL%/}" "$PANEL_SETUP_TOKEN"
    elif [ -n "$DEPLOY_IMAGE" ] && [ "${PANEL_EDITION_PAID:-0}" = 1 ]; then
        panel_admin_url
    else
        printf '%s' "$DEPLOY_PROJECT_URL"
    fi
}

panel_env_value() { # <key>
    local pair
    for pair in "${DEPLOY_ENV_VARS[@]+"${DEPLOY_ENV_VARS[@]}"}"; do
        if [ "${pair%%=*}" = "$1" ]; then
            printf '%s' "${pair#*=}"
            return 0
        fi
    done
    return 0
}

panel_setup_needs_token() {
    [ "${PANEL_DEPLOY_OP:-}" = install ] && [ -n "$DEPLOY_IMAGE" ] && [ -z "${PANEL_HUB_CODE:-}" ] || return 1
    ! panel_has_env PANELALPHA_SETUP_TOKEN_HASH && ! panel_has_env PANELALPHA_USER_PASSWORD &&
        ! panel_has_env PANELALPHA_HUB_CODE
}

# The token that opens the setup wizard of a panel created with no first admin: the caller's, else one made here. A
# redeploy keeps the one the panel was created with; the panel ignores it once its first admin exists.
panel_setup_token() {
    PANEL_SETUP_TOKEN=$(panel_env_value PANELALPHA_SETUP_TOKEN)
    [ -z "${PANEL_SETUP_TOKEN:-}" ] || return 0
    panel_setup_needs_token || return 0
    PANEL_SETUP_TOKEN=$(random_alnum 32)
    PANEL_ENV_ARGS+=("--env-var=PANELALPHA_SETUP_TOKEN=${PANEL_SETUP_TOKEN}")
}

# A re-run with no --panel-url reuses the existing panel project's domain (so its
# APP_URL is kept and, for a community->pro upgrade, the Admin Area host is added)
# instead of demanding the flag again. Best-effort: an unreadable domain leaves
# PANEL_URL empty and the deploy preserves the panel's stored APP_URL.
panel_resolve_existing_url() {
    [ -z "$PANEL_URL" ] || return 0
    panel_project_exists || return 0
    panel_adopt_domain "$(panel_primary_domain)"
}

# Fill PANEL_ENV_ARGS with the project's --env-var arguments: the caller's own,
# then the ones the engine-hosted panel always needs unless the caller set them.
build_panel_env_args() {
    PANEL_ENV_ARGS=()
    local pair
    for pair in "${DEPLOY_ENV_VARS[@]+"${DEPLOY_ENV_VARS[@]}"}"; do
        PANEL_ENV_ARGS+=("--env-var=${pair}")
    done
    # Only when known: an empty APP_URL would clobber the panel's stored one on a
    # re-run whose domain could not be read back.
    if [ -n "$PANEL_URL" ] && ! panel_has_env APP_URL; then
        PANEL_ENV_ARGS+=("--env-var=APP_URL=${PANEL_URL}")
    fi
    panel_has_env PANELALPHA_SELF_PROJECT || PANEL_ENV_ARGS+=("--env-var=PANELALPHA_SELF_PROJECT=true")
    # The licence key (--key): the panel uses it from its first start.
    if [ -n "${PANEL_LICENSE_KEY:-}" ] && ! panel_has_env PANELALPHA_LICENSE_KEY; then
        PANEL_ENV_ARGS+=("--env-var=PANELALPHA_LICENSE_KEY=${PANEL_LICENSE_KEY}")
    fi
    # The panel serves the Admin Area at the root of requests that came in on
    # ADMIN_AREA_PORT (8443 by default); tell it about any other port.
    if [ -n "${PANEL_ADMIN_PORT:-}" ] && [ "$PANEL_ADMIN_PORT" != "${PANEL_ADMIN_PORT_DEFAULT:-8443}" ] &&
        ! panel_has_env ADMIN_AREA_PORT; then
        PANEL_ENV_ARGS+=("--env-var=ADMIN_AREA_PORT=${PANEL_ADMIN_PORT}")
    fi
    # And its Admin Area's own URL, https://<panel host>:<port>: the panel
    # trusts that host:port for the Admin Area's session and writes (Sanctum's
    # stateful domains, its origin check) and links to it. Without it a browser
    # on :8443 gets "session expired" and "Origin mismatch".
    if [ -n "${PANEL_ADMIN_PORT:-}" ] && [ -n "$PANEL_URL" ] && ! panel_has_env ADMIN_AREA_URL; then
        PANEL_ENV_ARGS+=("--env-var=ADMIN_AREA_URL=https://$(url_host "$PANEL_URL"):${PANEL_ADMIN_PORT}")
    fi
    if [ -n "$PANEL_TRUSTED_PROXIES" ] && ! panel_has_env TRUSTED_FRONT_PROXIES; then
        PANEL_ENV_ARGS+=("--env-var=TRUSTED_FRONT_PROXIES=${PANEL_TRUSTED_PROXIES}")
    fi
    # The Hub install code and the account it was made for: claimed once, at the
    # panel's first boot (markers on /app/data keep it to one claim).
    if [ -n "${PANEL_HUB_CODE:-}" ]; then
        PANEL_ENV_ARGS+=("--env-var=PANELALPHA_HUB_CODE=${PANEL_HUB_CODE}" "--env-var=PANELALPHA_USER_EMAIL=${PANEL_HUB_EMAIL}")
    fi
    panel_setup_token
}

# Write the one-service compose that runs the edition image, into an archive the
# core container can read (under /opt/panelalpha on the host).
build_panel_compose_archive() { # <output .tar.gz>
    local dir
    dir=$(mktemp -d)
    cat >"$dir/docker-compose.yml" <<YAML
services:
  panel:
    image: ${DEPLOY_IMAGE}:${DEPLOY_IMAGE_TAG}
    restart: unless-stopped
    expose:
      - "80"
    volumes:
      - paneldata:/app/data
volumes:
  paneldata:
YAML
    tar -czf "$1" -C "$dir" docker-compose.yml
    rm -rf "$dir"
}

# The edition a panel image belongs to (single-server-pro), from its reference;
# empty for an image that is no edition's.
edition_of_image() { # <image reference>
    local ref="${1%%@*}" name owner
    name="${ref##*/}"
    name="${name%%:*}"
    owner="${ref%/*}"
    # Community's release image before it had its edition's name: panels installed from it are Community.
    [ "$name" = panel ] && [ "${owner##*/}" = panelalpha ] && name=single-server-community
    case "$name" in
    single-server-community | single-server-pro | single-server-business | multi-server-business) printf '%s' "$name" ;;
    esac
}

# The image reference the panel's container was created from, read from the
# Docker inside its project; empty when there is none to read.
panel_running_image_ref() {
    docker exec "$PANEL_PROJECT" sh -c \
        'docker ps -a --filter label=com.docker.compose.service=panel --format "{{.Image}}" | head -n 1' \
        2>/dev/null | tr -d '\r' | tail -n 1 || true
}

# The order of the editions, for telling an upgrade from a downgrade.
edition_rank() { # <edition>
    case "$1" in
    single-server-community) echo 0 ;;
    single-server-pro) echo 1 ;;
    single-server-business) echo 2 ;;
    multi-server-business) echo 3 ;;
    esac
}

# An edition entry swaps the panel image in place, so another edition over a running panel changes what the panel
# offers. It goes ahead; the run says which way the panel moves so nobody is surprised. An image of no edition is
# not judged.
announce_edition_change() {
    [ -n "$DEPLOY_IMAGE" ] || return 0
    panel_project_exists || return 0
    local wanted running
    wanted=$(edition_of_image "$DEPLOY_IMAGE")
    [ -n "$wanted" ] || return 0
    running=$(edition_of_image "$(panel_running_image_ref)")
    [ -n "$running" ] && [ "$running" != "$wanted" ] || return 0
    if [ "$(edition_rank "$wanted")" -gt "$(edition_rank "$running")" ]; then
        echo_warning "This host runs PanelAlpha ${running}: the panel will be upgraded to ${wanted}."
    else
        echo_warning "This host runs PanelAlpha ${running}: the panel will be downgraded to ${wanted}."
        if [ "$wanted" = single-server-community ]; then
            echo_warning "${wanted} has no Admin Area: the Admin Area, its plans and limits stop working. Their data stays in the database until a paid edition is installed again."
        fi
    fi
    return 0
}

# An update whose tag the installer picked keeps the release the panel runs when that one is newer: a GHCR
# lookup that failed falls back to this installer's default, which must not take a panel back. It keeps the running
# image as well, and at the same release too when GHCR could not be read: only that copy is on this host. With GHCR
# read, the same release is deployed from the edition's own image, so a panel on ghcr.io/panelalpha/panel moves.
keep_newer_running_panel_release() {
    case "${PANEL_IMAGE_TAG_AUTO:-0}" in 1 | 2) : ;; *) return 0 ;; esac
    panel_project_exists || return 0
    local running tag
    running=$(panel_running_image_ref)
    case "$running" in *@* | '') return 0 ;; esac
    [ "$(edition_of_image "$running")" = "$(edition_of_image "$DEPLOY_IMAGE")" ] || return 0
    tag="${running##*/}"
    case "$tag" in *:*) tag="${tag#*:}" ;; *) return 0 ;; esac
    [[ "$tag" =~ ^v[0-9]+\.[0-9]+\.[0-9]+ ]] || return 0
    case "$(release_order "${BASH_REMATCH[0]}" "$DEPLOY_IMAGE_TAG")" in
    newer) return 0 ;;
    same) [ "$PANEL_IMAGE_TAG_AUTO" = 2 ] || [ "$tag" != "$DEPLOY_IMAGE_TAG" ] || return 0 ;;
    esac
    [ "$running" != "${DEPLOY_IMAGE}:${DEPLOY_IMAGE_TAG}" ] || return 0
    echo "Panel image tag: keeping ${tag}, the release the panel runs (${DEPLOY_IMAGE_TAG} is not newer)"
    DEPLOY_IMAGE="${running%:*}"
    DEPLOY_IMAGE_TAG="$tag"
    DEPLOY_TARGET_LABEL="${DEPLOY_IMAGE}:${DEPLOY_IMAGE_TAG}"
}

# A project of this name already exists on the engine (its account home is here).
panel_project_exists() {
    [ -d "/opt/panelalpha/shared-hosting/users/${PANEL_PROJECT}" ]
}

# --admin-host: serve the Admin Area SPA on that hostname too; route it to the
# same container's port 80. Idempotent: skip when the domain already exists.
ensure_panel_admin_domain() {
    [ -n "$PANEL_ADMIN_HOST" ] || return 0
    if core_artisan domain:show "$PANEL_ADMIN_HOST" >/dev/null 2>&1; then
        return 0
    fi
    if core_artisan domain:create "$PANEL_ADMIN_HOST" "--project=${PANEL_PROJECT}" \
        --type=addon --proxy-to=80 --force >/dev/null 2>&1; then
        echo_info "Admin Area hostname ${PANEL_ADMIN_HOST} -> ${PANEL_PROJECT}:80"
    else
        echo_warning "Could not add Admin Area hostname ${PANEL_ADMIN_HOST} (try: pae domain:create ${PANEL_ADMIN_HOST} --project=${PANEL_PROJECT} --type=addon --proxy-to=80 --force)"
    fi
}

# The image ID the panel's running container was started from, read from the
# Docker inside its project; empty when none runs (or the project has no Docker
# to ask). An ID, not the tag: a moving tag names a different image each build.
panel_running_image_id() {
    docker exec "$PANEL_PROJECT" sh -c \
        'id=$(docker ps -q --filter label=com.docker.compose.service=panel | head -n 1); [ -n "$id" ] && docker inspect --format "{{.Image}}" "$id"' \
        2>/dev/null | tr -d '\r' | tail -n 1 || true
}

# A system project's services get no default 0.75-core CPU cap (ServiceHardener), but a panel deployed by an earlier
# engine still runs under it. Lift it from the running container, up to every CPU its project's Docker has (Docker
# cannot clear a CPU limit in place); only the engine's own default is lifted, never a limit someone set.
uncap_panel_cpu() {
    panel_project_exists || return 0
    local lifted
    lifted=$(docker exec "$PANEL_PROJECT" sh -c '
        cpus=$(docker info --format "{{.NCPU}}" 2>/dev/null) || exit 0
        [ "${cpus:-0}" -gt 0 ] || exit 0
        for id in $(docker ps -q --filter label=com.docker.compose.service=panel); do
            [ "$(docker inspect --format "{{.HostConfig.NanoCpus}}" "$id")" = 750000000 ] || continue
            docker update --cpus "$cpus" "$id" >/dev/null && echo "$cpus"
        done' 2>/dev/null | tr -d '\r' | tail -n 1 || true)
    [ -n "$lifted" ] && echo_info "The panel's 0.75-core CPU cap is lifted; it may use all ${lifted} CPUs"
    return 0
}

# The URL the running panel answers at, its APP_URL, as its container has it; empty with no panel project.
panel_running_url() {
    panel_project_exists || return 0
    docker exec "$PANEL_PROJECT" sh -c '
        id=$(docker ps -q --filter label=com.docker.compose.service=panel | head -n 1)
        [ -n "$id" ] && docker inspect --format "{{range .Config.Env}}{{println .}}{{end}}" "$id"' 2>/dev/null |
        tr -d '\r' | sed -n 's/^APP_URL=//p' | head -n 1 || true
}

# An engine update that deployed no panel still names the panel a browser opens: the API and MCP addresses
# the outro prints are the engine's, not the panel's.
report_running_panel() {
    have_deploy_target && return 0
    local url
    url=$(panel_running_url)
    [ -n "$url" ] || return 0
    echo_info "Panel: ${url} (unchanged)"
    outro_c 247 'Panel: '
    outro_c 15 "$url"
    outro_c 247 ' (unchanged)'
    outro_nl
}

# The panel's container as its project's Docker reports it: "<name> <status>
# <restart count> <health>" (health empty without a healthcheck), or nothing.
panel_container_state() {
    docker exec "$PANEL_PROJECT" sh -c \
        'id=$(docker ps -aq --filter label=com.docker.compose.service=panel | head -n 1); [ -n "$id" ] && docker inspect --format "{{.Name}} {{.State.Status}} {{.RestartCount}} {{if .State.Health}}{{.State.Health.Status}}{{end}}" "$id"' \
        2>/dev/null | tr -d '\r' | sed 's#^/##' | tail -n 1 || true
}

# Nothing when the panel's container runs and stays up (no restart across
# PANEL_SETTLE_SECONDS, healthy if it has a healthcheck) within
# PANEL_HEALTH_SECONDS; otherwise what is wrong, with its last log line. A deploy
# can return while the container restart-loops (a panel that cannot migrate),
# and an install must not then say the panel is there.
panel_health_problem() {
    local waited=0 settle="${PANEL_SETTLE_SECONDS:-10}" limit="${PANEL_HEALTH_SECONDS:-120}" step=5
    local state name status restarts health previous='' stable=0 last
    while :; do
        state=$(panel_container_state)
        read -r name status restarts health <<<"$state"
        if [ "$status" = running ] && { [ -z "$health" ] || [ "$health" = healthy ]; } && [ "$restarts" = "${previous:-$restarts}" ]; then
            stable=$((stable + step))
            [ "$stable" -ge "$settle" ] && return 0
        else
            stable=0
        fi
        previous="$restarts"
        [ "$waited" -ge "$limit" ] && break
        sleep "$step"
        waited=$((waited + step))
    done
    if [ -z "$state" ]; then
        printf '%s' "the panel's container is not there"
        return 0
    fi
    last=$(docker exec "$PANEL_PROJECT" docker logs --tail 20 "$name" 2>&1 | grep -v '^[[:space:]]*$' | tail -n 1 | cut -c1-200 || true)
    if [ "$status" = restarting ] || { [ -n "$restarts" ] && [ "$restarts" -gt 0 ] && [ "$status" != running ]; }; then
        printf '%s' "the panel keeps restarting (${restarts} restarts)"
    elif [ "$status" = running ] && [ -n "$health" ] && [ "$health" != healthy ]; then
        printf '%s' "the panel runs but is ${health}"
    elif [ "$status" = running ]; then
        printf '%s' "the panel restarted ${restarts} times while it was watched"
    else
        printf '%s' "the panel's container is ${status}"
    fi
    [ -n "$last" ] && printf '%s' ": ${last}"
    printf '%s' " (all of it: docker exec ${PANEL_PROJECT} docker logs ${name})"
}

# sha256:<first 12>, for messages.
short_image_id() {
    local id="${1#sha256:}"
    printf 'sha256:%s' "${id:0:12}"
}

# On an update, the edition image's tag is pulled again inside the panel's
# project: its Docker keeps the copy it pulled first, and the deploy pulls only
# an image it is missing, so a moving tag (develop, e2e, latest) would start the
# old build again while the run said it updated the panel.
refresh_panel_image() {
    local err
    err=$(docker exec "$PANEL_PROJECT" docker pull -q "${DEPLOY_IMAGE}:${DEPLOY_IMAGE_TAG}" 2>&1 >/dev/null) && return 0
    echo_warning "Could not pull ${DEPLOY_TARGET_LABEL} again; the deploy starts the copy this host already has: $(printf '%s' "$err" | tail -n 1)"
}

# The image ID the edition's tag names in the panel's own Docker, after refresh_panel_image pulled it; empty when it
# could not be read.
panel_pulled_image_id() {
    docker exec "$PANEL_PROJECT" docker image inspect --format '{{.Id}}' "${DEPLOY_IMAGE}:${DEPLOY_IMAGE_TAG}" \
        2>/dev/null | tr -d '\r' | tail -n 1 || true
}

# The environment the panel's container runs with, one KEY=value per line; empty when it cannot be read.
panel_running_env() {
    docker exec "$PANEL_PROJECT" sh -c \
        'id=$(docker ps -q --filter label=com.docker.compose.service=panel | head -n 1); [ -n "$id" ] && docker inspect --format "{{range .Config.Env}}{{println .}}{{end}}" "$id"' \
        2>/dev/null | tr -d '\r' || true
}

# Every --env-var this run passes already has that value in the running panel, so the deploy would set nothing new.
# Most runs pass some: build_panel_env_args adds PANELALPHA_SELF_PROJECT, TRUSTED_FRONT_PROXIES and APP_URL.
panel_env_args_applied() {
    [ "${#PANEL_ENV_ARGS[@]}" -eq 0 ] && return 0
    local running pair
    running=$(panel_running_env)
    [ -n "$running" ] || return 1
    for pair in "${PANEL_ENV_ARGS[@]}"; do
        grep -qxF -- "${pair#--env-var=}" <<<"$running" || return 1
    done
}

# An update with nothing to deploy: the pull brought the image the panel already runs, created from this same
# reference, it runs and is healthy, and every env the run sets is already in it. The deploy started a second panel
# beside the first and moved traffic to it, only to report "already up to date" a minute and a half later.
# --reinstall deploys anyway.
panel_deploy_unchanged() {
    [ "${REINSTALL:-0}" != 1 ] || return 1
    [ -n "${PANEL_IMAGE_BEFORE:-}" ] || return 1
    [ "$(panel_pulled_image_id)" = "$PANEL_IMAGE_BEFORE" ] || return 1
    [ "$(panel_running_image_ref)" = "${DEPLOY_IMAGE}:${DEPLOY_IMAGE_TAG}" ] || return 1
    local name status restarts health
    read -r name status restarts health <<<"$(panel_container_state)"
    [ "$status" = running ] && { [ -z "$health" ] || [ "$health" = healthy ]; } || return 1
    panel_env_args_applied
}

# Best-effort, once the new panel serves: every update left the image it replaced in the panel's Docker, about
# 643 MB each time. Only that image's tags of the edition's own repository go, then the image by its ID; without
# --force, so an image something still uses stays.
prune_replaced_panel_image() {
    [ -n "${PANEL_IMAGE_BEFORE:-}" ] && [ -n "${PANEL_IMAGE_AFTER:-}" ] && [ "$PANEL_IMAGE_BEFORE" != "$PANEL_IMAGE_AFTER" ] || return 0
    local tag
    while IFS= read -r tag; do
        case "$tag" in
        "${DEPLOY_IMAGE}:${DEPLOY_IMAGE_TAG}") ;;
        "${DEPLOY_IMAGE}:"*) docker exec "$PANEL_PROJECT" docker image rm "$tag" >/dev/null 2>&1 || true ;;
        esac
    done < <(docker exec "$PANEL_PROJECT" docker image inspect --format '{{range .RepoTags}}{{println .}}{{end}}' "$PANEL_IMAGE_BEFORE" 2>/dev/null | tr -d '\r' || true)
    if docker exec "$PANEL_PROJECT" docker image rm "$PANEL_IMAGE_BEFORE" >/dev/null 2>&1; then
        echo_info "Removed the panel image it replaced ($(short_image_id "$PANEL_IMAGE_BEFORE"))"
    fi
}

# The update's outcome in one line: the image it now runs, and whether that changed.
panel_update_summary() {
    if [ -z "$PANEL_IMAGE_AFTER" ]; then
        printf '%s' "Redeployed ${DEPLOY_TARGET_LABEL} in ${DEPLOY_PROJECT_NAME}; could not read which image it runs"
    elif [ "$PANEL_IMAGE_BEFORE" = "$PANEL_IMAGE_AFTER" ]; then
        printf '%s' "${DEPLOY_PROJECT_NAME} is already up to date: ${DEPLOY_TARGET_LABEL} is still $(short_image_id "$PANEL_IMAGE_AFTER")"
    elif [ -z "$PANEL_IMAGE_BEFORE" ]; then
        printf '%s' "Updated ${DEPLOY_PROJECT_NAME} to ${DEPLOY_TARGET_LABEL} ($(short_image_id "$PANEL_IMAGE_AFTER"))"
    else
        printf '%s' "Updated ${DEPLOY_PROJECT_NAME}: ${DEPLOY_TARGET_LABEL} $(short_image_id "$PANEL_IMAGE_BEFORE") → $(short_image_id "$PANEL_IMAGE_AFTER")"
    fi
}

# Create the panel self-project if it is not here yet, then deploy (or redeploy)
# the edition image into it. Idempotent: a second run updates the one panel.
deploy_panel_image() {
    check_panel_url_host "$PANEL_DOMAIN"
    # No --panel-url: the address the panel has, or on a first install this
    # host's own, as in 1.X. The project then has no domain of its own.
    [ -n "$PANEL_URL" ] || panel_default_url
    # A host whose address could not be read reuses the existing project's domain.
    panel_resolve_existing_url

    local archive="/opt/panelalpha/tmp/panel-${PANEL_PROJECT}.tar.gz"
    mkdir -p /opt/panelalpha/tmp
    build_panel_compose_archive "$archive"

    local creating=0 pair
    if panel_project_exists; then
        PANEL_DEPLOY_OP=update
        wake_panel_project
        PANEL_IMAGE_BEFORE=$(panel_running_image_id)
        PANEL_FROM_IMAGE=$(panel_running_image_ref)
        refresh_panel_image
        panel_withdraw_generated_domain
    else
        creating=1
        PANEL_DEPLOY_OP=install
        # The empty self-project shell. --domain only when the panel URL settled
        # one; with none the panel has no domain and answers on this host's
        # address. No env here: the image (and so its env) lands in the
        # deploy-archive step, not this empty dind template.
        local create_args=(project:create --no-interaction --template=dind --full-privileges
            "--project=${PANEL_PROJECT}" --quiet-deploy --json)
        local no_domain=0
        if [ -n "$PANEL_DOMAIN" ]; then
            create_args+=("--domain=${PANEL_DOMAIN}")
        elif core_create_takes_no_domain; then
            create_args+=(--no-domain)
            no_domain=1
        else
            # An older core allocates a name: this host's own, never a bought panelalpha.online one.
            core_create_takes_tunnel && create_args+=(--tunnel=none)
        fi
        [ -n "$INSTALL_EMAIL" ] && create_args+=("--email=${INSTALL_EMAIL}")
        local create_out
        if ! create_out=$(core_artisan "${create_args[@]}" 2>&1); then
            DEPLOY_FAILED=1
            DEPLOY_ERROR="could not create the panel self-project ${PANEL_PROJECT}: $(printf '%s\n' "$create_out" | grep -v '^[[:space:]]*$' | tail -n 1)"
            echo_warning "Could not create the panel self-project ${PANEL_PROJECT}: ${DEPLOY_ERROR#*: } (try: pae project:create --template=dind --full-privileges --project=${PANEL_PROJECT}${PANEL_DOMAIN:+ --domain=${PANEL_DOMAIN}})"
            rm -f "$archive"
            return 0
        fi
        # No address could be read: the engine's own, or with an older core the
        # domain it just allocated.
        if [ -z "$PANEL_URL" ] && [ "$no_domain" = 1 ]; then
            local engine_ipv4
            engine_ipv4=$(core_artisan settings:get default_ipv4 2>/dev/null | tr -d '\r' | tail -n 1)
            is_ip_address "$engine_ipv4" && PANEL_URL="https://${engine_ipv4}"
        elif [ -z "$PANEL_URL" ]; then
            local create_json
            create_json=$(printf '%s\n' "$create_out" | grep -E '^\{"data":' | tail -n1 || true)
            panel_adopt_domain "$(json_field domain "$create_json")"
        fi
    fi

    # Built here, once the domain (and so APP_URL) is settled for both paths.
    build_panel_env_args

    if [ "$creating" != 1 ] && panel_deploy_unchanged; then
        rm -f "$archive"
        DEPLOY_PROJECT_NAME="$PANEL_PROJECT"
        DEPLOY_PROJECT_URL="$PANEL_URL"
        DEPLOY_UPDATED=1
        PANEL_HUB_CODE=''
        PANEL_IMAGE_AFTER="$PANEL_IMAGE_BEFORE"
    else
        local deploy_args=(project:deploy-archive "--project=${PANEL_PROJECT}" "--file=${archive}"
            --recipe=compose --mode=replace)
        for pair in "${PANEL_ENV_ARGS[@]+"${PANEL_ENV_ARGS[@]}"}"; do
            deploy_args+=("$pair")
        done

        # Shown as it runs and kept, for the warnings the deploy finished with.
        local deploy_log ec=0
        deploy_log=$(mktemp)
        core_artisan "${deploy_args[@]}" 2>&1 | tee "$deploy_log"
        ec=${PIPESTATUS[0]}
        DEPLOY_WARNING=$(deploy_warning_of "$(cat "$deploy_log")")
        rm -f "$deploy_log"
        if [ "$ec" -ne 0 ]; then
            DEPLOY_FAILED=1
            DEPLOY_ERROR="deploy of ${DEPLOY_TARGET_LABEL} into ${PANEL_PROJECT} failed"
            echo_warning "Could not deploy ${DEPLOY_TARGET_LABEL} into ${PANEL_PROJECT}"
            rm -f "$archive"
            # a retry would take the hidden empty self-project for a panel that ran once
            if [ "$creating" = 1 ]; then
                core_artisan project:delete "$PANEL_PROJECT" --force >/dev/null 2>&1 ||
                    echo_warning "Could not remove the empty self-project ${PANEL_PROJECT}; 'pae project:delete ${PANEL_PROJECT} --force' removes it"
            fi
            return 0
        fi
        rm -f "$archive"

        DEPLOY_PROJECT_NAME="$PANEL_PROJECT"
        DEPLOY_PROJECT_URL="$PANEL_URL"
        local problem
        problem=$(panel_health_problem)
        if [ -n "$problem" ]; then
            DEPLOY_FAILED=1
            DEPLOY_UNHEALTHY=1
            DEPLOY_ERROR="${DEPLOY_TARGET_LABEL} was deployed into ${PANEL_PROJECT}, but ${problem}"
            echo_warning "$DEPLOY_ERROR"
        fi
        if [ "$creating" != 1 ]; then
            # An update: the admin and the Hub pairing were settled on the first boot.
            DEPLOY_UPDATED=1
            PANEL_HUB_CODE=''
            PANEL_IMAGE_AFTER=$(panel_running_image_id)
            [ -n "$problem" ] || prune_replaced_panel_image
        fi
    fi

    ensure_panel_url_domain
    ensure_panel_admin_domain
    ensure_panel_host_routing
    keep_panel_1x_certificate
    ensure_panel_url_certificate
}

# What the deploy log's finish line says after "Deploy finished with warnings: ",
# the last one; empty for a deploy that finished cleanly.
deploy_warning_of() { # <deploy output>
    printf '%s\n' "$1" | sed -n 's/.*Deploy finished with warnings: *//p' | tail -n 1
}

# An earlier run stopped mid-redeploy can leave sysbox and the panel's account container stopped. The deploy starts
# neither, so each plain re-run failed on the next one in turn. Started before the deploy: start, not restart, so
# whatever still runs keeps its containers. A failed --import-1x that put the panel 1.x back (restore-panel-1x.sh)
# removed the container instead: it is brought up again from the project's compose file, as
# `pae project:dind:recover --recreate` does, without the redeploy from source that command adds; the deploy follows.
wake_panel_project() {
    if systemctl cat sysbox.service >/dev/null 2>&1 &&
        { ! systemctl is-active --quiet sysbox-mgr || ! systemctl is-active --quiet sysbox-fs; }; then
        echo_info "Sysbox is not running; starting it before ${PANEL_PROJECT} is deployed"
        systemctl start sysbox 2>/dev/null ||
            echo_warning "Could not start sysbox; the deploy will fail until it runs (systemctl status sysbox-mgr sysbox-fs)"
    fi
    local running compose_file="${PANELALPHA_DIR:-/opt/panelalpha}/shared-hosting/users/${PANEL_PROJECT}/docker-compose.yml"
    running=$(docker inspect -f '{{.State.Running}}' "$PANEL_PROJECT" 2>/dev/null) || running=missing
    if [ "$running" = false ]; then
        echo_info "The container of ${PANEL_PROJECT} is stopped; starting it before the deploy"
        docker start "$PANEL_PROJECT" >/dev/null 2>&1 ||
            echo_warning "Could not start the container of ${PANEL_PROJECT}; the deploy will fail until it runs (docker start ${PANEL_PROJECT})"
    elif [ "$running" = missing ] && [ -f "$compose_file" ]; then
        echo_info "The container of ${PANEL_PROJECT} is gone; bringing it up from its compose file before the deploy"
        if ! (cd "${compose_file%/*}" && docker compose up -d) >/dev/null 2>&1; then
            echo_warning "Could not bring the container of ${PANEL_PROJECT} back; the deploy will fail until it runs (pae project:dind:recover --project=${PANEL_PROJECT} --recreate)"
            return 0
        fi
        local _
        for _ in $(seq 1 30); do
            docker exec "$PANEL_PROJECT" docker info >/dev/null 2>&1 && return 0
            sleep 2
        done
        echo_warning "The container of ${PANEL_PROJECT} is back, but its Docker did not answer within a minute; the deploy may fail on it"
    fi
}

# The repository the one-liner asked for, deployed into a project of its own; the API generates the account name,
# domain and template. A failed deploy is reported, not fatal: the engine itself is up and usable.
deploy_repository() {
    local args=(project:create "--repo=${DEPLOY_REPO}" --json)
    if [ -n "$DEPLOY_BRANCH" ]; then
        args+=("--branch=${DEPLOY_BRANCH}")
    fi
    if [ -n "$DEPLOY_GIT_TOKEN" ]; then
        args+=("--git-token=${DEPLOY_GIT_TOKEN}")
    fi
    if [ -n "$INSTALL_EMAIL" ]; then
        args+=("--email=${INSTALL_EMAIL}")
    fi
    if [ "${DEPLOY_FULL_PRIVILEGES:-0}" = 1 ]; then
        args+=(--full-privileges)
        # The panel: run again, the install updates the one it made rather than adding a second. A deploy-only run
        # talks to the core already running, which may be older than this script and not know the option.
        if core_create_updates_existing; then
            args+=(--update-existing)
        fi
    fi
    local pair
    for pair in "${DEPLOY_ENV_VARS[@]+"${DEPLOY_ENV_VARS[@]}"}"; do
        args+=("--env-var=${pair}")
    done
    # No password: the panel makes no admin of its own.
    if [ -n "${PANEL_HUB_CODE:-}" ]; then
        args+=("--env-var=PANELALPHA_HUB_CODE=${PANEL_HUB_CODE}" "--env-var=PANELALPHA_USER_EMAIL=${PANEL_HUB_EMAIL}")
    fi

    # --json: JSON on stdout; the live deploy log, then any failure reason, on
    # stderr. stderr is streamed to the caller's stdout (TUI tails it) via fd 3.
    # A pipeline rather than >(tee …): bash waits for tee, so the reason -- the
    # last line written -- is in $err_file before it is read.
    local out_file err_file result ec=0
    out_file=$(mktemp)
    err_file=$(mktemp)

    exec 3>&1
    {
        docker compose -f /opt/panelalpha/shared-hosting/docker-compose.yml exec -T core \
            php artisan "${args[@]}" 2>&1 >"$out_file" | tee "$err_file" >&3
        ec=${PIPESTATUS[0]}
    } || true
    exec 3>&-

    result=$(
        cat "$out_file" 2>/dev/null
        printf '\n'
        cat "$err_file" 2>/dev/null
    )
    rm -f "$out_file" "$err_file"

    if [ "$ec" -ne 0 ]; then
        DEPLOY_FAILED=1
        DEPLOY_ERROR=$(deploy_error_reason "$result")
        echo_warning "Could not deploy ${DEPLOY_REPO_LABEL}:"
        if [ -n "$DEPLOY_ERROR" ]; then
            echo_warning "  ${DEPLOY_ERROR}"
        else
            printf '%s\n' "$result" >&2
        fi
        return 0
    fi

    # The JSON line out of whatever else the deploy wrote to the terminal.
    local json domain
    json=$(printf '%s\n' "$result" | grep -E '^\{"data":' | tail -n1 || true)
    DEPLOY_PROJECT_NAME=$(json_field username "$json")
    domain=$(json_field domain "$json")
    if [ -z "$DEPLOY_PROJECT_NAME" ] || [ -z "$domain" ]; then
        DEPLOY_FAILED=1
        DEPLOY_ERROR=$(deploy_error_reason "$result")
        [ -n "$DEPLOY_ERROR" ] || DEPLOY_ERROR='project:create returned no project JSON'
        echo_warning "Deployed ${DEPLOY_REPO_LABEL}, but could not read the project it was deployed into:"
        echo_warning "  ${DEPLOY_ERROR}"
        return 0
    fi
    DEPLOY_PROJECT_URL="https://${domain}"
    DEPLOY_WARNING=$(deploy_warning_of "$result")
    if printf '%s' "$json" | grep -q '"updated":true'; then
        # Its admin, environment and Hub pairing stay: what this run gave a new one was not applied.
        DEPLOY_UPDATED=1
        PANEL_HUB_CODE=''
        return 0
    fi
    apply_deploy_site_password
}

# Alphanumeric only — safe to copy/paste from a terminal without escaping.
generate_deploy_site_password() {
    printf '%s' "$(random_alnum 16)"
}

# Default after --repo: generate + project:set-password. --no-password skips;
# --password uses the given value. Failure warns; the project stays deployed.
apply_deploy_site_password() {
    DEPLOY_PASSWORD_SET=0
    [ "$DEPLOY_NO_PASSWORD" = 1 ] && return 0
    [ -n "$DEPLOY_PROJECT_NAME" ] || return 0

    local password="$DEPLOY_SITE_PASSWORD"
    if [ -z "$password" ]; then
        password=$(generate_deploy_site_password)
    fi
    if [ -z "$password" ]; then
        echo_warning "Could not generate a site password for ${DEPLOY_PROJECT_NAME}"
        return 0
    fi

    if docker compose -f /opt/panelalpha/shared-hosting/docker-compose.yml exec -T core \
        php artisan project:set-password \
        "--project=${DEPLOY_PROJECT_NAME}" \
        "--password=${password}" \
        --force >/dev/null 2>&1; then
        DEPLOY_SITE_PASSWORD="$password"
        DEPLOY_PASSWORD_SET=1
        echo_info "Site password set for ${DEPLOY_PROJECT_NAME}"
    else
        echo_warning "Could not set site password for ${DEPLOY_PROJECT_NAME} (try: pae project:set-password --project ${DEPLOY_PROJECT_NAME})"
        DEPLOY_SITE_PASSWORD=''
    fi
}

# The command an operator retries a failed deploy with.
deploy_retry_command() {
    if [ -n "$DEPLOY_IMAGE" ]; then
        # The whole install one-liner, re-run: it finds the engine and only
        # (re)deploys the panel self-project.
        local cmd="installer.sh"
        [ -n "$DEPLOY_EDITION" ] && cmd="${cmd} --edition ${DEPLOY_EDITION}"
        cmd="${cmd} --image ${DEPLOY_IMAGE} --image-tag ${DEPLOY_IMAGE_TAG}"
        [ -n "$PANEL_URL" ] && cmd="${cmd} --panel-url ${PANEL_URL}"
        # The key is not printed; without it the panel starts unlicensed.
        [ -n "${PANEL_LICENSE_KEY:-}" ] && cmd="${cmd} --key <your licence key>"
        printf '%s' "$cmd"
        return 0
    fi
    local cmd="pae project:create --repo ${DEPLOY_REPO_LABEL}"
    [ "${DEPLOY_FULL_PRIVILEGES:-0}" = 1 ] && cmd="${cmd} --full-privileges"
    printf '%s' "$cmd"
}

# True when the caller gave the panel a first admin to create at first boot: a
# first-admin password (PANELALPHA_USER_PASSWORD) or a Hub code to claim.
panel_has_first_admin() {
    [ -n "${PANEL_HUB_CODE:-}" ] && return 0
    panel_has_env PANELALPHA_USER_PASSWORD
}

# A panel this run deployed whose first admin is made in its own setup wizard, so
# the outro points the operator at the panel URL to make it. The --repo full-
# privileges panel always does. The engine-hosted image makes its admin from
# env/Hub at first boot when the caller gave one; with neither, its setup wizard
# makes it. An update or a failed deploy waits on nothing.
panel_awaits_setup() {
    # A panel 1.x import brings its admins: there is no setup wizard to point at.
    [ -z "${IMPORT_1X:-}" ] || return 1
    [ "${DEPLOY_UPDATED:-0}" != 1 ] && [ "${DEPLOY_FAILED:-0}" != 1 ] || return 1
    if [ -n "$DEPLOY_IMAGE" ]; then
        ! panel_has_first_admin
        return
    fi
    [ "${DEPLOY_FULL_PRIVILEGES:-0}" = 1 ]
}

# Where a secret is shown: stdout when no wrapper keeps it, the wrapper's ready screen
# under --background, the terminal of a foreground run, and nowhere without one.
secret_screen() {
    if [ -z "${RUN_DIR:-}" ] || [ ! -d "$RUN_DIR" ]; then
        if [ "${FIRST_BOOT:-0}" = 1 ]; then echo none; else echo stdout; fi
    elif [ "${INSTALLER_BACKGROUND:-0}" = 1 ]; then
        echo outro
    elif { : >>"$OPERATOR_TTY"; } 2>/dev/null; then
        echo tty
    else
        echo none
    fi
}

# A line holding a secret; the wrapper's log gets the note instead.
say_secret() { # say_secret <line> <note>
    case "${SECRET_SCREEN:-stdout}" in
    stdout) echo_info "$1" ;;
    tty)
        SCREEN_LINES+=("$1")
        echo_info "$2"
        ;;
    *) echo_info "$2" ;;
    esac
}

show_screen_lines() {
    [ "${SECRET_SCREEN:-stdout}" = tty ] || return 0
    printf '%s\n' ${SCREEN_LINES[@]+"${SCREEN_LINES[@]}"} >>"$OPERATOR_TTY" 2>/dev/null || true
    SCREEN_LINES=()
}

# Closes every descriptor above 2 this (sub)shell holds. A job left running after the installer
# exits must not hold what it inherited: fd 200 is the wrapper's lock (held on, it would refuse
# the next install), and fds 62/63 are the pipes of the wrapper's `> >(tee …)`, so
# `curl … | sh | tee log` would not end until the job does.
close_inherited_fds() {
    local fd
    for fd in /proc/$BASHPID/fd/*; do
        fd=${fd##*/}
        case "$fd" in '' | *[!0-9]* | 0 | 1 | 2) continue ;; esac
        eval "exec ${fd}>&-" 2>/dev/null || true
    done
}

# The wrapper paints its ready screen once it records the exit code, and never reads it again.
forget_screen_once_shown() { # <screen file>
    (
        close_inherited_fds
        exec setsid sh -c 'i=0; while [ ! -e "$1/exit_code" ] && [ "$i" -lt 600 ]; do sleep 1; i=$((i + 1)); done; sleep "$3"; rm -f "$2"' \
            forget-screen "$RUN_DIR" "$1" "$SCREEN_KEEP_SECONDS" </dev/null >/dev/null 2>&1
    ) &
}

# Removes the Claude Code token and the site password from earlier runs' logs.
forget_secrets_of_earlier_runs() {
    local run f
    rm -f "$SCREEN_DIR"/outro.* 2>/dev/null || true
    for run in "$LOG_DIR"/engine-installs/*/ "$LOG_DIR"/engine-updates/*/; do
        run=${run%/}
        [ -d "$run" ] && [ ! -L "$run" ] || continue
        if [ -n "${RUN_DIR:-}" ] && [ "$run" -ef "$RUN_DIR" ]; then
            continue
        fi
        rm -f "$run/outro" "$run/outro.tmp" 2>/dev/null || true
        for f in stdout stdout.clean stderr stderr.clean; do
            [ -f "$run/$f" ] && [ ! -L "$run/$f" ] || continue
            sed -i -E 's/[0-9]+\|[A-Za-z0-9]{40,}/<removed>/g; s/(Password: )[^[:cntrl:]]+/\1<removed>/g' "$run/$f" 2>/dev/null || true
        done
    done
    return 0
}

panel_1x_had_licence() {
    [ -n "${IMPORT_1X_RESULT:-}" ] &&
        grep -qE '"name": *"licensekey", *"value": *"[^"]' "$MIGRATION_DIR/panel-1x/tables/system_settings.jsonl" 2>/dev/null
}

# The licence line for a paid edition installed with no --key: such a panel runs
# as Community, its Admin Area closed, until it has a licence, and nothing else
# in the install says so. An update says nothing: the panel may have been given
# its licence in the Admin Area since, which the installer cannot see.
panel_licence_note() {
    [ -n "$DEPLOY_IMAGE" ] && [ "${PANEL_EDITION_PAID:-0}" = 1 ] || return 0
    [ "${DEPLOY_UPDATED:-0}" != 1 ] && [ "${DEPLOY_FAILED:-0}" != 1 ] || return 0
    [ -z "${PANEL_LICENSE_KEY:-}" ] && ! panel_has_env PANELALPHA_LICENSE_KEY || return 0
    if panel_1x_had_licence; then
        printf "The panel 1.x's licence moves to this panel at its next licence check, within the hour; until then it runs as Community and reaches no other server. If it does not, see the Admin Area (%s, Licence)." "$(panel_admin_url)"
        return 0
    fi
    if [ "${PANEL_NO_ADMIN:-0}" != 1 ]; then
        printf 'This edition needs a licence: until it has one it runs as Community. Enter the licence key in the Admin Area (%s, Licence), or install with --key KEY.' "$(panel_admin_url)"
    else
        printf 'This edition needs a licence: until it has one it runs as Community. Install with --key KEY.'
    fi
}

# Where the repository or the edition image ended up — stdout for logs, and the
# same lines in the TUI's ready screen. The outro writers live inside
# finish_installation, so this is called from there and nowhere else.
report_deployed_project() {
    have_deploy_target || return 0

    if [ "$DEPLOY_FAILED" = 1 ] && [ "${DEPLOY_UNHEALTHY:-0}" = 1 ]; then
        # Deployed, so "was not deployed" would be wrong; it is not running.
        echo_warning "$DEPLOY_ERROR"
        echo_warning "Its logs: pae project:deploy:log ${DEPLOY_PROJECT_NAME}. Try again with: $(deploy_retry_command)"
        outro_say 221 "${DEPLOY_REPO_LABEL} is deployed, but not running:"
        outro_say 196 "  ${DEPLOY_ERROR#*, but }"
        outro_c 247 'Its logs: '
        outro_c 15 "pae project:deploy:log ${DEPLOY_PROJECT_NAME}"
        outro_nl
        outro_c 247 'Try again: '
        outro_c 15 "$(deploy_retry_command)"
        outro_nl
        outro_nl
        return 0
    fi

    if [ "$DEPLOY_FAILED" = 1 ]; then
        echo_warning "${DEPLOY_REPO_LABEL} was not deployed."
        if [ -n "$DEPLOY_ERROR" ]; then
            echo_warning "  ${DEPLOY_ERROR}"
            outro_say 221 "${DEPLOY_REPO_LABEL} was not deployed:"
            outro_say 196 "  ${DEPLOY_ERROR}"
        else
            echo_warning "Try again with:"
            echo_warning "  $(deploy_retry_command)"
            outro_say 221 "${DEPLOY_REPO_LABEL} was not deployed. Try again with:"
            outro_c 15 "  $(deploy_retry_command)"
            outro_nl
        fi
        echo_warning "Try again with: $(deploy_retry_command)"
        outro_nl
        outro_c 247 'Try again: '
        outro_c 15 "$(deploy_retry_command)"
        outro_nl
        outro_nl
        return 0
    fi

    if [ "${DEPLOY_UPDATED:-0}" = 1 ] && [ -n "$DEPLOY_IMAGE" ]; then
        echo_info "$(panel_update_summary); its admin and settings unchanged"
    elif [ "${DEPLOY_UPDATED:-0}" = 1 ]; then
        echo_info "${DEPLOY_REPO_LABEL} was already deployed as ${DEPLOY_PROJECT_NAME}: updated it, its admin and settings unchanged"
    fi
    if [ -n "${DEPLOY_WARNING:-}" ]; then
        echo_warning "${DEPLOY_REPO_LABEL} was deployed with warnings: ${DEPLOY_WARNING}"
        outro_say 221 "Deployed with warnings: ${DEPLOY_WARNING}"
    fi
    echo_info "${DEPLOY_REPO_LABEL} available at: ${DEPLOY_PROJECT_URL}"
    echo_info "Project: ${DEPLOY_PROJECT_NAME}    logs: pae project:deploy:log ${DEPLOY_PROJECT_NAME}"
    if [ "$DEPLOY_PASSWORD_SET" = 1 ] && [ -n "$DEPLOY_SITE_PASSWORD" ]; then
        say_secret "Password: ${DEPLOY_SITE_PASSWORD}" \
            "Password: shown once on screen, not kept in this log (a new one: pae project:set-password --project ${DEPLOY_PROJECT_NAME})"
    fi
    if [ -n "${IMPORT_1X_RESULT:-}" ]; then
        echo_info "The panel 1.x: ${IMPORT_1X_RESULT}"
        while IFS= read -r note; do
            [ -z "$note" ] || echo_warning "$note"
        done <<<"${IMPORT_1X_NOTES:-}"
    fi
    if [ -n "${PANEL_HUB_CODE:-}" ]; then
        echo_info "The panel connects to PanelAlpha Hub on its first start; watch the Hub page you copied the command from."
    fi
    if [ -n "$DEPLOY_IMAGE" ] && [ "${PANEL_EDITION_PAID:-0}" = 1 ] && [ "${PANEL_NO_ADMIN:-0}" != 1 ]; then
        echo_info "Admin Area: $(panel_admin_url)"
    fi
    if [ -z "${PANEL_HUB_CODE:-}" ] && panel_awaits_setup; then
        report_setup_url
    fi
    local licence_note
    licence_note=$(panel_licence_note)
    [ -z "$licence_note" ] || echo_warning "$licence_note"
    echo_info ""
    if [ "${DEPLOY_UPDATED:-0}" = 1 ] && [ -n "$DEPLOY_IMAGE" ]; then
        outro_say 247 "$(panel_update_summary); its admin and settings are unchanged."
    elif [ "${DEPLOY_UPDATED:-0}" = 1 ]; then
        outro_say 247 "Updated ${DEPLOY_PROJECT_NAME}, which already ran it; its admin and settings are unchanged."
    fi
    outro_c 15 "${DEPLOY_REPO_LABEL}"
    outro_c 247 ' available at: '
    outro_c 39 "${DEPLOY_PROJECT_URL}"
    outro_nl
    if [ "$DEPLOY_PASSWORD_SET" = 1 ] && [ -n "$DEPLOY_SITE_PASSWORD" ]; then
        outro_c 247 'Password: '
        outro_c 15 "${DEPLOY_SITE_PASSWORD}"
        outro_nl
    fi
    if [ -n "${IMPORT_1X_RESULT:-}" ]; then
        outro_say 247 "The panel 1.x: ${IMPORT_1X_RESULT}"
        while IFS= read -r note; do
            [ -z "$note" ] || outro_say 221 "$note"
        done <<<"${IMPORT_1X_NOTES:-}"
    fi
    if [ -n "${PANEL_HUB_CODE:-}" ]; then
        outro_c 247 'Connects to PanelAlpha Hub on its first start; watch the Hub page.'
        outro_nl
    fi
    if [ -n "$DEPLOY_IMAGE" ] && [ "${PANEL_EDITION_PAID:-0}" = 1 ] && [ "${PANEL_NO_ADMIN:-0}" != 1 ]; then
        outro_c 247 'Admin Area: '
        outro_c 39 "$(panel_admin_url)"
        outro_nl
    fi
    if [ -z "${PANEL_HUB_CODE:-}" ] && panel_awaits_setup; then
        outro_c 247 'Create your admin account in the setup wizard: '
        outro_c 39 "$(panel_setup_url)"
        outro_nl
    fi
    [ -z "$licence_note" ] || outro_say 221 "$licence_note"
    outro_nl
}

report_setup_url() {
    local line
    line="Open $(panel_setup_url) to create your admin account in the panel's setup wizard."
    if [ -z "${PANEL_SETUP_TOKEN:-}" ]; then
        echo_info "$line"
    elif [ "${FIRST_BOOT:-0}" = 1 ]; then
        echo_info "The link to the panel's setup wizard is in ${SETUP_FILE}"
    else
        say_secret "$line" \
            "Setup link: shown once on screen, not kept in this log (a new one: php artisan panel:setup-url in the panel's container)"
    fi
}

# Connect the engine to PanelAlpha Connect with --hub-code. Like a failed
# deploy, a failed connect is reported, not fatal: the engine is up, and the
# operator can run the same command again with a new code.
connect_hub() {
    [ -n "$HUB_CODE" ] || return 0

    local out ec=0
    out=$(docker compose -f /opt/panelalpha/shared-hosting/docker-compose.yml exec -T \
        ${PANELALPHA_HUB:+-e} ${PANELALPHA_HUB:+"PANELALPHA_HUB=${PANELALPHA_HUB}"} core \
        php artisan hub:connect "$HUB_CODE" 2>&1) || ec=$?
    out=$(printf '%s\n' "$out" | tr -d '\r')
    printf '%s\n' "$out"

    if [ "$ec" -ne 0 ]; then
        HUB_FAILED=1
        HUB_ERROR=$(printf '%s\n' "$out" | sed 's/^[[:space:]]*//; s/[[:space:]]*$//' | grep -v '^$' | tail -n1 || true)
        echo_warning "Could not connect to PanelAlpha Connect."
        return 0
    fi
    HUB_ACCOUNT=$(printf '%s\n' "$out" | sed -n 's/^Connected to \(.*\)\.$/\1/p' | tail -n1)
}

# The connect result for stdout and the TUI ready screen; called from
# finish_installation, where the outro writers live.
report_hub_connection() {
    [ -n "$HUB_CODE" ] || return 0

    if [ "$HUB_FAILED" = 1 ]; then
        echo_warning "Not connected to PanelAlpha Connect${HUB_ERROR:+: ${HUB_ERROR}}"
        echo_warning "Get a new code from Connect engine in PanelAlpha Connect and run: pae hub:connect CODE"
        outro_say 221 'Not connected to PanelAlpha Connect:'
        [ -z "$HUB_ERROR" ] || outro_say 196 "  ${HUB_ERROR}"
        outro_c 247 'Get a new code from Connect engine and run: '
        outro_c 15 'pae hub:connect CODE'
        outro_nl
        outro_nl
        return 0
    fi

    echo_info "Connected to PanelAlpha Connect: ${HUB_ACCOUNT:-connected}"
    echo_info "Not your account? Disconnect with: pae hub:disconnect"
    echo_info ""
    outro_c 247 'Connected to PanelAlpha Connect: '
    outro_c 15 "${HUB_ACCOUNT:-connected}"
    outro_nl
    outro_c 247 'Not your account? Disconnect with: '
    outro_c 15 'pae hub:disconnect'
    outro_nl
    outro_nl
}

# Strip a leading v so 2.0.1 and v2.0.1 compare equal.
normalize_version() {
    printf '%s' "$1" | sed -E 's/^[vV]//'
}

# older, same or newer: a target release against the running one.
release_order() { # <running> <target>
    if [ "$1" = "$2" ]; then
        echo same
    elif [ "$(printf '%s\n%s\n' "$1" "$2" | sort -V | head -n1)" = "$2" ]; then
        echo older
    else
        echo newer
    fi
}

# Stops an update before anything changed. A deliberate stop, so monitoring hears nothing.
stop_update() { # <exit code> <result> <reason>
    record_run result "$2"
    record_run reason "$3"
    if [ "$1" = 0 ]; then
        record_run outro "$3"
        echo_info "$3"
    else
        echo -e ">>> ${red_color}$3${default_color}"
    fi
    finish_shell_run_record "$1"
    clean_installer
    trap - EXIT
    exit "$1"
}

# Once the clone is in and before the live tree is touched: a newer release, or a newer commit of the running one,
# is installed; an older release only when allowed, and the very same commit only when asked for again.
check_update_target() {
    local running target running_commit target_commit unfinished
    running=$(normalize_version "$(detect_installed_engine_version)")
    target=$(normalize_version "$(version_from_system_php "$(cat "$INSTALL_DIR/src/core/config/system.php" 2>/dev/null)")")
    running_commit=$(detect_installed_engine_commit)
    target_commit=$(printf '%.8s' "$(tr -d '\r\n' <"$INSTALL_DIR/src/version" 2>/dev/null)")
    record_run from_version "$running"
    record_run to_version "$target"
    record_run from_commit "$running_commit"
    record_run to_commit "$target_commit"
    [ "$ENGINE_OP" = update ] || return 0
    [ -n "$target" ] || [ "$ALLOW_DOWNGRADE" = 1 ] ||
        stop_update 101 refused "Could not read the release version of ${PANELALPHA_ENGINE_VERSION}. Nothing was changed. Pass --allow-downgrade to install it anyway."
    if [ -z "$running" ]; then
        echo_warning "Could not read the running engine's version; installing ${target:-the target} without comparing"
        return 0
    fi
    case "$(release_order "$running" "${target:-0}")" in
    older)
        [ "$ALLOW_DOWNGRADE" = 1 ] ||
            stop_update 101 refused "Refusing to install ${target} (${PANELALPHA_ENGINE_VERSION}) over the running ${running}: it is an older release. Nothing was changed. Pass --allow-downgrade to install it anyway."
        ;;
    same)
        if [ "${TARGET_BEHIND_RUNNING:-0}" = 1 ] && [ "$ALLOW_DOWNGRADE" != 1 ]; then
            stop_update 101 refused "Refusing to install ${target_commit} (${PANELALPHA_ENGINE_VERSION}) over the running ${running_commit}: it is an older commit of ${running}. Nothing was changed. Pass --allow-downgrade to install it anyway."
        elif [ -z "$running_commit" ] || [ "$running_commit" != "$target_commit" ]; then
            UPDATE_NOTE="Updating within ${running}: ${running_commit:-unknown} → ${target_commit:-unknown} (${PANELALPHA_ENGINE_VERSION})"
            echo_info "$UPDATE_NOTE"
        elif [ "$REINSTALL" != 1 ] && [ "$UPDATE_ENGINE" != 1 ] && unfinished=$(engine_install_unfinished) && [ -n "$unfinished" ]; then
            # The same commit, but an earlier run stopped before the end: run it again.
            RESUMED_INSTALL=$unfinished
            echo_warning "The engine's install did not finish (${unfinished}); installing it again"
        elif [ "$REINSTALL" != 1 ] && [ "$UPDATE_ENGINE" != 1 ]; then
            stop_update 0 up_to_date "Already up to date: ${running} (${running_commit}) is running and ${PANELALPHA_ENGINE_VERSION} is the same commit. Nothing was changed. Pass --reinstall to install it again."
        else
            UPDATE_NOTE="Already on ${running} (${running_commit}), the commit ${PANELALPHA_ENGINE_VERSION} names: installing it again"
            echo_info "$UPDATE_NOTE"
        fi
        ;;
    esac
}

# Label like "2.0.1 (b9f8c105)" for update messages.
engine_identity_label() { # product_version short_sha
    local ver="${1:-}" sha="${2:-}"
    [ -n "$ver" ] || ver=unknown
    [ -n "$sha" ] || sha=unknown
    printf '%s (%s)' "$ver" "$sha"
}

# Exit 0 when installed tip is unknown or differs from target (ver or sha).
# A target release older than the running one is not an update: the update
# itself refuses it (check_update_target), so it is never offered either.
engine_update_available() { # installed_ver installed_sha target_ver target_sha
    local iv="$1" is="$2" tv="$3" ts="$4"
    if [ -n "$iv" ] && [ -n "$tv" ] && [ "$(release_order "$iv" "$tv")" = older ]; then
        return 1
    fi
    if [ -z "$is" ]; then
        return 0
    fi
    if [ -n "$iv" ] && [ -n "$tv" ] && [ "$iv" != "$tv" ]; then
        return 0
    fi
    if [ -n "$ts" ] && [ "$is" != "$ts" ]; then
        return 0
    fi
    return 1
}

# Product version from a system.php blob (or empty).
version_from_system_php() {
    printf '%s' "$1" | sed -nE "s/.*'version'[[:space:]]*=>[[:space:]]*'([^']+)'.*/\1/p" | head -n1
}

# Fill PEEK_TARGET_VERSION + PEEK_TARGET_COMMIT for ENGINE_REPO @ PANELALPHA_ENGINE_VERSION.
# Must not be called inside $() — the commit is a side effect for labels.
PEEK_TARGET_VERSION=''
PEEK_TARGET_COMMIT=''
peek_target_engine_identity() {
    local tmp php
    PEEK_TARGET_VERSION=''
    PEEK_TARGET_COMMIT=''
    [ -n "$ENGINE_REPO" ] && [ -n "$PANELALPHA_ENGINE_VERSION" ] || return 0
    command -v git >/dev/null 2>&1 || return 0

    tmp=$(mktemp -d)
    export GIT_TERMINAL_PROMPT=0
    # No checkout: the version is read out of the commit itself (a sparse checkout of one file is refused: cone
    # mode takes directories).
    if ! git clone --depth 1 --filter=blob:none --no-checkout --branch "$PANELALPHA_ENGINE_VERSION" \
        "$ENGINE_REPO" "$tmp/repo" >/dev/null 2>&1; then
        rm -rf "$tmp"
        return 0
    fi

    PEEK_TARGET_COMMIT=$(git -C "$tmp/repo" rev-parse --short=8 HEAD 2>/dev/null | tr -d '\r\n' || true)
    php=$(git -C "$tmp/repo" show HEAD:core/config/system.php 2>/dev/null || true)
    if [ -n "$php" ]; then
        PEEK_TARGET_VERSION=$(version_from_system_php "$php")
    fi
    rm -rf "$tmp"
}

# Compatibility wrapper for tests that only need the product version string.
peek_target_engine_version() {
    peek_target_engine_identity
    printf '%s' "$PEEK_TARGET_VERSION"
}

peek_target_label() {
    engine_identity_label \
        "$(normalize_version "${PEEK_TARGET_VERSION:-}")" \
        "${PEEK_TARGET_COMMIT:-}"
}

# When --repo hits a host that already has an engine: update+deploy, or deploy only.
# Interactive choice lives in the TUI wrapper (logo screen); this only honors
# --update-engine / --deploy-only, equal identity, or a no-TTY default.
decide_repo_deploy_mode() {
    DEPLOY_ONLY=0
    [ "${FIRST_BOOT:-0}" != 1 ] || return 0
    have_deploy_target || return 0
    [ -f "${PANELALPHA_DIR}/shared-hosting/docker-compose.yml" ] || return 0

    # Choice already made in --configure (same --run-dir).
    if [ -n "${RUN_DIR:-}" ] && [ -f "$RUN_DIR/repo_deploy_only" ]; then
        DEPLOY_ONLY=$(tr -d '\r\n' <"$RUN_DIR/repo_deploy_only" || true)
        if [ -f "$RUN_DIR/repo_engine_op" ]; then
            ENGINE_OP=$(tr -d '\r\n' <"$RUN_DIR/repo_engine_op" || true)
        fi
        [ "$DEPLOY_ONLY" = 1 ] || DEPLOY_ONLY=0
        # The choice was made before the target was read: a run asked to update still needs an update to make, and at
        # the running commit it is a deploy only (--reinstall installs the engine anyway).
        [ "$DEPLOY_ONLY" = 0 ] && [ "${ENGINE_OP:-}" = update ] && [ "${REINSTALL:-0}" != 1 ] || return 0
        # The choice carries the request the flag would.
        UPDATE_ENGINE=1
    fi

    resolve_engine_version

    local unfinished
    unfinished=$(engine_install_unfinished)
    if [ -n "$unfinished" ] && [ "${FORCE_DEPLOY_ONLY:-0}" != 1 ]; then
        # An install stopped after the engine came up: deploying alone would
        # fail on it (no tables, no pae), so the install runs again first.
        ENGINE_OP=update
        DEPLOY_ONLY=0
        REINSTALL=1
        RESUMED_INSTALL=$unfinished
        echo_warning "The engine's install did not finish (${unfinished}); installing it again before deploying ${DEPLOY_REPO_LABEL}"
        _persist_repo_deploy_choice
        return 0
    fi
    [ -z "$unfinished" ] ||
        echo_warning "The engine's install did not finish (${unfinished}); --deploy-only deploys anyway. Run the installer without --deploy-only to finish it."

    # --deploy-only said not to read the target at all, unless the update was asked for as well.
    if [ "${FORCE_DEPLOY_ONLY:-0}" = 1 ] && [ "${UPDATE_ENGINE:-0}" != 1 ]; then
        DEPLOY_ONLY=1
        echo_info "Deploying ${DEPLOY_REPO_LABEL} only (--deploy-only)"
        _persist_repo_deploy_choice
        return 0
    fi

    local installed installed_sha target target_sha from_label to_label
    installed=$(normalize_version "$(detect_installed_engine_version)")
    installed_sha=$(detect_installed_engine_commit)
    peek_target_engine_identity
    target=$(normalize_version "$PEEK_TARGET_VERSION")
    target_sha="${PEEK_TARGET_COMMIT:-}"
    from_label=$(engine_identity_label "$installed" "$installed_sha")
    to_label=$(engine_identity_label "$target" "$target_sha")

    if [ "${UPDATE_ENGINE:-0}" = 1 ]; then
        # --update-engine asks for the update, so at the running commit it is a deploy like any other (--reinstall
        # installs the engine anyway).
        if [ "${REINSTALL:-0}" != 1 ] && ! engine_update_available "$installed" "$installed_sha" "$target" "$target_sha"; then
            DEPLOY_ONLY=1
            echo_info "Engine is already at ${from_label}; deploying ${DEPLOY_REPO_LABEL} only. Pass --reinstall to install the engine again."
            _persist_repo_deploy_choice
            return 0
        fi
        ENGINE_OP=update
        DEPLOY_ONLY=0
        echo_info "Updating engine and deploying ${DEPLOY_REPO_LABEL}"
        _persist_repo_deploy_choice
        return 0
    fi

    if ! engine_update_available "$installed" "$installed_sha" "$target" "$target_sha"; then
        DEPLOY_ONLY=1
        if [ -n "$installed" ] && [ -n "$target" ] && [ "$(release_order "$installed" "$target")" = older ]; then
            # A development build ahead of the newest release (2.5.1 running, 2.5.0 released).
            echo_info "Engine ${from_label} is newer than the release ${to_label}; deploying ${DEPLOY_REPO_LABEL} only"
        else
            echo_info "Engine is already at ${from_label}; deploying ${DEPLOY_REPO_LABEL} only"
        fi
        _persist_repo_deploy_choice
        return 0
    fi

    # No interactive prompt here — the wrapper paints the logo screen. Without
    # a prior flag, deploy the app only and tell the operator how to update.
    DEPLOY_ONLY=1
    echo_warning "Engine update available (${from_label} → ${to_label}); deploying ${DEPLOY_REPO_LABEL} only. Re-run with --update-engine to update the engine too."
    _persist_repo_deploy_choice
}

# --update-engine asks for the update, not for the whole pipeline: an engine already at the target commit says so and
# stops before apt, the images, sysbox, the certificate, migrations and the stack restart. --reinstall runs
# all of it again, an install an earlier run left unfinished is finished, and any other thing the run was asked to do
# (a deploy, a Hub connection, an account or network setting) needs the full run too.
stop_if_update_is_pointless() {
    [ "${ENGINE_OP:-}" = update ] || return 0
    [ "${UPDATE_ENGINE:-0}" = 1 ] || return 0
    [ "${REINSTALL:-0}" != 1 ] || return 0
    have_deploy_target && return 0
    [ -z "${HUB_CODE:-}" ] || return 0
    # Asked on the command line, not the load-time defaults (DOCKER_NETWORK_MTU is 1500 on every run).
    [ "${ASKED_DIND_RUNTIME:-0}" != 1 ] || return 0
    [ "${ASKED_NETWORK_MTU:-0}" != 1 ] || return 0

    local installed installed_sha target target_sha unfinished
    installed=$(normalize_version "$(detect_installed_engine_version)")
    installed_sha=$(detect_installed_engine_commit)
    [ -n "$installed" ] && [ -n "$installed_sha" ] || return 0
    # A stack that does not answer, or an install that stopped early, is what an update repairs: run it.
    core_artisan migrate:status --no-ansi >/dev/null 2>&1 || return 0
    unfinished=$(engine_install_unfinished)
    [ -z "$unfinished" ] || return 0
    # The target's identity, read the same way decide_repo_deploy_mode reads it. Unreadable here (no git, an
    # unreachable repo): check_update_target decides from the download instead.
    peek_target_engine_identity
    target=$(normalize_version "$PEEK_TARGET_VERSION")
    target_sha="${PEEK_TARGET_COMMIT:-}"
    [ -n "$target_sha" ] || return 0
    engine_update_available "$installed" "$installed_sha" "$target" "$target_sha" && return 0

    update_progress 100 "Engine already at ${installed_sha}"
    stop_update 0 up_to_date "Engine is already at $(engine_identity_label "$installed" "$installed_sha"): ${PANELALPHA_ENGINE_VERSION} is the same commit. Nothing was changed. Pass --reinstall to install it again."
}

# Why an engine whose stack is here did not finish installing: migrations to
# run, pae never installed, or the run stopped before the engine was ever
# started. Empty when it finished, or when a started core does not answer, so
# nothing is decided on a guess.
engine_install_unfinished() {
    local status why=()
    # restore-panel-1x.sh took the engine down and removed its accounts' containers to put the panel 1.x back on
    # ports 80 and 443. Nothing else shows it: the stack had started before, so it is installed again, as an install
    # that stopped early is.
    if [ -e "$(engine_stopped_for_panel_1x)" ]; then
        printf '%s' 'it was stopped to put the panel 1.x back'
        return 0
    fi
    if status=$(core_artisan migrate:status --no-ansi 2>&1); then
        printf '%s\n' "$status" | grep -q 'Pending' && why+=("database migrations pending")
        # left only by a run that died in maintenance; this run holds the lock
        engine_updating_flag_left && why+=("an update stopped part way: the API answers 503")
    elif printf '%s\n' "$status" | grep -qi 'migration table not found\|no such table\|table .* doesn.t exist'; then
        why+=("database not migrated")
    elif engine_never_started; then
        why+=("engine never started")
    else
        return 0
    fi
    [ -x "${PAE_ARTISAN_PATH:-/usr/local/bin/pae-artisan}" ] || why+=("pae not installed")
    [ "${#why[@]}" -gt 0 ] || return 0
    local IFS=','
    printf '%s' "${why[*]}" | sed 's/,/, /g'
}

# Left by restore-panel-1x.sh when it stops this engine; removed once the engine is installed again.
engine_stopped_for_panel_1x() {
    printf '%s' "${PANELALPHA_DIR:-/opt/panelalpha}/engine-stopped-for-panel-1x"
}

# True only when it is certain the engine's stack was never brought up: docker answers, there is no core container,
# and docker-compose.yml-webserver or pae is missing (pae is installed only once the stack has come up).
# Looked up by compose labels: before the engine step `docker compose ps` cannot load the project.
engine_never_started() {
    local shared="${PANELALPHA_DIR:-/opt/panelalpha}/shared-hosting" ids
    [ -f "$shared/docker-compose.yml" ] || return 1
    ids=$(docker ps -aq --filter "label=com.docker.compose.project=shared-hosting" \
        --filter "label=com.docker.compose.service=core" 2>/dev/null) || return 1
    [ -z "$ids" ] || return 1
    [ ! -e "$shared/docker-compose.yml-webserver" ] || [ ! -x "${PAE_ARTISAN_PATH:-/usr/local/bin/pae-artisan}" ]
}

_persist_repo_deploy_choice() {
    [ -n "${RUN_DIR:-}" ] && [ -d "$RUN_DIR" ] || return 0
    printf '%s\n' "$DEPLOY_ONLY" >"$RUN_DIR/repo_deploy_only"
    printf '%s\n' "$ENGINE_OP" >"$RUN_DIR/repo_engine_op"
}

# The end of a run that installed or updated the engine. The engine is in place, so the exit trap does what it does
# for a finished install and rolls nothing back; a deploy the run was asked for and could not make still ends it with
# exit code 1, as --deploy-only does, for a caller that reads only the exit code. The outro says what to run next.
# So does a --hub-code connect that failed, as --deploy-only and --hub-code alone do.
exit_with_deploy_status() {
    local code=$((${DEPLOY_FAILED:-0} | ${HUB_FAILED:-0}))
    die 0
    trap - EXIT
    say_what_is_not_working
    exit "$code"
}

# The last line of a run that ends with exit code 1 because what it was asked to deploy or connect is not working:
# the lines finish_installation printed above it end with the API, docs and token lines, so a log read from the end
# names the problem and the exit code. Says nothing for a run that worked.
say_what_is_not_working() {
    if [ "${DEPLOY_FAILED:-0}" = 1 ] && [ "${DEPLOY_UNHEALTHY:-0}" = 1 ]; then
        echo -e ">>> ${red_color}${DEPLOY_REPO_LABEL} is deployed, but not running${DEPLOY_ERROR:+: ${DEPLOY_ERROR#*, but }} (exit code 1)${default_color}"
    elif [ "${DEPLOY_FAILED:-0}" = 1 ]; then
        echo -e ">>> ${red_color}${DEPLOY_REPO_LABEL} was not deployed${DEPLOY_ERROR:+: ${DEPLOY_ERROR}} (exit code 1)${default_color}"
    elif [ "${HUB_FAILED:-0}" = 1 ]; then
        echo -e ">>> ${red_color}Not connected to PanelAlpha Connect${HUB_ERROR:+: ${HUB_ERROR}} (exit code 1)${default_color}"
    fi
    return 0
}

report_deferred_services() {
    [ -n "${DEFERRED_SERVICES[*]:-}" ] || return 0
    echo_info "Starting in the background: ${DEFERRED_SERVICES[*]} (log: /opt/panelalpha/log/optional-services/latest)"
}

# How long the run took, and where the start of each step is kept.
report_run_time() {
    local dir=${RUN_DIR:-${SHELL_RUN_DIR:-}}
    [ -n "$dir" ] && [ -f "$dir/steps" ] || return 0
    echo_info "Took $((SECONDS / 60))m $((SECONDS % 60))s; when each step started: ${dir}/steps"
}

# Settled once the lock is held: an image build needs a host with no engine, a first boot a prepared one, and
# --if-missing leaves an installed engine alone.
enter_image_mode() {
    local installed=0
    [ ! -f "$PANELALPHA_DIR/shared-hosting/docker-compose.yml" ] || installed=1
    if [ "${SEAL_IMAGE:-0}" = 1 ] && [ "${PREPARE_IMAGE:-0}" != 1 ]; then
        seal_prepared_image
        trap - EXIT
        exit 0
    fi
    if [ "${FIRST_BOOT:-0}" = 1 ]; then
        enter_first_boot "$installed"
    elif [ "${PREPARE_IMAGE:-0}" = 1 ]; then
        [ "$installed" = 0 ] ||
            echo_error "--prepare-image needs a host with no engine, and this one has ${PANELALPHA_DIR}/shared-hosting"
        ENGINE_OP=install
    elif prepared_image_waiting; then
        echo_error "This host is a prepared image waiting for its first boot: run installer.sh --first-boot (panelalpha-first-boot.service does)"
    elif [ "${IF_MISSING:-0}" = 1 ] && [ "$installed" = 1 ]; then
        echo_info "PanelAlpha engine is already installed; nothing to do (--if-missing)"
        trap - EXIT
        exit 0
    fi
}

enter_first_boot() { # <engine installed: 0|1>
    if ! prepared_image_waiting; then
        [ "$1" = 1 ] || echo_error "--first-boot runs on a host made with --prepare-image, and ${PREPARED_IMAGE_DIR} holds none"
        echo_info "This host's first boot already ran; nothing to do"
        trap - EXIT
        exit 0
    fi
    ENGINE_OP=install
    export PANELALPHA_APT_UPDATED=1
}

finish_image_preparation() {
    update_progress 95 "Stopping the engine for the image"
    publish_prepared_panel_image
    echo_info "Stopping the engine: a clone starts its own on its first boot"
    docker compose -f "$PANELALPHA_DIR/shared-hosting/docker-compose.yml" down --remove-orphans ||
        echo_error "Could not stop the engine's containers"
    write_prepared_image_marker
    bash "$PANELALPHA_DIR/shared-hosting/scripts/image-first-boot.sh" --install-units ||
        echo_error "Could not install the first-boot units"
    update_progress 100 "Image prepared"
    die 0
    trap - EXIT
    if [ "${SEAL_IMAGE:-0}" = 1 ]; then
        seal_prepared_image
    else
        echo_info "Prepared. As the last step before the snapshot: bash ${PANELALPHA_DIR}/shared-hosting/scripts/installer.sh --seal"
    fi
    exit 0
}

# The cache registry is the first place an account looks for an image, so the first boot's panel deploy downloads nothing.
# Under its full name, where an account looks first for any image it seeds: the first boot deploys the panel offline.
publish_prepared_panel_image() {
    [ -n "$DEPLOY_IMAGE" ] || return 0
    local ref="${DEPLOY_IMAGE}:${DEPLOY_IMAGE_TAG}"
    local cached="127.0.0.1:5000/${ref}"
    echo_info "Putting ${ref} in the cache registry for the first boot's panel deploy"
    docker pull -q "$ref" >/dev/null && docker tag "$ref" "$cached" && docker push -q "$cached" >/dev/null ||
        echo_error "Could not put ${ref} in the cache registry"
    docker rmi "$cached" "$ref" >/dev/null 2>&1 || true
}

write_prepared_image_marker() {
    mkdir -p "$PREPARED_IMAGE_DIR"
    cat >"$(prepared_image_file)" <<EOF
ENGINE_COMMIT=$(tr -d '\r\n' <"$PANELALPHA_DIR/shared-hosting/version" 2>/dev/null)
EDITION=${DEPLOY_EDITION}
IMAGE=${DEPLOY_IMAGE}
IMAGE_TAG=${DEPLOY_IMAGE_TAG}
PHP_WEBSERVER=${PHP_WEBSERVER}
DIND_RUNTIME=${DIND_RUNTIME}
MTU=${DOCKER_NETWORK_MTU}
INSTALL_SYSBOX=${INSTALL_SYSBOX}
HARDEN=${HARDEN}
UPDATE_ON_FIRST_BOOT=${UPDATE_ON_FIRST_BOOT}
PREPARED_AT=$(date -u +%Y-%m-%dT%H:%M:%SZ)
EOF
}

seal_prepared_image() {
    prepared_image_waiting || echo_error "--seal seals a host made with --prepare-image, and ${PREPARED_IMAGE_DIR} holds none"
    echo_info "Sealing the image: removing everything unique to this host"
    bash "$PANELALPHA_DIR/shared-hosting/scripts/seal-image.sh" || echo_error "Could not seal the image"
}

# The engine is this host's now: the image's copy of the release is not needed again.
finish_first_boot() {
    [ "${FIRST_BOOT:-0}" = 1 ] || return 0
    write_setup_file
    write_first_boot_result
    update_recipes_in_background
    rm -f "$(prepared_image_file)"
    rm -rf "$PREPARED_IMAGE_DIR/engine-src"
}

firewall_open_ports() {
    ufw status 2>/dev/null | awk '$2 == "ALLOW" && $1 !~ /\(v6\)/ { print $1 }' | sort -u | paste -sd ' ' -
}

# What a provider's PANELALPHA_NOTIFY_URL gets: the same links as the setup file, for a machine.
first_boot_result_json() {
    local status=ready panel_url='' setup_url=''
    if [ -n "$DEPLOY_IMAGE" ] && [ "${DEPLOY_FAILED:-0}" = 1 ]; then
        status=panel_failed
    elif [ -n "$DEPLOY_IMAGE" ]; then
        panel_url=${DEPLOY_PROJECT_URL:-}
        [ -z "${PANEL_SETUP_TOKEN:-}" ] || setup_url=$(panel_setup_url)
    fi
    jq -n --arg status "$status" --arg ip "${PUBLIC_HOST:-}" --arg engine_url "${CORE_URL:-}" \
        --arg api_url "${API_URL:-}" --arg panel_url "$panel_url" --arg setup_url "$setup_url" \
        --arg error "${DEPLOY_ERROR:-}" --arg version "$(detect_installed_engine_version)" \
        '{status: $status, ip: $ip, engine_url: $engine_url, api_url: $api_url, panel_url: $panel_url,
          setup_url: $setup_url, engine_version: $version} + (if $error != "" then {error: $error} else {} end)'
}

write_first_boot_result() {
    local file="${PANELALPHA_STATE_DIR:-/var/lib/panelalpha}/first-boot.json"
    mkdir -p "$(dirname "$file")"
    (
        umask 077
        first_boot_result_json >"$file"
    ) || echo_warning "Could not write ${file}"
}

write_setup_file() {
    mkdir -p "$(dirname "$SETUP_FILE")"
    (
        umask 077
        setup_file_lines >"$SETUP_FILE"
    )
    chmod 600 "$SETUP_FILE"
}

setup_file_lines() {
    echo "PanelAlpha on this server"
    echo
    if [ -n "$DEPLOY_IMAGE" ] && [ "${DEPLOY_FAILED:-0}" = 1 ]; then
        echo "The panel was not deployed: ${DEPLOY_ERROR:-see /var/log/panelalpha/first-boot.log}"
        echo "Try again:     $(deploy_retry_command)"
    elif [ -n "$DEPLOY_IMAGE" ]; then
        echo "Panel:         ${DEPLOY_PROJECT_URL}"
        if [ -n "${PANEL_SETUP_TOKEN:-}" ]; then
            echo "Finish setup:  $(panel_setup_url)"
        elif [ "${PANEL_DEPLOY_OP:-}" = update ]; then
            echo "Finish setup:  a new link, if no admin exists yet: php artisan panel:setup-url in the panel's container"
        fi
    fi
    echo "Engine API:    ${API_URL}"
    echo "Open ports:    $(firewall_open_ports)"
    if [ -n "${PANEL_SETUP_TOKEN:-}" ]; then
        echo
        echo "The setup link works once: creating the first admin account closes it."
    fi
}

finish_installation() {
    # Stdout: verbose for --no-tui / logs / legacy sed fallback.
    # $RUN_DIR/outro: mockup-shaped ANSI body for the TUI ready screen only
    # (wrapper already draws logo, success line, and 100% bar). It links to a
    # tmpfs file under SCREEN_DIR, removed once shown: it holds the secrets.
    # repo_deploy_failed: wrapper drops "and deployed" from the success banner
    # when the engine is up but project:create failed (exit stays 0 on install).
    if [ -n "${RUN_DIR:-}" ] && [ -d "$RUN_DIR" ]; then
        printf '%s\n' "${DEPLOY_FAILED:-0}" >"$RUN_DIR/repo_deploy_failed"
        if [ -n "$HUB_CODE" ]; then
            printf '%s\n' "$HUB_FAILED" >"$RUN_DIR/hub_failed"
        fi
    fi
    SECRET_SCREEN=$(secret_screen)
    SCREEN_LINES=()
    local outro_tmp=""
    if [ -n "$RUN_DIR" ] && [ -d "$RUN_DIR" ] && mkdir -p -m 0700 "$SCREEN_DIR" 2>/dev/null; then
        outro_tmp=$(mktemp "$SCREEN_DIR/outro.XXXXXX" 2>/dev/null) || outro_tmp=""
    fi

    outro_c() { # outro_c <256-color> <text>  — no newline
        [ -n "$outro_tmp" ] || return 0
        printf '\033[38;5;%sm%s\033[0m' "$1" "$2" >>"$outro_tmp"
    }
    outro_nl() {
        [ -n "$outro_tmp" ] || return 0
        printf '\n' >>"$outro_tmp"
    }
    outro_say() { # outro_say <color> <text>
        outro_c "$1" "$2"
        outro_nl
    }
    finish_commit() {
        if [ -n "$outro_tmp" ] && [ -f "$outro_tmp" ]; then
            ln -sfn "$outro_tmp" "$RUN_DIR/outro"
            forget_screen_once_shown "$outro_tmp"
        fi
        show_screen_lines
    }

    echo_info ""
    # Nothing was installed on this run, so the project and the connection are
    # the whole report.
    if [ "$DEPLOY_ONLY" = 1 ] || [ "$HUB_ONLY" = 1 ]; then
        report_deployed_project
        report_hub_connection
        finish_commit
        return
    fi

    if [ "${DEPLOY_FAILED:-0}" = 1 ] && [ -n "$DEPLOY_IMAGE" ]; then
        # An edition install is about its panel: the engine under it is not the news.
        if [ "$ENGINE_OP" = update ]; then
            echo_warning "PanelAlpha engine has been updated, but the panel is not running; see below."
        else
            echo_warning "PanelAlpha engine has been installed, but the panel is not running; see below."
        fi
    elif [ "${DEPLOY_FAILED:-0}" = 1 ] || [ -n "${DEPLOY_WARNING:-}" ]; then
        # The engine is fine; what the run deployed is not, or not quite.
        if [ "$ENGINE_OP" = update ]; then
            echo_warning "PanelAlpha engine has been updated; ${DEPLOY_REPO_LABEL} needs a look, see below."
        else
            echo_warning "PanelAlpha engine has been installed; ${DEPLOY_REPO_LABEL} needs a look, see below."
        fi
    elif [ "$ENGINE_OP" = update ]; then
        echo_info "PanelAlpha engine has been successfully updated!"
    else
        echo_info "PanelAlpha engine has been successfully installed!"
    fi
    if [ -n "${RESUMED_INSTALL:-}" ]; then
        echo_info "This run finished the install an earlier run left unfinished (${RESUMED_INSTALL})."
        outro_say 247 "This run finished the install an earlier run left unfinished (${RESUMED_INSTALL})."
    fi
    echo_info ""

    report_deployed_project
    report_hub_connection
    report_running_panel

    if [ "$ENGINE_OP" = update ]; then
        echo_info "Engine: $(engine_identity_label "$(normalize_version "$(detect_installed_engine_version)")" "$(detect_installed_engine_commit)")"
    fi
    echo_info "API URL: ${API_URL}    new token: pae api:token:create default"
    echo_info "MCP URL: ${MCP_URL}    new token: pae mcp:token:create default"
    if [ -n "$ENGINE_CERT_IP" ]; then
        echo_info "TLS: Let's Encrypt for ${ENGINE_CERT_IP}, renewed automatically"
        echo_info "     For a name of your own: pae ssl:engine-cert:request --domain panel.example.com"
    elif [ -n "$ENGINE_CERT_DOMAIN" ]; then
        echo_info "TLS: Let's Encrypt for ${ENGINE_CERT_DOMAIN}, renewed automatically"
        echo_info "     To use your own domain: pae settings:set cert_domain panel.example.com && pae ssl:engine-cert:request"
    else
        echo_info "TLS: Self-signed (crt/server.cert)"
        echo_info "     To request a Let's Encrypt one later: pae ssl:engine-cert:request [--domain panel.example.com]"
    fi
    echo_info "Docs: https://www.panelalpha.com/documentation"
    report_deferred_services
    report_run_time
    echo_info ""

    if [ "$ENGINE_OP" = update ]; then
        # Non-empty file so the wrapper skips the legacy sed fallback; chrome only.
        outro_nl
        finish_commit
        return
    fi

    echo_info "AI agents connect: pae connect"
    echo_info ""

    # The panel's install (--full-privileges): the panel is what its owner uses, so no Claude
    # Code token is minted and no command to paste ends the install.
    if [ "${DEPLOY_FULL_PRIVILEGES:-0}" = 1 ]; then
        outro_nl
        finish_commit
        return
    fi

    # A token minted here would be seen by nobody.
    if [ "$SECRET_SCREEN" = none ]; then
        echo_info "For the Claude Code command, run this on the server: pae mcp:connect:claude"
        echo_info ""
        outro_nl
        finish_commit
        return
    fi

    # One MCP token for Claude Code, minted now so the last lines are commands to paste.
    # Keep each command on its own line: `&&` fails in Windows PowerShell 5.1, and
    # joining with a space would turn two commands into one broken argv.
    local connect
    connect=$(docker compose -f /opt/panelalpha/shared-hosting/docker-compose.yml exec -T core \
        php artisan mcp:connect:claude --bare 2>/dev/null \
        | tr -d '\r' | sed 's/[[:space:]]*$//; /^$/d') || connect=''

    if [ -z "$connect" ]; then
        echo_info "Could not create the Claude Code token. Run this on the server to try again:"
        echo_info "  pae mcp:connect:claude"
        echo_info ""
        outro_say 247 'Could not create the Claude Code token. Run this on the server to try again:'
        outro_say 255 '  pae mcp:connect:claude'
        outro_nl
        finish_commit
        return
    fi

    echo_info "Connect Claude Code — paste this into a terminal on your own computer (contains a token, keep it private):"
    if [ -z "$ENGINE_CERT_IP$ENGINE_CERT_DOMAIN" ]; then
        echo_info "Self-signed certificate: copy crt/server.cert to your computer and start Claude Code"
        echo_info "with NODE_EXTRA_CA_CERTS=/path/to/server.cert, or it will not connect."
    fi
    if [ "$SECRET_SCREEN" = stdout ]; then
        printf '%s\n' "$connect"
    else
        if [ "$SECRET_SCREEN" = tty ]; then
            SCREEN_LINES+=('Claude Code command (contains a token, keep it private):' "$connect")
        fi
        echo_info "  shown once on screen, not kept in this log (a new token: pae mcp:connect:claude)"
    fi
    echo_info ""

    # Mockup Screen 3 body (INSTALLER-SPEC / installer-ui.sh).
    outro_say 255 'Run this in your Claude Code:'
    outro_nl
    outro_c 215 "$connect"
    outro_nl
    outro_nl
    outro_c 221 '! this command contains a token, keep it private. A new one: '
    outro_c 15 'pae connect claude'
    outro_nl
    outro_c 221 '  revoke the old one: '
    outro_c 15 'pae mcp:token:revoke <id>'
    outro_nl
    outro_c 250 'Want to connect different AI agent? Type: '
    outro_c 15 'pae connect'
    outro_nl
    outro_nl
    finish_commit
}

if [ -n "$RUN_DIR" ] && [ -d "$RUN_DIR" ]; then
    touch "$RUN_DIR/step" "$RUN_DIR/progress"
fi

# TUI preflight before the update-vs-deploy prompt: probe --repo, and disk space
# when an engine install/update is certain (not a possible deploy-only choice).
if [ "$CONFIGURE_MODE" = 1 ]; then
    define_variables
    case "$ENGINE_OP" in
    install | update) ;;
    *)
        if [ -f /opt/panelalpha/shared-hosting/docker-compose.yml ]; then
            ENGINE_OP=update
        else
            ENGINE_OP=install
        fi
        ;;
    esac
    if [ -n "$DEPLOY_REPO" ]; then
        DEPLOY_REPO_LABEL=$(repo_label "$DEPLOY_REPO")
        DEPLOY_TARGET_LABEL="$DEPLOY_REPO_LABEL"
        ensure_deploy_repo_access
    elif [ -n "$DEPLOY_IMAGE" ]; then
        DEPLOY_REPO_LABEL="$DEPLOY_TARGET_LABEL"
    fi
    # Fresh install, or CLI --update-engine: fail before the TUI progress screen.
    if [ "$NO_DISK_SPACE_CHECK" = 0 ]; then
        if [ ! -f /opt/panelalpha/shared-hosting/docker-compose.yml ] || [ "$UPDATE_ENGINE" = 1 ]; then
            check_disk_space
        fi
    fi
    trap - EXIT
    exit 0
fi

define_variables
hold_installer_lock
enter_image_mode
resolve_app_uid
forget_secrets_of_earlier_runs

case "$ENGINE_OP" in
install | update) ;;
*)
    if [ -f /opt/panelalpha/shared-hosting/docker-compose.yml ]; then
        ENGINE_OP=update
    else
        ENGINE_OP=install
    fi
    ;;
esac

if [ "$ENGINE_OP" = update ]; then
    restore_interrupted_update
fi

refuse_engine_v1_to_v2_upgrade
announce_edition_change
keep_newer_running_panel_release
refuse_over_panel_1x
# The single-server panel 1.x keeps its database in Engine 1.0's database-core, which the move freezes and sets
# aside: a panel on this host is exported (and set aside) first, while Engine 1.0 still runs.
IMPORT_1X_PREPARED=0
if [ "$MIGRATE_V1" = 1 ] && [ "$IMPORT_1X" = local ] && engine_v1_installed; then
    import_1x_prepare
    IMPORT_1X_PREPARED=1
fi
if [ "$MIGRATE_V1" = 1 ] && engine_v1_installed; then
    migrate_v1_export "$(detect_installed_engine_version)"
else
    MIGRATE_V1=0
fi

if [ -n "$DEPLOY_REPO" ]; then
    DEPLOY_REPO_LABEL=$(repo_label "$DEPLOY_REPO")
    DEPLOY_TARGET_LABEL="$DEPLOY_REPO_LABEL"
    ensure_deploy_repo_access
    decide_repo_deploy_mode
elif [ -n "$DEPLOY_IMAGE" ]; then
    # The engine-hosted panel image: no git remote to probe, but the same
    # install-vs-deploy-only decision on a host that already runs an engine.
    DEPLOY_REPO_LABEL="$DEPLOY_TARGET_LABEL"
    decide_repo_deploy_mode
fi
[ "$IMPORT_1X_PREPARED" = 1 ] || import_1x_prepare

# --hub-code alone on a host that already has an engine only connects it;
# --update-engine asks for the update as well. With --repo it follows the
# deploy decision above.
if [ -n "$HUB_CODE" ] && [ -z "$DEPLOY_REPO" ] && [ "$UPDATE_ENGINE" != 1 ] &&
    [ -f /opt/panelalpha/shared-hosting/docker-compose.yml ]; then
    HUB_ONLY=1
fi
if [ -n "$RUN_DIR" ] && [ -d "$RUN_DIR" ] && [ -n "$HUB_CODE" ]; then
    printf '%s\n' "$HUB_ONLY" >"$RUN_DIR/hub_only"
fi

if [ "$HUB_ONLY" = 1 ]; then
    check_root
    echo_info "PanelAlpha engine is already installed on this host"
    update_progress 50 "Connecting to PanelAlpha Connect"
    echo_info "Connecting to PanelAlpha Connect"
    connect_hub
    update_progress 100 "Finishing"
    finish_installation
    # No install or update happened, so there is no install status to report.
    trap - EXIT
    say_what_is_not_working
    exit "$HUB_FAILED"
fi

# An engine is already here, so --repo is a project to create through the CLI,
# not a reason to install the engine over the top of itself.
if [ "$DEPLOY_ONLY" = 1 ]; then
    # before_install, which normally asks, is skipped on this path.
    check_root
    echo_info "PanelAlpha engine is already installed on this host"
    if [ -n "$HUB_CODE" ]; then
        # Before the deploy: the code expires ten minutes after it was created.
        update_progress 45 "Connecting to PanelAlpha Connect"
        echo_info "Connecting to PanelAlpha Connect"
        connect_hub
    fi
    set_installer_phase deploy
    update_progress 50 "Building ${DEPLOY_REPO_LABEL}"
    echo_info "Deploying ${DEPLOY_REPO_LABEL}"
    run_deploy_target
    import_1x_run
    update_progress 100 "Finishing"
    finish_installation
    # The engine was neither installed nor updated, so the trap's engine event would be wrong; the panel's still goes.
    trap - EXIT
    send_panel_status
    say_what_is_not_working
    exit $((DEPLOY_FAILED | HUB_FAILED))
fi

start_shell_run_record
resolve_engine_version

set_installer_phase engine

# --update-engine on an engine already at the target commit: say so instead of
# redoing the whole pipeline (apt, images, migrations, stack restart).
stop_if_update_is_pointless

if [ "$ENGINE_OP" = update ]; then
    update_progress 5 "Preparing update"
    echo_info "Preparing update"
else
    update_progress 5 "Preparing installation"
    echo_info "Preparing directories"
fi

if [ "$NO_DISK_SPACE_CHECK" = 0 ]; then
    check_disk_space
fi

before_install

echo_info "Getting server hostname"
get_hostname

if [ -z "$ENGINE_REPO" ]; then
    echo_error "No engine source configured. Set PANELALPHA_ENGINE_REPO (or use: curl --proto '=https' -fsSL https://get.panelalpha.com/engine | sh)"
fi

update_progress 15 "Installing docker engine"
echo_info "Installing docker engine"
install_docker_engine

update_progress 25 "Download PanelAlpha engine package"
echo_info "Download PanelAlpha engine package"
download_panelalpha_engine
check_update_target
defer_optional_services
start_quota_module_prefetch

update_progress 30 "Preparing PanelAlpha engine images"
echo_info "Preparing PanelAlpha engine images"
prepare_engine_images
if [ "$ENGINE_OP" = update ]; then
    pause_core_background
    stop_core_tenant_network
    pause_broker_rotation
    enter_engine_maintenance
fi

update_progress 35 "Unzip PanelAlpha engine package"
echo_info "Unzip PanelAlpha engine package"
unzip_panelalpha_engine
install_composer_dependencies

if [ "$INSTALL_SYSBOX" = 1 ]; then
    update_progress 45 "Installing sysbox runtime"
    echo_info "Installing sysbox runtime"
    bash /opt/panelalpha/shared-hosting/scripts/install-sysbox.sh
elif [ "$DIND_RUNTIME" = "privileged" ]; then
    echo_warning "Skipping sysbox runtime — accounts will run privileged"
else
    echo_warning "Skipping sysbox runtime — accounts will not start without it or --dind-runtime privileged"
fi

update_progress 55 "Generating self-signed SSL certificate"
echo_info "Generating self-signed SSL certificate"
generate_ssl_cert

update_progress 70 "Installing PanelAlpha engine"
if [ "$ENGINE_OP" = update ]; then
    echo_info "Updating PanelAlpha engine"
else
    echo_info "Installing PanelAlpha engine"
fi
install_panelalpha_engine
rm -f "$(engine_stopped_for_panel_1x)"
refresh_saved_installer

update_progress 85 "Cleaning installation files"
echo_info "Cleaning installation files"
clean_installer

update_progress 90 "Applying additional configuration"
echo_info "Applying additional configuration"
post_install_config

if [ "$MIGRATE_V1" = 1 ]; then
    update_progress 91 "Moving Engine 1.0's accounts"
    migrate_v1_import
fi

# After post_install_config, so the Hub pins the final certificate; before the
# deploy, because the code expires ten minutes after it was created.
if [ -n "$HUB_CODE" ]; then
    update_progress 92 "Connecting to PanelAlpha Connect"
    echo_info "Connecting to PanelAlpha Connect"
    connect_hub
fi

if [ "$ENGINE_OP" = update ] && ! have_deploy_target; then
    uncap_panel_cpu
fi

if have_deploy_target; then
    set_installer_phase deploy
    update_progress 55 "Building ${DEPLOY_REPO_LABEL}"
    echo_info "Deploying ${DEPLOY_REPO_LABEL}"
    run_deploy_target
    import_1x_run
fi

# Later steps restart services (sites-http, the certificate's `up -d`); report
# success only for a stack that is still up.
check_engine_stack
commit_engine_version
start_deferred_services

if [ "${PREPARE_IMAGE:-0}" = 1 ]; then
    finish_image_preparation
fi

finish_first_boot
update_progress 100 "Finishing installation"
finish_installation
exit_with_deploy_status
