# Checkmate (github.com/bluewave-labs/checkmate)

Uptime, page-speed and infrastructure monitoring. One Node server on :52345
(API and web client) with MongoDB.

## Deploying

No variables are required. A super admin is created by the seed with the login
the engine generates, so the first visit opens Checkmate's login page at
`/login`, not its setup screen; `GET /projects/{name}/app-credentials` returns
that login. `ENCRYPTION_KEY` (optional, for Docker TLS keys) and the other
upstream env vars from the README can be set on the project.

## What the recipe does

- `overrides/docker-compose.yml` is upstream's `docker/docker-compose.yaml`
  with `ghcr.io/bluewave-labs/checkmate:3.12.0` instead of `:latest`, and
  `CLIENT_HOST` set to the site's address (CORS and links in notifications).
- `JWT_SECRET` is `${JWT_SECRET:?}`: the engine generates it per account,
  stable across redeploys.
- `mongo:7.0` instead of upstream's `mongo:8.0`: MongoDB 8 fails on kernel
  6.19+. Data on the `mongo-data` named volume.
- First run: a one-shot `seed` service starts the image's own server privately
  (no published port) against the same MongoDB and calls the app's own
  `POST /api/v1/auth/register`, whose first account becomes the super admin.
  It uses `CHECKMATE_ADMIN_EMAIL` and `CHECKMATE_ADMIN_PASSWORD` from
  `~/.panelalpha/app-credentials.env`, then checks the login through
  `POST /api/v1/auth/login` and exits; the app service publishes :52345 only
  after that (`depends_on: seed: service_completed_successfully`). A super
  admin existing already closes registration to anyone without an invite
  token, which is how the setup screen stays closed.
- On a volume that already has a super admin the seed changes nothing; a
  password the owner changed later is neither reset nor overwritten.
- The repository's `docker/Dockerfile` is not built: its frontend build is
  OOM-killed in a 2 GB account.
- Behind the engine every visitor reaches Checkmate from the proxy's address
  and Checkmate has no trust-proxy setting, so its login rate limit (15
  requests/minute per IP) is shared by all visitors.

## Changing the login

The password lives on the project, not in the recipe. A redeploy keeps it; to
replace it, set `CHECKMATE_ADMIN_PASSWORD` in the project's env vars and
redeploy. The seed does not apply it to an existing super admin, so use
Checkmate's own password reset (`/forgot-password`, which needs SMTP) or change
it under Account settings.
