#!/bin/bash
# ARCANE_ENCRYPTION_KEY is Arcane's own secret for the values it stores (registry
# credentials, API keys), so it cannot be a `credentials:` field and the engine
# does not generate it. Made once per account, in ~/.panelalpha because
# ~/project is emptied on every deploy; a redeploy keeps the one the database
# was created with. The login itself is the engine's (`credentials:` in
# panelalpha.yaml), written to ~/.panelalpha/app-credentials.env before this runs.
set -e
cd ~/project

dir="$HOME/.panelalpha/arcane"
file="$dir/arcane.env"
mkdir -p "$dir"
chmod 700 "$dir"

if [ ! -s "$file" ]; then
    key=$(od -An -N32 -tx1 /dev/urandom | tr -d ' \n')
    (umask 077 && printf 'ARCANE_ENCRYPTION_KEY=%s\n' "$key" > "$file")
fi
