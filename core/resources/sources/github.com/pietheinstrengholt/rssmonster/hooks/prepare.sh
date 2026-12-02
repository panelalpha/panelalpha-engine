#!/bin/bash
# The login is the engine's (`credentials:` in panelalpha.yaml), written to
# ~/.panelalpha/app-credentials.env before this hook runs. This hook keeps the
# app's own secrets: ~/project is emptied on every deploy, so they live in
# ~/.panelalpha/rssmonster/ and are generated once. A new JWT_SECRET signs
# everybody out, a new FEVER_CREDENTIAL_SECRET breaks every Fever client and a
# new ENCRYPTION_KEY makes the saved SMTP/OIDC/AI secrets unreadable.
set -e
cd ~/project

DIR="$HOME/.panelalpha/rssmonster"
mkdir -p "$DIR"
chmod 700 "$DIR"
if [ ! -s "$DIR/secrets.env" ]; then
    ( umask 077
      printf 'JWT_SECRET=%s\nFEVER_CREDENTIAL_SECRET=%s\nENCRYPTION_KEY=%s\n' \
          "$(openssl rand -hex 32)" "$(openssl rand -hex 32)" "$(openssl rand -base64 32)" \
          > "$DIR/secrets.env" )
fi
chmod 600 "$DIR/secrets.env"

chmod 755 panelalpha-seed.sh
