#!/bin/bash
# The login is the engine's (`credentials:` in panelalpha.yaml), written to
# ~/.panelalpha/app-credentials.env before this hook runs. The seed script is
# bind-mounted into the image, which runs as rails (uid 1000).
set -e
cd ~/project

chmod a+r panelalpha-seed.rb
