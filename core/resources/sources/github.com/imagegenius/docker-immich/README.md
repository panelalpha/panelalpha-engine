# imagegenius/immich (github.com/imagegenius/docker-immich)

Single-container build of Immich (server, web UI and machine learning under
s6) on port 8080, with PostgreSQL (VectorChord) and Valkey.

## Deploying

No variables are required. Give the account 4096 MB: the server and the
machine-learning service run in one container. The first visit opens
Immich's admin sign-up (upstream behaviour).

## What the recipe does

- The repository's Dockerfile builds `FROM ${UV_IMAGE}` (and MISE_IMAGE,
  RESTIC_IMAGE, RESTIC_PROXY_IMAGE) with no defaults; upstream's CI reads
  them from Immich's release, and `docker-bake.hcl` leaves them empty. Without
  the recipe the build fails with "base name (${UV_IMAGE}) should not be
  blank" (rule `build-arg-unset`).
- `overrides/docker-compose.yml` runs `ghcr.io/imagegenius/immich:3.4.1`
  (the `VERSION` in `docker-bake.hcl`) with the PostgreSQL and Valkey images
  of Immich's v3.4.1 release compose. A `ready` gate waits for
  `/api/server/ping`.
- `hooks/prepare.sh` generates the database password once into
  `~/.panelalpha/immich/secrets.env`.
- Data: `config`, `photos`, `libraries`, `database` named volumes.
