# VenusFactory2 (github.com/ai4protein/VenusFactory2)

AI agent platform for protein engineering — FastAPI backend, React frontend and
MCP tools — on port 7861.

## Deploying

No variables are required. The first deploy builds the image (see below); the
site answers on the project's domain and its API on `/health`. Model providers
and tools are configured in the application's own **Settings → Administration**
(upstream's manual: `docs/manual/`), not here.

Give the project 4096 MB of memory and the server at least 8 GB: the image
holds PyTorch, the PyG suite and a full scientific Python stack, and the build
installs them.

## What the recipe does

- `docker/Dockerfile` starts its runtime stage `FROM ${BASE_IMAGE}` and writes
  the default in the wrong place — `ARG BASE_IMAGE=…` sits between the two
  stages, where Docker scopes it to the frontend stage. An ARG a `FROM`
  interpolates has to be declared before the first FROM, and a build argument
  cannot fill one that no global ARG declares, so the engine's build stops with
  `base name (${BASE_IMAGE}) should not be blank` (rule `build-arg-unset`)
  however the recipe is written.
  `hooks/prepare.sh` hoists every `ARG NAME=default` a FROM interpolates into
  the global scope. It rewrites nothing else, changes nothing once upstream
  fixes the file, and is idempotent across redeploys.
- `build_args` then picks the CPU variant of upstream's own compose profiles
  (`docker compose --profile cpu`): `ubuntu:24.04` instead of the CUDA runtime
  image, and the CPU wheel indexes for PyTorch and PyG. The CUDA profile is not
  offered — a PanelAlpha project has no GPU. `docker/docker-compose.yaml` is a
  workstation compose (it bind-mounts `./runtime/online` and `./temp_outputs`),
  which is why the engine runs the Dockerfile instead.
- The same hook caps `fastmcp` at `<4` in `pyproject.toml`. The file asks for
  `fastmcp>=3.4.11` with no upper bound; 4.x renamed `fastmcp.tools.tool
  .ToolResult`, which `mcp_tools/scheduler/mcp_service.py` imports, so an
  uncapped build produces an image whose MCP service dies at start and the app
  crash-loops (`RuntimeError: MCP service failed to start`). Remove the cap
  when upstream pins its dependencies or supports fastmcp 4.

## What the build costs

Measured on a 3-core / 6 GB test server with the account's 2962 MB build
memory: the image builds in about 12 minutes and is ~9.5 GB — the scientific
Python stack, not the application. A redeploy reuses BuildKit's cache for the
torch and PyG layers.
