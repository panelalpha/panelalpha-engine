#!/bin/bash
# The login is the engine's (`credentials:` in panelalpha.yaml), written to
# ~/.panelalpha/app-credentials.env before this hook runs. This hook keeps the
# app's own secrets: ~/project is emptied on every deploy, so they live in
# ~/.panelalpha/borgwarehouse/ and are generated once. A new BETTER_AUTH_SECRET
# on every start would sign everybody out.
set -e
cd ~/project

DIR="$HOME/.panelalpha/borgwarehouse"
mkdir -p "$DIR"
chmod 700 "$DIR"
if [ ! -s "$DIR/secrets.env" ]; then
    ( umask 077
      printf 'BETTER_AUTH_SECRET=%s\nCRONJOB_KEY=%s\n' \
          "$(openssl rand -hex 32)" "$(openssl rand -hex 32)" > "$DIR/secrets.env" )
fi
chmod 600 "$DIR/secrets.env"

chmod 755 panelalpha-seed.sh
