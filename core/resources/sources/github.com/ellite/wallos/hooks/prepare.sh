#!/bin/bash
# The login is the engine's (`credentials:` in panelalpha.yaml), written to
# ~/.panelalpha/app-credentials.env before this hook runs. The seed script is
# bind-mounted into the one-shot `seed` service, which runs it as /bin/sh.
set -e
cd ~/project

chmod +r panelalpha-seed.sh
