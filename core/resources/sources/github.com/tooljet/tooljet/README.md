# ToolJet (github.com/ToolJet/ToolJet)

Low-code internal-tool builder, Community Edition. NestJS server, React
client.

Plain deploy: the root `docker-compose.yaml` is a development stack (builds
the checkout, mounts `./plugins`), so the engine falls through to Railpack,
which cannot build the monorepo, and serves its placeholder. The enterprise
submodules `frontend/ee` and `server/ee` are private; the engine skips them
with a warning.

## What the recipe does

- `overrides/docker-compose.yml`: upstream's
  `deploy/docker/docker-compose-db.yaml` of v3.20.235-lts on the release image
  `tooljet/tooljet-ce:v3.20.235-lts`: `tooljet` (server and client on :3000,
  `npm run start:prod`; the image's entrypoint starts its bundled Redis and
  runs `db:setup:prod`), `postgresql` (`postgres:13`, named volume) and
  `postgrest` (`postgrest/postgrest:v12.0.2`, ToolJet Database).
- `hooks/prepare.sh` generates what upstream's `deploy/docker/internal.sh`
  writes into `.env`: `LOCKBOX_MASTER_KEY`, `SECRET_KEY_BASE`,
  `PGRST_JWT_SECRET`, the Postgres password and `PGRST_DB_URI`, once into
  `~/.panelalpha/tooljet/tooljet.env`.
- The non-secret settings of `.env.internal.example` are in the compose;
  `TOOLJET_HOST` is the account's public URL.
- `tooljet` has 3072m and `NODE_OPTIONS=--max-old-space-size=2048`: the
  image's 4096 MB heap does not fit, and with 1536m node grew past the limit
  on first boot and was killed by the kernel (Go preview on a.go,
  2026-11-29). The services together ask for about 3.6 GB.
- `postgrest` starts after ToolJet is healthy, because ToolJet creates the
  `tooljet_db` database it serves. A no-op `ready` service waits for
  `/api/health`.

## First run

Closed by the recipe. Upstream's first run sends every visitor to `/setup`,
whose form creates the super admin and the first workspace. `credentials:` in
`panelalpha.yaml` declares the login the engine generates
(`TOOLJET_ADMIN_EMAIL` admin@example.com, `TOOLJET_ADMIN_PASSWORD`), and a
one-shot `seed` service runs the release image with no published port: its
entrypoint migrates the database, then `files/panelalpha-seed.js` starts the
server, posts `POST /api/onboarding/setup-super-admin` (the setup page's own
call) and exits. `tooljet` starts only after it, so the setup page never
answers a visitor. A database that already has a user is left alone, and
the endpoint itself answers 403 once one exists. The seed boots the server
once more than a plain deploy on a new account (about a minute).
