#!/bin/bash
# ~/.panelalpha is private to the account, so the app container is given only
# ~/.panelalpha/adminer (overrides/docker-compose.override.yml), where
# files/panelalpha/adminer-login.sh writes the database login. Create it here,
# as the account, before compose binds it: a missing bind source would be made
# by Docker as root, and the container runs as the account.
set -e

STORE="${HOME}/.panelalpha/adminer"
mkdir -p "${STORE}"
chmod 700 "${HOME}/.panelalpha" "${STORE}"
