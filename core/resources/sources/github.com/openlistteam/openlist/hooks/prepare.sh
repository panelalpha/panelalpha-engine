#!/bin/bash
# The login is the engine's (`credentials:` in panelalpha.yaml), written to
# ~/.panelalpha/app-credentials.env before this hook runs; the seed and app
# services read it from there.
set -e
cd ~/project

chmod +r panelalpha-seed.sh
