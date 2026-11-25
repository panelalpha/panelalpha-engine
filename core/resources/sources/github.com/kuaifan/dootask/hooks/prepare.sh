#!/bin/bash
# Runs in the account shell after the clone and after overrides/ and files/ are
# in place, before `docker compose up`. DooTask's own installer (`./cmd
# install`) starts from .env.docker, not .env.example: only .env.docker has the
# compose stack's settings (DB_HOST=mariadb, REDIS_HOST=redis, APP_DEBUG=false,
# LARAVELS_LISTEN_PORT the php health check curls, APP_ID the container names
# carry), and the installer then fills DB_ROOT_PASSWORD and APP_ID. This does
# the same, with secrets kept outside ~/project, which every redeploy empties
# while the database volume keeps the passwords it was created with.
set -e
cd ~/project

say() { echo "[dootask] $*" >&2; }

STORE_DIR="${HOME}/.panelalpha/dootask"
SECRETS="${STORE_DIR}/secrets.env"

mkdir -p "${STORE_DIR}"
chmod 700 "${HOME}/.panelalpha" "${STORE_DIR}"

if [ ! -f "${SECRETS}" ]; then
    (
        umask 077
        cat > "${SECRETS}" <<EOF
DB_PASSWORD=$(openssl rand -hex 16)
DB_ROOT_PASSWORD=$(openssl rand -hex 16)
APP_ID=$(openssl rand -hex 3)
APP_KEY=base64:$(openssl rand -base64 32 | tr -d '\n')
EOF
    )
    say "Generated the database passwords, APP_ID and APP_KEY in ${SECRETS}"
fi
# shellcheck disable=SC1090
. "${SECRETS}"

if [ ! -f .env.docker ]; then
    say ".env.docker is gone from the repository; leaving .env to the engine"
    exit 0
fi

set_env() {
    local key="$1" value="$2"
    if grep -q "^${key}=" .env; then
        # The values are hex, base64 or plain words: '|' never occurs in them.
        sed -i "s|^${key}=.*|${key}=${value}|" .env
    else
        printf '%s=%s\n' "${key}" "${value}" >> .env
    fi
}

cp .env.docker .env
set_env DB_PASSWORD "${DB_PASSWORD}"
set_env DB_ROOT_PASSWORD "${DB_ROOT_PASSWORD}"
set_env APP_ID "${APP_ID}"
set_env APP_KEY "${APP_KEY}"
chmod 600 .env
say "Wrote .env from .env.docker (the stack's settings, as ./cmd install does)"

# The install one-shot runs this as root in the php image; keep it readable.
chmod a+rx panelalpha
chmod a+r panelalpha/dootask-install.sh panelalpha/dootask-login.php
