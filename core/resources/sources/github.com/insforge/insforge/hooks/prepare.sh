#!/bin/bash
# The login is the engine's (`credentials:` in panelalpha.yaml), written to
# ~/.panelalpha/app-credentials.env before this hook runs. This hook keeps the
# stack's own secrets: ~/project is emptied on every deploy, so they live in
# ~/.panelalpha/insforge/ and are generated once. A new JWT_SECRET signs
# everybody out and breaks the issued API keys, a new ENCRYPTION_KEY makes the
# stored secrets unreadable, and the PostgreSQL volume keeps its first password.
set -e
DIR="${HOME}/.panelalpha/insforge"
mkdir -p "${DIR}"
chmod 700 "${HOME}/.panelalpha" "${DIR}"
if [ ! -s "${DIR}/insforge.env" ]; then
    jwt="$(openssl rand -base64 32)"
    pg="$(openssl rand -hex 24)"
    ( umask 077
      printf 'JWT_SECRET=%s\nENCRYPTION_KEY=%s\nPOSTGRES_PASSWORD=%s\nDATABASE_URL=postgresql://postgres:%s@postgres:5432/insforge\nPGRST_DB_URI=postgres://postgres:%s@postgres:5432/insforge\nPGRST_JWT_SECRET=%s\n' \
        "${jwt}" "$(openssl rand -base64 32)" "${pg}" "${pg}" "${pg}" "${jwt}" > "${DIR}/insforge.env" )
    echo "[insforge] generated the JWT and encryption secrets and the PostgreSQL password -> ${DIR}" >&2
fi
chmod 600 "${DIR}/insforge.env"
