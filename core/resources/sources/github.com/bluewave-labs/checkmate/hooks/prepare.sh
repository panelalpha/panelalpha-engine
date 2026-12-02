#!/bin/bash
# The login is the engine's (`credentials:` in panelalpha.yaml), written to
# ~/.panelalpha/app-credentials.env before this hook runs; the seed service
# reads it from there. This hook only makes sure its script is readable.
set -e
cd ~/project

chmod +r panelalpha-seed.mjs
