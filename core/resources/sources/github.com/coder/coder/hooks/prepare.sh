#!/bin/bash
# The login is the engine's (`credentials:` in panelalpha.yaml), written to
# ~/.panelalpha/app-credentials.env before this hook runs. This hook keeps
# the database password: ~/project is emptied on every deploy, so it lives in
# ~/.panelalpha/coder/ and is generated once (baked into the database volume
# on its first start).
set -e
DIR="$HOME/.panelalpha/coder"
mkdir -p "$DIR"
chmod 700 "$HOME/.panelalpha" "$DIR"
if [ ! -s "$DIR/db.env" ]; then
    PW="$(openssl rand -hex 24)"
    ( umask 077
      printf 'POSTGRES_PASSWORD=%s\nCODER_PG_CONNECTION_URL=postgresql://coder:%s@database/coder?sslmode=disable\n' \
          "$PW" "$PW" > "$DIR/db.env" )
    echo "[coder] database password written to $DIR/db.env" >&2
fi
chmod 600 "$DIR/db.env"

chmod 755 ~/project/panelalpha-seed.sh
