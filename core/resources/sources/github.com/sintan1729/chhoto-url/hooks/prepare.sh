#!/bin/bash
# Runs in the account shell after the clone and after overrides/ and files/ are
# in place, before `docker compose up`. The admin password and API key
# (CHHOTO_PASSWORD / CHHOTO_API_KEY) are the engine's (`credentials:` in
# panelalpha.yaml), written to ~/.panelalpha/app-credentials.env before this
# hook; all that is left is making sure the compose env_file exists.
set -e
cd ~/project

say() { echo "[chhoto-url] $*" >&2; }

# The compose app service lists ~/project/.env as an env_file; make sure it
# exists even before the platform writes it, so `docker compose up` does not
# abort on a missing file. The account's env_vars are merged in and win.
touch .env

# The API key for programmatic access, generated once in ~/.panelalpha (survives
# redeploys; ~/project does not). Not an engine credential: the login page takes
# the password alone. A key a project carried in its stored credentials (older
# recipe) is kept.
STORE="${HOME}/.panelalpha/chhoto-url"
mkdir -p "${STORE}"
chmod 700 "${HOME}/.panelalpha" "${STORE}"
if [ ! -s "${STORE}/api.env" ]; then
    KEY=$(grep -s '^CHHOTO_API_KEY=' "${HOME}/.panelalpha/app-credentials.env" | head -1 | cut -d= -f2- | tr -d "'\"")
    [ -n "${KEY}" ] || KEY=$(LC_ALL=C tr -dc 'A-Za-z0-9' < /dev/urandom | head -c 40)
    (umask 077; printf 'CHHOTO_API_KEY=%s\n' "${KEY}" > "${STORE}/api.env")
fi
chmod 600 "${STORE}/api.env"
say "prepare complete"
