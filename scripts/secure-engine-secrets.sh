#!/bin/bash
#
# The engine directory's secrets, for root alone: compose's `.env` (the sites
# database root password, the PostgreSQL superuser's, the registry proxy's
# login), the SFTP logins and the FTP password file and database (every
# account's password hash). The web server container mounts /opt/panelalpha, so
# any host-file read a tenant gets through its own site would expose them.
#
#   bash scripts/secure-engine-secrets.sh /opt/panelalpha/shared-hosting
#
# Idempotent; run by the installer on every install and update. Only root reads
# these: compose and the installer, the sftp and ftp containers (as root) for
# the logins, and core through the root broker for the few `.env` settings it
# shows. Exim's smarthost login is Debian-exim's to read: its image's entry point
# restricts it, since that group exists only in the container.
# `.env-core` is not here: core's www-data reads it (secure-env-core.sh).

set -euo pipefail

ROOT_ONLY=(
    .env
    .env.pae-backup
    config/sftp/logins.conf
    pureftpd/pureftpd.passwd
    pureftpd/pureftpd.pdb
)

secure() {
    local file="$1"
    # A link is not followed: it would make root hand its mode to the target.
    [ -f "$file" ] && [ ! -L "$file" ] || return 0

    if [ "$(id -u)" -eq 0 ]; then
        chown root:root "$file"
    fi
    chmod 0600 "$file"
}

engine="${1:?usage: secure-engine-secrets.sh <engine directory>}"
for relative in "${ROOT_ONLY[@]}"; do
    secure "$engine/$relative"
done
