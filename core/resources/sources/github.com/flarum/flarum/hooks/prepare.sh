#!/bin/bash
# Account shell, after the clone, before the build. Creates the directories
# overrides/docker-compose.override.yml mounts, so the daemon does not create
# them as root: Flarum's config.php (kept by panelalpha/flarum-setup.sh),
# storage/ and public/assets/ (avatars, the logo, compiled JS and CSS) outlive
# the checkout every deploy empties. The admin login is the engine's
# (`credentials:` in panelalpha.yaml), in ~/.panelalpha/app-credentials.env.
set -e
STORE="$HOME/.panelalpha/flarum"
mkdir -p "$STORE/storage" "$STORE/assets"
chmod 700 "$STORE"
chmod 755 "$STORE/storage" "$STORE/assets"
