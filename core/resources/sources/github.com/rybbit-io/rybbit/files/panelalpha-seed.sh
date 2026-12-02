#!/bin/sh
# Runs after the image's entrypoint (PostgreSQL wait + migrations): starts the
# backend in the background and hands over to panelalpha-seed.mjs, which
# registers the first account. The container stops when the script exits.
set -eu
# This private backend takes the sign-up even when the project's env vars close
# it (DISABLE_SIGNUP=true); the real backend keeps that setting.
DISABLE_SIGNUP=false node dist/cluster.js &
exec node /app/panelalpha-seed.mjs
