# LeapMux (github.com/leapmux/leapmux)

Web workspace for coding agents and shell terminals, on port 4327.

## Deploying

No variables are required. The first visit opens LeapMux's `/setup`, where
the administrator account is created (upstream behaviour): finish it right
after the deploy. Data (SQLite database, config) is in the `/data` volume the
Dockerfile declares, kept across redeploys.

**Give the project `memory_limit` 4096, and the server at least 8 GB.** The
build compiles the SolidJS frontend twice (client, then SSR) and the Go binary:
measured peak ~4.2 GB of server memory in use, and on a 6 GB server the
account's 2.9 GB build memory (`Image build memory`, half the server's RAM held
to the project's limit) was not enough — the kernel killed `node` during the
SSR build. The build ceiling is half the server's RAM, so a smaller server caps
the build below what this image needs whatever the project's limit says.

## What the recipe does

- `docker/Dockerfile` declares every base image and tool version as an `ARG`
  without a default; upstream's `task docker-build-alpine` passes them from
  `versions.env`. Without the recipe the build fails at `FROM ${BASE_IMAGE}`
  ("base name (${BASE_IMAGE}) should not be blank", rule `build-arg-unset`).
  `build_args` passes the Alpine variant's values from `versions.env`.
- `LEAPMUX_MODE=dev`: hub and worker in one container on all interfaces, with
  login. Without it the container exits at start.
- When upstream bumps `versions.env`, update `build_args` here.
