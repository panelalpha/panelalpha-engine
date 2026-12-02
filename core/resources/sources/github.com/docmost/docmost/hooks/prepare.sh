#!/bin/bash
# The login is the engine's (`credentials:` in panelalpha.yaml), written to
# ~/.panelalpha/app-credentials.env before this hook runs. This hook keeps
# the app's own secrets: ~/project is emptied on every deploy, so APP_SECRET
# (signs sessions) and the database password live in ~/.panelalpha/docmost/
# and are generated once; the password is baked into the database volume on
# its first start.
set -e
DIR="$HOME/.panelalpha/docmost"
mkdir -p "$DIR"
chmod 700 "$HOME/.panelalpha" "$DIR"
if [ ! -s "$DIR/secrets.env" ]; then
    PW="$(openssl rand -hex 24)"
    ( umask 077
      printf 'APP_SECRET=%s\nPOSTGRES_PASSWORD=%s\nDATABASE_URL=postgresql://docmost:%s@db:5432/docmost\n' \
          "$(openssl rand -hex 32)" "$PW" "$PW" > "$DIR/secrets.env" )
    echo "[docmost] secrets written to $DIR/secrets.env" >&2
fi
chmod 600 "$DIR/secrets.env"

chmod 644 ~/project/panelalpha-seed.js
