# NeonLink (github.com/alexscifier/neonlink)

Self-hosted bookmark service (Node/Fastify, SQLite).

## Deploying

Nothing to set. The engine generates the admin login (`admin` and a password)
into `~/.panelalpha/app-credentials.env`; sign in at `/login`. The API returns
it from `GET /projects/{name}/app-credentials`.

## What the recipe does

- `overrides/docker-compose.yml` runs `alexscifier/neonlink:v1.4.21` on port
  3333. `/app/data` (SQLite database, `secrets.json`, `settings.json`) and
  `/app/public/static/media/background` (uploaded backgrounds) are on the named
  volumes `neonlink-data` and `neonlink-background`, kept across redeploys.
- The repository's compose bind-mounts `./data` and `./background` into
  `~/project`, which every deploy empties. The image runs as `node` (uid 1000),
  which cannot write there, so the app crash-looped with
  `EACCES: permission denied, open '/app/data/secrets.json'`.
- The image ships neither directory, so Docker creates the volumes root-owned.
  `volume-init` (same image, one-shot, root) chowns them to uid 1000.
- With no admin, NeonLink's first-run screen asks a visitor to register, and the
  first registered user becomes the admin. `seed` (same image, one-shot, no
  published port) starts the server on 127.0.0.1 and registers
  `NEONLINK_USERNAME`/`NEONLINK_PASSWORD` from `files/panelalpha-seed.mjs`
  through the app's own `POST /api/users`; it does nothing once an admin exists
  and never overwrites a password changed in the app. The app starts only after
  it, and `ready` makes `compose up -d` wait for the app to answer.
