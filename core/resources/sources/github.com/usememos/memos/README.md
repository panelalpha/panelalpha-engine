# github.com/usememos/memos

Memos — a self-hosted note-taking service. A Go server with the React UI
embedded in the binary, storing notes in SQLite by default.

## Strategy: compose-REPLACE, published image

Without a recipe the repository detects as Go and the engine builds it on the
host. That build does not give a working Memos:

- `server/frontend/dist` is embedded into the binary, and upstream commits it
  only as a placeholder page ("No embeddable frontend found"); the real UI comes
  from a separate `web/` build that upstream's Dockerfile runs first.
- The binary refuses to start without build metadata
  (`missing build version: use go run -buildvcs=true ./cmd/memos or inject
  internal/version.Version with -ldflags`), which upstream's Dockerfile injects.
- The Go compile peaked at 4137 MiB on a 15 GB host, above the build
  container's limit on any host with less than ~12.5 GB RAM.

`overrides/docker-compose.yml` runs `neosmemo/memos:26.11.3` (the current release) instead, on port
5230. Notes, attachments and the SQLite database live in the named volume
`memos-data` on `/var/opt/memos`, which survives a redeploy. The image's
entrypoint fixes the volume's ownership and drops to its own non-root user.

`MEMOS_INSTANCE_URL` is set to `http://localhost` and rewritten to the
account's public https URL by `ComposePlaceholders`.

## First run: a generated admin login

A fresh Memos sends every visitor to its first-run screen, and the first
account registered there becomes the instance's admin. The recipe declares
`credentials:` (username `admin` and a generated password in
`~/.panelalpha/app-credentials.env`, returned by
`GET /projects/{name}/app-credentials`, sign-in at `/auth`).

A one-shot `seed` service (`files/panelalpha-seed.sh`) runs the same image with
no published port, starts the server on 127.0.0.1 against the `memos-data`
volume, creates the first account through `POST /api/users`, proves it signs in
through `POST /api/auth/signin` and that `GET /api/instance/profile` no longer
reports `needsSetup`. The `app` service publishes 5230 only after the seed
exits 0, and a no-op `ready` service makes `compose up -d` wait for its
healthcheck. On an instance that already has a user the seed does nothing, so a
password the owner changed is kept.
