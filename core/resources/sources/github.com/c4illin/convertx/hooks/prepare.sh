#!/bin/bash
# The login is the engine's (`credentials:` in panelalpha.yaml), written to
# ~/.panelalpha/app-credentials.env before this hook runs; the seed service
# reads it from there. This hook keeps ConvertX's JWT_SECRET: without one the
# app signs sessions with a random UUID per start, so every restart or
# redeploy would sign everybody out. ~/project is emptied on every deploy, so
# it lives in ~/.panelalpha/convertx/ and is generated once.
set -e
cd ~/project

DIR="$HOME/.panelalpha/convertx"
mkdir -p "$DIR"
chmod 700 "$DIR"
if [ ! -s "$DIR/secrets.env" ]; then
    ( umask 077
      printf 'JWT_SECRET=%s\n' "$(openssl rand -hex 32)" > "$DIR/secrets.env" )
fi
chmod 600 "$DIR/secrets.env"

chmod +r panelalpha-seed.sh
