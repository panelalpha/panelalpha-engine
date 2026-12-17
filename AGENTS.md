# AGENTS.md

Coding agents changing this repository start here. [`CONTRIBUTING.md`](CONTRIBUTING.md) sends you here on purpose.

People opening a pull request follow [`CONTRIBUTING.md`](CONTRIBUTING.md). Operators who install a host and deploy apps follow [`docs/`](docs/README.md). Link that page, then add only what an agent needs to change the code: how to verify, what numbers to report, and the traps. Do not copy an operator procedure into this file.

`docs/` does not link here.

The rule throughout: every claim is a measurement, and every measurement names
the stage it belongs to. "Deploy took 100s" is not a result. "npm ci 16.9s,
apt-get 11.9s, build 2.2s, inside a 53.1s critical path" is.

| Topic | Baseline (operator) | This file |
|---|---|---|
| Install, tokens, TLS | [`docs/02-getting-started/`](docs/02-getting-started/install.md) | `--in-container` for tests; installer prints `pae-artisan` |
| MCP | [`docs/04-connecting-your-ai/`](docs/04-connecting-your-ai/your-assistant.md) | `tests/mcp/`; do not invent client UIs |
| Detection / stacks | [`docs/07-supported-projects/`](docs/07-supported-projects/how-detection-works.md) | §6a Railpack; §11 onboarding an app |
| Deploy failures | [`docs/02-getting-started/what-happens.md`](docs/02-getting-started/what-happens.md) | Explainer rules vs DinD proof |
| Telemetry | [`docs/02-getting-started/what-is-collected.md`](docs/02-getting-started/what-is-collected.md) | Field list when changing `DeployReport` |
| Pipeline speed / caches | (none — operator does not measure this) | §1–§10 below |
| Operator base images | [`docs/05-capabilities/base-images.md`](docs/05-capabilities/base-images.md) | §10a: what keeps them, how a deploy finds them |
| REST + MCP behaviour | [`tests/api/README.md`](tests/api/README.md) | §1a: what it covers, what a green run does and does not prove |
| Root broker | [`docs/05-capabilities/security.md`](docs/05-capabilities/security.md) | [`dockerfiles/root-broker/README.md`](dockerfiles/root-broker/README.md), every action in the generated [`ACTIONS.md`](dockerfiles/root-broker/ACTIONS.md) |
| Request flow, edge mode | [`docs/05-capabilities/request-flow.md`](docs/05-capabilities/request-flow.md) | §13: two containers instead of one, and what a webserver change must be checked against |

> **Adding support for a third-party application?** §11 in this file is the
> playbook: detect without paying for a deploy, when an app needs a manifest,
> the failures that actually come up, and what counts as proof. Sections 1–10
> verify the *pipeline*; §11 onboards an *application*.

---

## 1. Unit and integration tests

```bash
cd core
./vendor/bin/phpunit --testsuite Unit          # seconds
./vendor/bin/phpunit --testsuite Integration   # about an hour
./vendor/bin/paratest -p 8 --testsuite Integration   # about ten minutes
```

Both are the gate. `Unit` holds only tests of code (no application, no files written, no processes); everything that boots Laravel, writes a tree or runs a command is in `Integration`. The rule is in [`tests/unit/README.md`](tests/unit/README.md#unit-or-integration).

The PHPUnit tests (Unit, Integration and Feature) live in [`tests/unit/`](tests/unit/README.md); `core/phpunit.xml` points at them.

`composer analyse` (PHPStan level 5 against `core/phpstan-baseline.neon`) and `composer lint` (`pint --test`) must pass too; see [`CONTRIBUTING.md`](CONTRIBUTING.md#static-analysis-and-code-style). Never regenerate the baseline to hide an error your change introduced.

Report a failure as pre-existing **only after proving it** — `git stash`, re-run,
confirm the same tests fail on the baseline, `git stash pop`. Never wave a failure
away as "probably pre-existing".

A recipe change must also keep detection stable. The fastest proof is
differential: extract the pre-change classes into a parallel namespace, run both
over the same fixtures, and diff every field of the returned decision.

---

## 1a. API tests (Playwright, `tests/api/`)

The unit suite above covers the engine's logic in isolation. `tests/api/` drives
a **live engine** over its REST API and its MCP endpoint: it creates real
projects, domains, databases and deploys, and asserts on what comes back.
How to run the suite, and which group does what, is in
[`tests/api/README.md`](tests/api/README.md).

```bash
cd tests/api
bun install
bun run test              # unit tests and the API; application deploys are not run
bun run test:full         # everything in test, plus every application deploy
bun run test:unit         # pure logic, no engine
bun run check             # typecheck + lint + format — run before pushing
```

Three things an agent gets wrong here:

**A green run is not full coverage.** A lot of the suite skips for legitimate
environmental reasons (no firewall on the host, IP management absent, `pae-artisan`
unreachable). Every run now prints what it skipped and why; read that summary
before reporting a result, and quote the skip count alongside the pass count.
`MAX_SKIPPED=<n>` turns the budget into a gate.

**MCP is tested separately from REST, on purpose.** `tools/call` answers HTTP
200 with `result.isError: true` when the tool itself fails, so REST specs
passing says nothing about the MCP surface on top of them. `tests/mcp/` compares
`tools/list` against `core/app/Mcp/tool-names.php` and calls every read-only
tool. **Changing `tool-names.php` or anything under `core/app/Mcp/` means
running `tests/mcp/`.**

**Only the engine host runs the whole thing.** The `cli`,
`webserver-change`, `update`, `engine-cert` and `network-mutation` projects
reconfigure the host, and are excluded from `bun run test`. Naming them in a
result means having run them explicitly. The supported-app deploys are part
of `bun run test:full`.

---

## 2. Deploy tests (DinD)

```bash
php scripts/tools/dind-test/deploy.php <git-url|local-path> [flags]
```

Runs the **real** engine code (`Dind`, `DetectProjectStrategy`,
`FrameworkDockerfile`, `HostCompile`) against a real Docker-in-Docker account.
There is no root broker on the host the tester runs on. `TestSystem` answers
every `pa-root` request with the broker's own action table, run as you
(`dockerfiles/root-broker/local/pa-root-local`, with `PA_ROOT_LOCAL_ROOTS`
pointing the homes, the engine directory and the project caches at the test's
own directories). It plans the request, runs the command the broker would run,
neutralises `chown`, and redirects host paths. A root line inside a script goes
to pa-root-local too.

### What the host has to provide

The tester checks these before it creates anything (`assertPrerequisites()`),
because each one used to surface as a deep exception halfway through creation:

- **Docker with the Sysbox runtime**, and room for the account's inner Docker
  storage (the whole base image catalogue does not fit a 40 GB disk — see
  `--skip-seed`).
- **MySQL on `127.0.0.1:3306`**, database `forge`, user `forge` (the empty
  password `config/database.php` defaults to), carrying the **engine's schema**
  — `Dind\Networking` reads `domains` while it clones. A fresh
  `php artisan migrate` does not get you one on MySQL 8: it stops at
  `2026_09_04_120002_create_backup_items_table` with
  `1071 Specified key was too long` (the `remote_path` varchar(1024) sits in a
  composite unique index), so take the schema from a database the engine has
  already migrated, or shorten that column in your own copy.
- **The tenant network**: `docker network create pash-tenants` (an engine
  install makes it). Account compose files declare it `external`.
- **A world-writable write stage** in the homes root:
  `sudo mkdir -p /home/.panelalpha-write-stage && sudo chmod 1777 /home/.panelalpha-write-stage`.
- **`--real-home` for every DinD deploy**: `ProjectTree::clearContents()` and
  `HostNodeBuild::isSafeProjectDir()` accept only `/home/<user>/project`, so a
  run without it fails in the clone step. Create the account dir first:
  `sudo mkdir -p /home/dind-test-NAME && sudo chown $(id -u):$(id -g) /home/dind-test-NAME`.

### Flags that change what you are measuring

| Flag | Effect | When you need it |
|---|---|---|
| `--real-home` | Account at `/home/<container>` instead of the disk cache dir | **Required** for nginx-static and Nitro-standalone recipes. `HostNodeBuild::isSafeProjectDir()` and `Dind::emptyProjectDir()` accept only `/home/<user>/project`; anywhere else the host compile throws `Refusing host Node build outside ~/project` and that whole code path goes untested |
| `--reuse-container` | Redeploy into the running container | **Required for any warm measurement** — see §4 |
| `--keep-cache` | Keep the host build cache (node_modules/npm/pnpm/yarn/bun) | Measuring host-compile reuse |
| `--name=NAME` | Account name (container is `dind-test-NAME`) | Reusing one prepared `/home` dir for many apps |
| `--timeout=N` | Length of the test-only settle pause before the status check, capped at 5s | Shortening that pause. It does not wait longer for a slow build or app: the build runs under the engine's own limits, and the HTTP check always polls 15 rounds |

Two traps worth knowing before you stage anything: a **cold run wipes the
account directory**, and a **local path is cloned with git, so it deploys
`HEAD`, not your working tree**. Both are covered, with the rest of the
onboarding loop, in §11.

The tester removes **only its own container**, by name (`docker rm -f
dind-test-NAME`). It used to `docker container prune -f`, which is unscoped and
on a host with real hosting accounts deletes every stopped container — including
the shared cache registry. If you are reading an older checkout, check that line
before running it anywhere that matters.

`--real-home` needs the directory to exist and be yours (creating it under
`/home` needs root, once per account name):

```bash
sudo mkdir -p /home/dind-test-NAME && sudo chown $(id -u):$(id -g) /home/dind-test-NAME
```

---

## 3. What the tester reports, and what to copy into a result

Every run ends with a summary. **Report all of it** — strategy, railpack,
mode, build breakdown, phases:

```
  Strategy:  NestJS (nestjs)
  Railpack:  no
  Mode:      cold (fresh container)
  Build:     <n> layer(s), <n> cached, Ns spent building
  Time:      Ns total (create Ns, daemon-wait Ns, daemon-settle (test-only) Ns,
             seed (test-only) Ns, clone/detect Ns, start Ns, settle (test-only) Ns,
             http-check (test-only) Ns, unaccounted Ns)
  Production critical path: ~Ns

  Build steps (inside the account's Docker, slowest first):
      Ns  RUN HUSKY=0 LEFTHOOK=0 CI=1 npm ci --no-audit --no-fund
      Ns  RUN apt-get update && apt-get install -y --no-install-recommends git && ...
      Ns  RUN npm run build
      Ns  RUN node -e '...strip git-hook scripts...'
      Ns  COPY . .
```

### The phases

| Phase | Real deploy cost? | What it is |
|---|---|---|
| `create` | **yes** | Render the account's compose file and `docker compose up` the DinD container |
| `daemon-wait` | **yes** | Inner dockerd becoming reachable |
| `daemon-settle` | no — test only | Fixed 2s margin for a loaded host |
| `seed` | no — **backgrounded in production** | Copies the `ImageCatalog` images into the inner daemon. It dominates wall time; production uses `InnerDocker::seedBaseImagesInBackground()`, which does not block a deploy |
| `clone/detect` | **yes** | Fetch/copy the source, run `DetectProjectStrategy`, write the deploy files |
| `start` | **yes** | Host compile (nginx/Nitro only) + image preload + `compose up` incl. the image build |
| `settle`, `http-check` | no — test only | This script's own verification |

**Production critical path = create + daemon-wait + clone/detect + start.**
Quote that number, not the wall time — the wall time is dominated by seeding
that a real deploy never waits for.

The `Build steps` table breaks `start` down per layer, which is where
`composer install`, `npm ci`, `bundle install` and the framework build become
visible individually. That is the level to optimise at.

---

## 4. Run the battery: global seed once, then every app

```bash
# Phase 0 — GLOBAL SEED. One account, 11 base images. Paid ONCE.
php scripts/tools/dind-test/deploy.php <any-app> --real-home --name=NAME --seed-only

# Then every app deploys into that seeded account:
php scripts/tools/dind-test/deploy.php <app> --real-home --name=NAME --reuse-container            # COLD
php scripts/tools/dind-test/deploy.php <app> --real-home --name=NAME --reuse-container --keep-cache # WARM
```

**Global seed is not a per-deploy cost.** It imports the `ImageCatalog` images
into the account's inner daemon. Production does it in
the background at account creation (`InnerDocker::seedBaseImagesInBackground()`),
so no deploy ever waits on it. Measure it once, report it once, and keep it out
of every app's number.

### Two rules that make shared-account results valid

**Tear down between apps.** All apps in one account build the same
`project-app:latest` under the same compose project. Without a teardown, app N
silently *runs app N-1's image* and reports a meaningless HTTP 200.

```bash
docker exec $C docker compose -f $P/docker-compose.panelalpha.yml down --rmi local -v --remove-orphans
docker exec $C docker rmi -f project-app:latest
```

This removes the image but **not** BuildKit's layer cache, which is what warm
is supposed to measure.

**Host-compile recipes need a fresh account, not a reused one.** For the
nginx-static and Nitro-standalone recipes the build product lives in the
*account* (`~/project/dist`, `~/project/.output`, and the host build cache), not
in a Docker layer. Reusing an account across different apps overlays one app's
`node_modules` onto the next and npm dies with
`Cannot read properties of null (reading 'edgesOut')`. Test `vite`, `cra`,
`angular`, `astro` and `nuxt` **without** `--reuse-container`.

---

## 5. The three caches

Say which one you are measuring.

**1. Shared registry cache** — the prewarmed base images the engine builds and
keeps, served by **two containers over one storage**. `panelalpha-cache-registry`
is the name every account pulls from (`panelalpha-cache-registry:5000`): it runs
`REGISTRY_STORAGE_MAINTENANCE_READONLY` with the storage mounted `:ro` and no
published port, so anything but GET/HEAD answers 405.
`panelalpha-cache-registry-writer` is the one that writes: `network_mode: host`,
listening on the host's `127.0.0.1:5000` only, on no docker network an account is
on. Core pushes and deletes through it (`CacheRegistry::hostArgv()`, a
`host.httpRequest` the root broker runs in the host's netns); `system:image:prewarm` fills it and the
weekly trim removes what no catalogue tag needs. That reader/writer split is
asserted by `tests/unit/Integration/Deploy/Dind/DindImageStoreTest.php::
test_the_registry_accounts_reach_is_read_only_and_the_writer_is_not_theirs`,
and the probe that decides whether either is up (`DindImageStore::REGISTRY_DOWN`)
is the container's inspect on the host daemon's Engine API (`lines.isRunning`), not a request over the network.

**The engine keeps no per-tag cache statistics**, and **Railpack tenants only
read this registry, never write it**: a Railpack build imports the project's
plan cache with `--cache-from` when the host has published one, and passes no
`--cache-to` (see §6a). The registry serves base *images* by tag; a fresh
account showing 0 cached app layers is correct, not a bug.

**2. The account's own BuildKit cache** — inside the account's DinD container.
This is production's warm path.

**3. Host build cache** (`/var/cache/panelalpha/js/<user>`) — node_modules and
package-manager caches for host compiles.

> **The trap:** the tester recreates the container by default, destroying cache
> #2, so running it twice measures cold twice, and reads as "caching does not
> help". Use `--reuse-container`.

---

## 6a. Railpack

> Baseline: [`docs/07-supported-projects/how-detection-works.md`](docs/07-supported-projects/how-detection-works.md).
> This section is what reaches Railpack and how its build runs.

Railpack builds a project only when the request names it: `recipe: railpack` on
a create or deploy, which `application.candidates` offers whenever a toolchain
the engine knows recognises the project (`RuntimeRegistry::anyRecognises()`:
whatever the `<Something>Runtime` classes resolve to, plus
`RuntimeRegistry::RAILPACK_ONLY_MARKERS`, `cmakelists.txt` and `meson.build`).
Detection never picks it. A project no platform manifest claims
(`PlatformSelector::forContext()`) is `fallback` and serves the "Project not
configured" page, and inspect says so with `verdict: placeholder`.

Detection does not pick it because almost nothing that reached it that way ran.
Monitoring, 2026-09-10..11-03: 603 apps deployed as `railpack` (15 more rejected
by hand), one of them served (a Vite single-page app), 584 ended `partial` and 18
`failing`. The rest were libraries, CLIs and editor plugins that built, then
restart-looped or served nothing, each after loading 1.87 GB of Railpack images
into the account (builder 1.67 GB, runtime 150 MB, frontend 46 MB).

Deno (`deno.json`) and Elixir (`mix.exs`) are read by no runtime, so Railpack is
not offered for them either.

### What it does with a project it is asked to build

`railpack info --format json --error-missing-start <dir>` answers what a build
would start without building: `success`, `detectedProviders`,
`plan.deploy.startCommand`. Read `success`, not the exit code (0 even on a
failure in 0.43.0). The account image carries the binary; core does not.

For a library (`lodash/lodash`) Railpack finds `main` and starts it; the process
exits and the container restart-loops. Build success is not the signal there.

A package.json with no start script, no `main` and no root index file
(`airbnb/javascript`, `koajs/examples`) builds an image that starts nothing.
The engine then serves a committed `dist/`, `public/` or `build/` index.html as
a static site (`static`), or a root index.html the project ships (`fallback`).
With neither the deploy fails: `Railpack built the image, but it starts
nothing: package.json has no start script, and no index.html under dist/,
public/, build/ is there to serve instead.` Inspect predicts it as
`verdict: not_deployable`, code `node_nothing_to_start`.

A build that fails ends the deploy `failed` with the build's own reason, first
deploy or redeploy alike: `The Railpack build failed: npm error code E404` and
the lines after it, cut at BuildKit's `#N ERROR:` line
(`FailureOutput::causeLines()`). A failure an explainer rule names, such as a
full disk or a registry limit, is passed to the explainer as the region
instead, which gives its own sentence. A redeploy adds `The running version was
kept.` and leaves the running app alone. Only a project
`RuntimeRegistry::anyRecognises()` says nothing about still gets the
placeholder and `fallback`, because then nothing claimed it at all; it used to
be every failed first build, which finished `partial` with `app.status: live`
and the warning that no recipe recognised it.

### How a Railpack build runs — and what it takes from the registry cache

`RailpackStrategy::build()` runs `railpack prepare . --plan-out <plan>` inside
the account, then `docker buildx build --build-arg BUILDKIT_SYNTAX=<frontend>
-f <plan> --output type=docker,name=<image>`, which the root broker runs as the
account against the account's own daemon (`account-compose.buildPlan`, from
`Shell::execAsUser()`). `RailpackStrategy::buildCommand()` also passes one
`--cache-from` for the project's plan cache when the registry has it:
`ProjectBuildCache::cacheFrom($projectDir, BuildCache::RAILPACK)` asks whether
`buildcache/<host>/<path>:<branch>-f<sha1>` is there and names it
`type=registry,ref=panelalpha-cache-registry:5000/...` if it is. The host fills
that tag (`BuildCacheBuilder::railpack()`, published by
`scripts.publishBuildCache`); a deploy only reads it, and passes no
`--cache-to`, so a tenant's build still writes nothing to the registry (§5).
What is preloaded is the *base images* the plan names:
`RailpackCache::preloadImages()` (the frontend plus
`RailpackPlan::imageRefs()`) is handed to
`InnerDocker::preloadRailpackBaseImages()` after `prepare` writes the plan,
because the builder and runtime tags follow Railpack's own release calendar and
the plan is the only thing that knows which it resolved to.

The build's buildx progress goes to the deploy log, not the tester's stdout.
Read the account's own build result, not a registry log.

---


## 6b. Cache usage — what exists, and how to count it

**The engine tracks nothing.** There are no hit counters, no per-tag metrics, no
cache statistics anywhere in `core/app/`. The only cache signal in the whole
codebase is a shell `echo "node_modules cache hit"` inside the host-compile
script (`HostNodeBuild::innerScript()`), emitted when `node_modules/.pa-lock`
still matches the project's lockfile — and nothing counts or stores it. So "how
often was this cache used" cannot be answered from the product today.

What the shared registry *does* serve is base images by tag, and its access is
observable from the registry container's own log — that is what
`scripts/tools/dind-test/cache-usage.php` reads:

```bash
MARK=$(php scripts/tools/dind-test/cache-usage.php --mark)
php scripts/tools/dind-test/deploy.php <app> --real-home --name=NAME
php scripts/tools/dind-test/cache-usage.php --from=$MARK
```

Distinguish the two columns; conflating them is the easy mistake:

- **MANIFEST READS** — the build asked the registry about a tag. A read means
  "considered", not "used".
- **BLOB PULLS / MB** — cached layer data actually transferred. This is real
  usage. A tag with reads and ~0 MB did nothing for that build.

**Railpack reads its railpack-* row and writes none.** A Railpack build imports
the plan cache with `--cache-from` when the host published it (§6a) and never
exports, so a read carrying real MB is that cache being reused, and a write
inside a deploy window is the host filling it. The report is still useful for
the base-image pulls an account makes when an image is loaded from the registry
(`DindImageStore`), which is the transfer the registry exists for today.

Writes over the whole log are `system:image:prewarm` (and the weekly `--refresh`)
filling the registry from synthetic projects, plus a deploy push of one of our
own images built on demand. **A tenant deploy must not export layers holding
customer source** into a registry every account can read; the reader/writer split
(§5) is what makes that safe — a push is answered 405 on the instance accounts
reach, and only the host-loopback writer accepts it. With `--from`, a non-zero
write count inside a deploy window is therefore a finding to investigate, not
routine warming.

---


## 7. Host gotchas

- **`/tmp` may be a RAM-backed tmpfs.** It often is (`/etc/fstab`).
  A DinD account keeps its entire inner Docker storage — every seeded image and
  build layer — under its account dir, so a tester rooted in `/tmp` writes
  gigabytes into RAM, and a run dies with `no space left on device` while the
  disk still has room. The tester now uses
  `~/.cache/panelalpha-dind-test`; keep it on disk.
- **Sysbox is not the blocker.** `sysbox-runc` is registered and
  `sysbox-{fs,mgr}` run. If a run reports `pa-root: the root broker is not
  reachable`, a request escaped `TestSystem`, usually a `Process` built outside
  `System`. On an install the broker runs in the `root-broker` container and
  enters the host's namespaces for a `--host` request. On the host itself
  there is no broker, and pa-root-local runs the host action's command where
  you are.
- **`/home` is a mount point of its own after an install.**
  `panelalpha-home-mounts.service` (`harden-home-mounts.sh --boot`) self-binds it
  `nosuid,nodev` when it sits on `/`, so `df -P /home` and
  `findmnt --target /home` name `/home`. Quota tools take only a filesystem's
  root mount: `setquota … /home` then fails with `not found or has no quota
  enabled`. `users.setQuota` and `configure-quota.sh` follow the bind to `/`.
  `findmnt -o MAJ:MIN` pads its value unless `-r` is given.
- **`getopt()` stops at the first non-option argument.** `deploy.php` parses
  argv by hand for this reason; before that fix, `deploy.php <path> --timeout=180`
  silently dropped every flag. If you add a flag elsewhere, do not reach for
  `getopt()`.

---

## 8. Stage timings in the product

The breakdown §8 used to ask for now ships. Every deploy records it and the API
returns it, so "which stage regressed" is answerable without re-running
anything.

**API** — `GET /api/projects/{project}/deploy-log` gained a `timings` block:

```json
"timings": {
  "total_seconds": N,
  "phases": [
    {"name": "preparing",       "seconds": N},
    {"name": "cloning",         "seconds": N},
    {"name": "detect",          "seconds": N},
    {"name": "image_transfer", "seconds": N},
    {"name": "build",           "seconds": N},
    {"name": "start_to_answer", "seconds": N}
  ],
  "stages": [
    {"name": "preparing", "started_at": …, "finished_at": …, "seconds": N},
    {"name": "cloning",   "started_at": …, "finished_at": …, "seconds": N},
    {"name": "running",   "started_at": …, "finished_at": …, "seconds": N}
  ],
  "build": {
    "total_seconds": N, "step_count": N, "cacheable_steps": N,
    "cached_steps": N, "cache_hit_ratio": N,
    "slowest": [{"step": "#8", "command": "RUN install-php-extensions imagick",
                 "seconds": N, "cached": false, "cacheable": true}]
  }
}
```

`phases` is the block to read. The three recorded `stages` are kept because the
API has always returned them, but `running` is one blob covering
detection, base images, the build and the app booting — four things with four
different fixes. `phases` splits it using milestones the pipeline already logs
(`Detected project type`, `Loaded base image`, `Starting application`,
`Health check … answered`). See "Reading a run" in §9 for what each means.

Stage durations come from `latest.json` and are always present. The build
breakdown re-reads the whole log — large on a real build — so it
is computed once the deploy has finished, or on demand with `?build_timings=1`.
Polling a running deploy stays cheap.

**CLI** — `php artisan project:deploy:timings <username> [--json]` prints the same thing.

**The number that matters is `cache_hit_ratio`.** A first deploy is 0.0 by
definition. A repeat of the same commit should be 1.0; one that is not has lost
its BuildKit cache, and no total will tell you that — a slow cold build and a
cache regression look identical from the outside. It is `cached_steps /
cacheable_steps`: only Dockerfile instructions after the `FROM` (`[x/y] RUN`,
`COPY`, `ADD`, …) can be cached, so the `FROM` resolution, the Dockerfile read
from stdin, `exporting to image` and the provenance step are listed and timed
but not counted. With no cacheable layer the ratio is null.

`DeployTimings` (`core/app/Lib/Deploy/DeployLog/`) is the whole implementation:
it correlates `#N [x/y] <cmd>` with `#N DONE <s>` / `#N CACHED`, drops BuildKit's
own `internal` bookkeeping steps, keeps the largest of a step's repeated `DONE`
reports, and scores a `CACHED` step as costing zero. Unit tests in
`tests/unit/Unit/Deploy/DeployLog/DeployTimingsTest.php` use real Matomo output.

---

## 9. Validating deploy speed and the caches

```bash
scripts/tools/benchmark-deploys.sh                      # the whole fixture set
scripts/tools/benchmark-deploys.sh --apps benchphp --keep
scripts/tools/benchmark-deploys.sh --json               # for CI
```

> Measuring what an **API client** experiences instead — seven apps across
> three runtimes (PHP 8.1 and 8.3, Node, Python), in four modes that differ by
> one thing each (no prewarm → prewarmed → rebuild → restart), driven over REST
> with a full per-phase breakdown of every run — is
> [`scripts/tools/rest-speed-test.php`](scripts/tools/rest-speed-test.php). Both suites read
> the same `DeployTimings` numbers, so their results compare directly; this
> section is the tool for engine work, that script for answering "how fast is
> this host, from outside". Modes (no prewarm → prewarmed → rebuild → restart)
> differ by one thing each; `--modes=noprewarm` needs `--unprewarm=<ssh target>`
> because removing the host's shared base image is not something the REST API
> can do.

Four fixtures, one per strategy that behaves differently under caching —
`static`, `express`, `compose`, `php` — each deployed three ways:

| Column | What it measures |
|---|---|
| **cold** | first deploy into a fresh account; nothing about this repo is cached |
| **warm** | `users:rebuild --project=…` on the same account — the production cache path |
| **restart** | the engine's own `down()` + `up()` + health probe; no build at all |

`restart` is the engine's restart path, not a bare `docker compose up`. The
engine's is much slower than the latter because it recreates the container and
waits for the inner daemon. Compare it against itself over time, not against
compose.

It exits non-zero when a fixture detects as the wrong strategy, when a deploy
fails, or when the warm rebuild's cache hit ratio falls below `MIN_WARM_RATIO`
(default `0.5`). `static` and `compose` build no image, so they have no layers
and no hit ratio — that is correct, not a cache failure, and the suite does not
flag it.

**Do not measure "warm" by deleting and redeploying the account.** That destroys
cache #2 along with the account and measures cold twice — the trap §5 describes
— and reads as "caching does nothing".

### Reading a run: the phases

Totals tell you a fixture got slower. Phases tell you which part did, and they
are printed under every fixture:

```
<fixture>      php           Ns       Ns       Ns     <n>     <n>  ok (cache <ratio>)
    phase                cold     warm
    preparing              Ns       -s
    cloning                Ns       Ns
    detect                 Ns       Ns
    image_transfer         Ns       -s
    build                  Ns       Ns
    start_to_answer        Ns       Ns
      cold layer  RUN composer install --no-dev --no-interacti     Ns
      warm layer  COPY . .                                          Ns
```

| Phase | Spans | Fixed by |
|---|---|---|
| `preparing` | deploy start → account/container ready | account provisioning |
| `cloning` | `git clone` | repo size, network |
| `detect` | stage `running` → `Detected project type` | detection; effectively free |
| `image_transfer` | first to last `Loaded/Preparing base image` | §10 — and the transfer itself, below |
| `build` | sum of BuildKit layer times, **cached layers count zero** | the recipe's Dockerfile |
| `start_to_answer` | `Starting application` → `Health check … answered`, minus the build | entrypoint, migrations, app boot |

A phase absent from a log is **omitted, not zeroed** — a compose deploy pulls no
base images and builds nothing, and printing `0s` there would read as "instant"
rather than "did not happen". That is why `preparing` shows `-` on a warm
rebuild: a rebuild does not re-provision the account.

`build` is charged from BuildKit's own layer times rather than wall-clock,
because the compose-up window contains both the build and the boot and those are
fixed by different people. `start_to_answer` is that window with the build
subtracted, so the phases never sum past the deploy's total.

**How to read it.** A cold PHP deploy can be dominated by `image_transfer`
rather than the build, and certainly rather than `composer install`: that phase
is loading the shared PHP base *into the account's DinD*, which every new
account pays even when the image is already on the host. A warm rebuild whose
layers, `composer install` included, come back `CACHED` is what a working cache
looks like, and it is why the suite fails a warm rebuild whose hit ratio is low.

`start_to_answer` should barely move between cold and warm: it is the app
booting, not anything the engine caches. A fixture that regresses *there* is an
application problem, not a build one.

### Every step, not just the phases

`artisan project:deploy:timings <user> --timeline` charges every line the pipeline
announces with the time until the next one. Nothing is aggregated away:

```
At    Took  Step
Ns    Ns    Starting stage: preparing
Ns    Ns    Cloning repository <url> (branch: <branch>)
Ns    Ns    Repository cloned
Ns    Ns    Detected project type: PHP
Ns    Ns    Preparing shared PHP base image panelalpha/php:<minor>-cli-bookworm-pa<hash>
Ns    Ns    Detected application port: <port>
Ns    Ns    Using default environment variables (source: none)
Ns    Ns    Loaded base image composer:2 from host cache
Ns    Ns    Starting application (docker compose up -d)
Ns    —     Deploy finished successfully
```

`--timeline` also prints **every** build layer rather than the ten slowest,
because a layer that regressed from 0.1s to 30s does not appear in a top ten
taken from the run before it regressed.

**Read the label as "time from this milestone to the next", not "time this step
took".** Work is charged to the last thing announced before it, so time charged
to *"Using default environment variables"* above is really the
`composer:2` transfer that finishes on the following line. Fixing that means
logging around the work rather than after it; until then the timeline tells you
*when* the time went, and the phase and layer views tell you *to what*.

`dim` lines are excluded — they are the raw output of whatever is running and
number in the thousands. Only `info`/`ok`/`warn`/`error` are milestones.

### What `docker compose up` is doing

A long `Starting application (docker compose up -d)` sounds like
orchestration. It is not. Compose announces `<Kind> <name> <Verb>` around
everything it does, and pairing the verbs gives:

```
What docker compose did:
  Image project-app        building     Ns
  Container project-app-1  starting     Ns
  Network project_default  creating     Ns
  Container project-app-1  creating     Ns
```

**Nearly all of it is the image build.** Creating the network and the
container, and starting it, is negligible. If a compose-up looks slow, it is
the build inside it — go to the layer table, not to Compose.

`Running` is not an action: Compose prints it for a container it did not have to
touch, and it is skipped. A `Starting` with no `Started` is skipped too — the
container never came up, and inventing a duration for it would hide the failure.

The layer table is where the build time resolves:

```
#8    Ns  RUN install-php-extensions imagick
#19   Ns  exporting to image                  ← writing + unpacking the image
#14   Ns  RUN composer install --no-dev --no-interaction --no-scripts
#15   Ns  COPY . .
```

`exporting to image` has no `[stage x/y]` descriptor; it still counts as
`build`, not as the app's boot. Writing and unpacking a large image is not
bookkeeping. Any BuildKit step is counted, bracketed or not; only `[internal]`
ones are dropped.

### Transferring base images: registries only, and what baking costs

There is no `docker save | docker load` any more: it copied incomplete
containerd-store images without complaint. `DindImageStore::seedCommand()`
is the whole ladder, used by `ensure()` and the parallel compose seed alike:
account already has it → `panelalpha-cache-registry` → then, for **our** images
only, the host that built it (push, then pull); for public images, the image's
own registry (Docker Hub through `panelalpha-registry-proxy`). A public image is
never taken from the host's copy, and the host no longer pulls anything on a
deploy's behalf. So cache-registry holds the prewarmed catalogue, which prewarm
keeps, plus our images built on demand by a deploy, which the weekly trim
removes.

**Our PHP bases come from ghcr.io before they are compiled.** Where the ladder
needs the host to build one of the catalogue's built entries,
`DindImageStore::hostBuildCommand()` first pulls
`<DEPLOY_BASE_IMAGE_REGISTRY>/php:<tag>` (default `ghcr.io/panelalpha`) and keeps
it only when its `panelalpha.dockerfile.sha256` label equals
`PublishedBaseImage::dockerfileSha()` of the Dockerfile this engine renders; any
other copy is removed and the host builds. `--refresh` takes the same pull, so a
host follows the weekly republish. PanelAlpha's release tooling, outside this
repository, publishes them from an engine checkout. A host-side pull, not the account's: one per host, and nothing
on the ladder below the host changes.

**Check the registry through the daemon, never over the network.** The probe is
the container's inspect, which the root broker asks the host's daemon for. A `curl 127.0.0.1:5000` run by
`System::exec()` inside the core container hits core's own loopback, fails on
every real install, and sends nothing to the registry; the dind-test harness
runs on the host and cannot catch that.

**The two ends address it differently and must.** The host pushes to
`127.0.0.1:5000`; the account pulls `panelalpha-cache-registry:5000`.
`panelalpha-cache-registry` is a name on the engine's docker network and the
host is not on that network, so pushing to it there resolves against the host's
own DNS, misses, and falls back to HTTPS against a plain-HTTP registry. That was
the code for a long time: the push failed every time, the `||` guard caught it,
and every transfer silently took `save | load` while the registry sat there
looking installed. Loopback needs no daemon config — docker treats 127.0.0.0/8
as insecure by default.

It is a required compose service, behind no profile: a PHP base exists on no
public registry, so without `cache-registry` it has no way into an account.

**Two containers, one storage.** Every account reaches `panelalpha-cache-registry`
and pulls from it by tag, so it runs read-only (`maintenance.readonly`, storage
mounted `:ro`): anything but GET/HEAD answers 405. The host pushes to
`panelalpha-cache-registry-writer`, core deletes tags there, and garbage-collect
runs inside it. The writer runs with `network_mode: host` and listens on the
host's `127.0.0.1:5000` only (debug listener off), so no account can resolve or
route to it, guard or no guard: accounts older than the egress guard have none,
and a tenant can remove its own. Core reaches it through the root broker, which
enters only the host's network namespace for it (`CacheRegistry::hostArgv()`). To verify it with throwaway
copies: `docker push` to the writer, then `docker pull` from the read-only one
works; a push, manifest PUT or DELETE against the read-only one is 405; a tag
deleted and collected on the writer is 404 on the reader at once (the
descriptor cache is off on both).

The registry is not about compression — the wire is loopback. It is that
`docker save` streams every layer whatever the target holds, while `docker pull`
asks what is missing, and pulls compressed blobs. So the gain depends on layer
overlap: a plain base and its imagick variant of the *same minor* differ by one
layer, while two different PHP minors share only the Debian base, and the PHP
build and the extension layers are unique to each.

`system:image:prewarm` fills the registry: after warming the host it pushes
every catalogue image the host holds. The weekly schedule runs it with
`--refresh`, which also rebuilds (`docker build --pull`) and re-pulls what is
already there, strictly one image at a time, so nothing in the registry is more
than a week old. Accounts that already hold an image keep it; only new pulls see
the refresh. It then removes every registry tag outside the catalogue (never
one sharing a digest with a kept tag) and runs `garbage-collect
--delete-untagged`, which also frees the layers a refresh left under a
re-pushed tag. Both hold `/run/panelalpha/cache-registry.lock` (the root
broker's, shared with core) exclusive; every deploy-time push holds it shared, because a GC during an
upload deletes that upload's layers. `--runtimes=` skips the trim, since a
subset of the catalogue would delete the rest, and so does a run without
`--refresh`, such as the one an install or an update starts: it would delete
every image deploys pushed.

On registry 3.1.1, `garbage-collect --delete-untagged` keeps an OCI index's
platform manifest and attestation, and the image still pulls and runs. The
anonymous Docker Hub limit is **100 per hour per egress IP**
(`ratelimit-limit: 100;w=3600`), shared by every machine behind the same NAT,
when registry-proxy has no credentials, and test deploys can exhaust it. So the
pull planner must not size items with `docker.inspectManifest`, which asks the
image's own registry anonymously (the broker's own registry client), around the
host daemon's mirror. It asks cache-registry, then registry-proxy
(`RegistryImageConfig::downloadBytes()`), and falls back to
`docker.inspectManifest` only for what neither answers, such as an uncached
ghcr.io image.

#### Baking extensions into the base is not free

What comes off the build goes onto `image_transfer`. Every extension baked in
makes the image bigger, and **every account pays that size**, while the compile
it replaces was paid once per account too. Baking only wins once the transfer
stops scaling with image size — which means overlapping layers, which means the
account already had a related base.

#### Why seeding PHP bases into every account is the wrong fix

The obvious next move is to add `panelalpha/php:*` to `AccountSeedPlan` so
`seedBaseImagesInBackground()` loads it at account creation, off the deploy's
critical path. **Do not.** It backfires three ways:

- **The head start is shorter than the transfer.** The seed fires at container
  creation and the base is needed after `preparing` + `cloning` + `detect`; a
  PHP base transfer does not fit inside that window.
- **It would collide with itself.** If the background seed is still loading when
  the deploy calls `ensurePhpBaseImage()`, `hasImage()` is false and the deploy
  starts *its own* transfer of the same image into the same account. Two
  concurrent loads of the same image are slower than one.
- **Disk multiplies by account.** Each DinD keeps its own store under
  `/home/<user>/docker`, so a base seeded into every account is stored once per
  account.

`ImageCatalog::SCOPE_RECIPE` exists for on-demand preloading and currently has
no consumer, so adding entries there would be inert rather than harmful — but it
would not help either.

**What would actually help**, in rough order of value: stop each account keeping
a private copy of a shared base (an architectural change to DinD storage, not a
tuning knob); or keep the base small and accept the compile, since the compile
and the transfer it would replace are close to a wash.

### What `image_transfer` is, and is not

It is **not** pulling base images from Docker Hub. A PHP app builds `FROM
panelalpha/php:<minor>-cli-bookworm-pa<hash>` — our image, with the standard
extension set already baked in. Nothing on the PHP path pulls a stock `php:`
image at deploy time.

The phase is the cost of getting that image into the account's own Docker
daemon. Each DinD account has an isolated image store, so a fresh account holds
nothing and the engine pulls into it: `DindImageStore::seedCommand()` is the
ladder, and a PHP base is served by its first rung,
`panelalpha-cache-registry` — the PHP base itself, and `composer:2` (needed by
the `COPY --from=composer:2` in the generated Dockerfile). Nothing is copied
across the boundary: the account's own daemon fetches compressed layers over
the engine's docker network and unpacks them into its store.

On a cold PHP deploy it can be the largest phase, larger than the build itself.
Every new account pays it, however many accounts received the same bytes before.

`composer install` is routinely blamed and is routinely not the problem;
compiling PHP extensions is. An app that needs an extension outside the plain
base (Matomo's `imagick`) needs the `-x…` extras variant too: the plain base
alone leaves that extension compiling on every deploy.

---

## 10. Host gotchas — the shared PHP base image

`InnerDocker::ensurePhpBaseImage()` builds `panelalpha/php:<php>-pa<hash>` **on
the host**, once, and loads it into each account, so no account compiles the
standard extension set. When it is missing every PHP deploy pays for `apt-get`
and `install-php-extensions` itself, and the only trace is one line:

```
Building shared PHP base image panelalpha/php:8.1-cli-bookworm-pab1ff14ca in the background
```

`runHostCommandInBackground()` never checks the result, so a build that dies
leaves that message and nothing else. Check for the image itself:

```bash
docker images | grep panelalpha/php     # empty means every PHP deploy is paying full price
```

Where it had never built, the cause was that **host `docker build` had no
network at all**:

```
iptables -P FORWARD DROP
  ACCEPT rules for br-<compose bridge> only, none for docker0
nat POSTROUTING: MASQUERADE for 172.25.0.0/24 only, none for 172.20.0.0/16
```

Builds attach to `docker0` (172.20.0.1), so every packet was dropped and apt
reported `Temporary failure resolving 'deb.debian.org'` — which reads as DNS and
is not. `docker run` was unaffected: those containers use the compose bridge,
which has both rules. Fix:

```bash
iptables -I FORWARD -i docker0 ! -o docker0 -j ACCEPT
iptables -I FORWARD -o docker0 -m conntrack --ctstate RELATED,ESTABLISHED -j ACCEPT
iptables -t nat -A POSTROUTING -s 172.20.0.0/16 ! -o docker0 -j MASQUERADE
```

These are not persisted across a reboot, and CSF (since replaced by ufw) is the likely
reason Docker's own rules went missing.

---

## 10a. Operator base images

`operator_images` rows (`OperatorImage`) are base images an operator keeps in
`panelalpha-cache-registry` for every project. They are managed by
`OperatorImages` (API `/system/images`, `pae system:image:*`, the weekly
`--refresh`) and live through four paths that each read `OperatorImage::refs()`:

- `PrewarmImages::trimRegistry()` keeps them. It **deletes nothing** when the
  table cannot be read: a keep list missing the operator's rows would wipe them.
- `PruneHostImages` protects them the same way, and fails closed too.
- `ImageSeeding::preloadOperatorBases()` runs inside `preloadComposeImages()`:
  it reads the `FROM` lines of every build service (`OperatorBaseImages`) and
  fetches the matching ones with `operatorSeedCommand()`, cache registry first
  even when the account has a copy, so a refresh reaches the next deploy.
  BuildKit then resolves `FROM` from the account's daemon, the same way
  generated Dockerfiles build `FROM panelalpha/php:…`. Only literal names match.
- A `build` image is built from its Dockerfile alone, with no context, on purpose:
  over the API a context path would put host files into an image every tenant
  can pull. Do not add one.

Names are the security boundary, since the seeding ladder asks the cache
registry before Docker Hub. `OperatorImageRef` refuses our registries,
`panelalpha/`, Railpack and any repository `images.yaml` names;
`OperatorImages` refuses a `build`/`local` name Docker Hub publishes
(`PublicImageLookup`, through registry-proxy) or one that carries a registry host.

Proof a deploy used one is the deploy-log line `Pulled base image <ref> from
the cache registry` and, in the registry log, GETs for that repository inside
the deploy window (§6b's `cache-usage.php`).

## 11. Onboarding a third-party application

> Baseline: [`docs/07-supported-projects/`](docs/07-supported-projects/how-detection-works.md)
> is what an operator needs. This section is the agent playbook for taking a
> GitHub URL to a working deploy and a (maybe new) YAML manifest.

Every claim is a measurement. "It deploys" is not a result. "HTTP 200,
`<title>Login - Adminer</title>`, 24 packages in `/app/vendor`" is.

### The loop

```bash
# 1. Look at the repository before touching the engine.
git clone --depth 1 <url> /tmp/app && ls -A /tmp/app

# 2. Ask the engine what it thinks this is — seconds, no container.
php scratch/detect.php /tmp/app

# 3. Deploy it for real.
php scripts/tools/dind-test/deploy.php <src> --name=<app> --real-home --reuse-container

# 4. Verify the app, not the status code.
docker exec dind-test-<app> curl -sSL -o /tmp/o.html -w '%{http_code}\n' http://127.0.0.1:8000/
```

Iterate on step 2 until detection is right, *then* pay for step 3.

### Detect without deploying

Detection is pure and needs no container. A detect run takes seconds; a deploy
takes minutes:

```php
<?php // scratch/detect.php
$core = '/path/to/engine/core';
require $core.'/vendor/autoload.php';
$app = require $core.'/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$r = \App\Lib\Deploy\DetectProjectStrategy::detect($argv[1]);
foreach (['strategy','label','app_root','image','database','port_hint'] as $k) {
    printf("%-12s %s\n", $k, is_scalar($r[$k] ?? null) ? (string)($r[$k] ?? '') : json_encode($r[$k] ?? null));
}
echo "toolchain    ".json_encode($r['toolchain'] ?? null)."\n";
echo "start_cmd    ".($r['start_command'] ?? '')."\n";
```

`toolchain` is the important line: version **and the file it was read from**.
If that says something you did not expect, stop and fix detection before
deploying.

### Read the repository first

Six questions, from `ls -A` and the manifests:

| Question | How to tell | What it decides |
|---|---|---|
| Where is the application? | Root `composer.json` / `package.json`, or a subdirectory? | `app_root` |
| What is the entry point? | `index.php` at the root? in `public/`? none? | serve command `PA_DOCROOT` |
| Does it need a database? | no `.env`, no bundled compose, installer with a DB step | `database: mysql` |
| Does it need a build? | `.scss`/`.ts`, a `build` script, a `Makefile` | a `build`-stage command |
| Does it hold state on disk? | flat-file storage, uploads, generated config | there is **no** persist key; redeploy wipes `/app` |
| Does it derive a secret from its own path? | `realpath(`, `__DIR__`, `getcwd()`, `DOCUMENT_ROOT` near `salt`/`key`/`secret`/`session_name` | every account's checkout is `/app`, so that secret is the same on every tenant: use `PA_INSTANCE_SECRET` instead |

A root `docker-compose.yml` is often a *developer environment*, not a
deployment. Compose has priority 980, so it wins by default. Read it first.

### Does it need a manifest?

Try the generic platform first. DokuWiki needs none: root `composer.json`,
`index.php` at the root, no database.

Write a manifest when the generic platform gets something *wrong*: document
root not `/app` or `/app/public`; entry point must be built first; config must
be written from account credentials; app in a subdirectory; needs a database
and cannot ask. Copy the closest shipped YAML (`matomo.yaml`, `adminer.yaml`,
`phpbb.yaml`).

`detect` paths stay relative to the **repository** root. Everything after
detection resolves inside `app_root`. The subtree is copied **as** `/app`.

Ask which of the two the repository means: *where the application is built* is
`app_root`; *what is on the web* is `PA_DOCROOT`. OpenCart is the latter
(`PA_DOCROOT=/app/upload` with Composer still at the repo root).

### Failures that actually come up

| Symptom | Cause / fix |
|---|---|
| `Strategy: fallback` on an obviously-PHP repo | no root `composer.json`, so no PHP recipe claims it. Set `app_root`. |
| `Runtime 'php' is required but could not be resolved` | `PhpRuntime::resolve()` reads `composer.json` at the context root. Set `app_root` (prefer that over pinning `image:`). |
| `PHP strategy selected but composer.json is missing` | same, after clone. Skipped when `namedByItsOwnManifest()` — osTicket has no Composer on purpose. |
| `Strategy: fallback` on a PHP app without Composer | `php.yaml` matches on `composer.json`. Own `detect` rules + maybe `image: php:8.3-apache-bookworm`. |
| HTTP 200 that is not the app | Easy!Appointments without `config.php`; Adminer without `compile.php`. Assert on `<title>` and bytes, never status alone. |
| Repo `Dockerfile` / compose is not a deployment | `dockerfile` is 970, compose is 980. OpenCart's Dockerfile does not build the checkout. Outrank only with the reason in the manifest. |
| Compose sidecars / `profiles:` / bind mounts | Probe skips profiled services; `./subdir` bind on a build service is a workstation file; `database:` beats a workstation datastore. |
| `JavaScript heap out of memory` in host compile | the container gets `DEPLOY_BUILD_MEMORY` (8 GB, held to half the RAM; the log's `Host build container memory` line), Node 70% of it. If that is not enough, measure **without** the engine and report the number. |
| `ResourceExhausted` / exit 137 in an image build | the account's BuildKit steps run under `/sys/fs/cgroup/docker/buildkit`, capped at the same figure held to the project's limit (`Image build memory` line). Prove it from the host: `memory.max` up the step's `/proc/<pid>/cgroup` chain, and `/proc/<pid>/oom_score_adj` is 1000 while the engine builds. |
| `requires ext-… missing` | `PhpExtensions::BUNDLED` must match `docker run --rm php:8.3-apache-bookworm php -m`. Do not remember. |
| `file_put_contents` during composer | plugins running before the tree is copied. Host build uses `--no-plugins` then a second install. |
| Data disappears on redeploy | no persist key. Flag ephemeral, or copy Matomo's `restore-config` on `stage: upgrade`. |
| `database: mysql` PDOException locally | expected: panel MySQL is not in the DinD harness. Prove the rest, then confirm `database:` on a real install. |

Never put a JS command in a `runtime: php` manifest. PHP frontends compile on
the host via `HostCompile::runForPhp()`. Optional build commands are
`optional: true`; unmarked failures abort, on purpose (Adminer's `compile.php`).

If a frontend build fails, prove it **outside** the engine (`docker run … npm
install && npx gulp build`) before blaming the recipe.

### What counts as "it works"

1. Container running and HTTP < 400. **Weak.**
2. The app's own `<title>` and a plausible response size.
3. **Installer driven to completion**, schema/admin page confirmed. This is the
   bar for Supported.
4. Redeploy and confirm what survives.

Record the command that produced the verdict.

### Before you ship the manifest

A recipe for one repository (`<host>/<owner>/<repo>/panelalpha.yaml` and what sits beside it) is not shipped in
this repository: open it in panelalpha/panelalpha-engine-recipes (GitLab, merged into `master`, synced to GitHub),
which engines download at install, at update and daily. The engine ships none: `core/resources/sources/` holds only
`_schema.json`. To try one on a test engine before it is merged, put it under
`/var/www/html/storage/recipes/local/<host>/<owner>/<repo>/` in core: the operator's own recipes win over the
downloaded ones ([docs](docs/07-supported-projects/app-recipes.md)).


```bash
cd core
./vendor/bin/phpunit --filter Platform
./vendor/bin/phpunit --testsuite Unit
./vendor/bin/phpunit --testsuite Integration
```

`ShippedManifestsTest` enforces unique priorities. A duplicate `priority` fails
as `Failed asserting that 31 is identical to 32`. Prove pre-existing failures
the way §1 requires. Then re-deploy **one app that already worked** — the PHP
template is shared.

Worked examples in the tree: `php.yaml` (DokuWiki), `matomo.yaml` (database +
restore-config), `adminer.yaml` (build produces the entry point), `phpbb.yaml`
(`app_root`), `opencart.yaml` (docroot below repo, outranks Dockerfile),
`osticket.yaml` (PHP, no Composer).

---

## 12. Engine images and their tags

`engine-core` is core: its code and its runtime packages (`composer install --no-dev`, an optimised autoloader,
package discovery) are built into it from `./core`, a named build context (`additional_contexts` in
`docker-compose.yml-core-image`, `COPY --from=core` in `dockerfiles/Dockerfile-core`, `core/.dockerignore` for what
stays out). An install or update runs no composer and takes nothing from the host's `core/`; a core change reaches a
host only as a new image. Measured with rootless Docker on a workstation: `composer install` 13.6s inside a cold build,
a rebuild after a code-only change 15s, and the code and packages add 176 MB to the image. Build it with compose
(`docker compose build core`): a plain `docker build dockerfiles/` has no `core` context and fails at `COPY --from=core`.

The images are built once, by the release, and every host pulls them. A host builds one only when no published image
matches, such as a commit no release published. `php_nginx_prod`, engine-core, is the Dockerfile's last stage, so a
build that names no target never gets the dev stage's xdebug.

`CORE_CODE` in `.env` picks core's image: `docker-compose.yml`'s `core` extends `docker-compose.yml-core-${CORE_CODE}`,
which holds its `image` and `build`, so every `docker compose -f docker-compose.yml` (the installer, `webserver.sh`, the
root broker) keeps the choice. Unset or `image`, it is engine-core. `source` (the installer's `--from-source` and
`bootstrap-from-source.sh` set it) is `engine-core-dev`: stage `php_nginx_dev`, the same runtime with xdebug in coverage
mode (`XDEBUG_MODE` in core's environment overrides it) and composer, and no code of core's. `./core` is mounted over
`/var/www/html`, so an edit is live on the next request, and `core/vendor` is installed with the dev packages on every
installer or bootstrap run. Its hash covers `Dockerfile-core` alone, so a `git pull` of core's code rebuilds nothing,
and a host pulls the release's dev image until the Dockerfile changes. A fresh `--from-source` install prepares images
with `CORE_CODE=source` exported (`prepare_engine_images`), as its `.env` is written later. The release publishes both:
`docker compose build core` and again with `CORE_CODE=source`.

The root broker's code with its client (`./dockerfiles/root-broker`, read-only at `/usr/local/lib/panelalpha` in
`core` and `root-broker`) is still mounted from the tree the installer fetched, so a change to it needs no image build.

Every image a compose file builds is tagged with the engine version, `ghcr.io/panelalpha/<image>:v<version>` with the
version from `core/config/system.php`; `tests/scripts/engine-image-tags.test.sh` fails a tag that differs, so a
version bump moves every tag. Each Dockerfile ends with `ARG PANELALPHA_SOURCES=` and the label
`panelalpha.sources.sha256`, the hash of its build inputs (`engine_image_sources` in `scripts/installer.sh`): the
Dockerfile, the context files its `COPY` and `ADD` read, and for a named context the files its `COPY --from=<name>`
lines read there, less what that directory's `.dockerignore` leaves out (`engine_context_files` reads plain paths, `*`,
`?`, `**` and `!`). Keep `core/.dockerignore` to those, or the hash and the build disagree on what core is.

An update (`prepare_engine_images`) and a source deploy (`ensure_engine_images`) treat every built image the same way:

| Registry has `:v<version>` from | Host has it from these sources | What happens |
|---|---|---|
| these sources | either | pulled, so a rebuild of the same sources (newer base layers) reaches the host |
| other sources (a develop host before the release) | yes | kept |
| other sources | no | built here |
| unknown (no buildx, registry out of reach) | no | pulled, then built if it still does not match |

The registry is asked about every image at once and every image to pull is pulled in one `compose pull`, which pulls
them concurrently (`ensure_engine_images_at_once`); keeping, re-tagging and building stay one image at a time. Before
building, another tag of the same repository built from the same sources, such as the previous release's
dated tag, is re-tagged instead. The images are published from PanelAlpha's release tooling when the engine is
tagged; until a version is published, hosts build its images.

## 13. Edge mode: the customer's webserver on 80/443

`proxy_server` is settable (`ProxyServer`): nginx-proxy, or apache/nginx/litespeed/openlitespeed
at the edge. **The two modes use different containers**, and a change to either is not verified
until it is checked in both.

| | front on 80/443 | inner server | who serves PHP sites |
|---|---|---|---|
| `nginx-proxy` (default) | `sites-http` = app-nginx | `sites-backend` on 127.0.0.1:8098 when `php_webserver` is shared | the PHP webserver |
| edge server | `sites-http` = that server's image | `sites-proxy` = app-nginx on 127.0.0.1:8099 (internal) | the edge server itself |

- **Host state, three links** in the engine dir: `docker-compose.yml-webserver` (the front),
  `docker-compose.yml-php-server` (the shared PHP server, `-account` for none) and
  `docker-compose.yml-proxy-internal` (`-none`, or `-nginx-proxy` in edge mode). **That third
  link is the statement of edge mode**: `Webserver::isEdge()` reads it, never the front's name, so
  a 1.x engine fronted by apache is not mistaken for it.
- **The internal nginx-proxy renders into the same `webserver-config/nginx-proxy` directory** as
  the front does, one mode at a time: `NginxProxy::internal()` moves its 80/443 listeners to one
  plain loopback listener and leaves `:8443`, projects' extra HTTPS ports and `stream {}` on the
  host. It renders **no vhost for a PHP site**: that site is the edge's own.
- **An edge vhost for a Docker project is one generic location** (`templates/edge/`), never a
  per-path list. What makes the upgrade generic is easy to lose: Apache needs
  `upgrade=websocket` (2.4.47+), nginx `proxy_http_version 1.1` plus the `Upgrade`/`Connection`
  pair, and (Open)LiteSpeed both `context /` **and** `websocket /`. Dropped, the failure is a
  silent 404 from the app, not an error.
- **Two traps that cost a live test each, both about ports and stacks**, not about vhosts:
  - **The two servers cannot both be up.** The internal nginx-proxy keeps `:8443`, projects'
    extra ports and `stream {}` while the edge holds 80/443, and the front wants all of them
    back, so a switch stops one before it starts the other. It cannot "start the new one first".
    A container of the mode being left is removed **by its service label**: once the host-state
    link names the empty variant, `docker compose rm` refuses the service and the container
    keeps its ports.
  - **`php_webserver` changes with the mode, so the accounts' PHP stack changes.** An edge
    apache or nginx talks FastCGI to the account's php-fpm, an edge LiteSpeed pair to lsphp;
    `account` is Apache plus php-fpm inside the container. A switch that skips `users:rebuild
    --all` leaves the edge's vhost pointing at a port nothing listens on (a 502/503), so the
    switch rebuilds the projects after the front is up.
- **The `*.panelalpha.online` relay connects to the origin without SNI** (HTTP/1.1, `Host: <name>`), so
  its handshake gets the default vhost of `:443` and the Host header another. Apache 2.4.64+ answers that
  with 421 under its default `SSLVHostSNIPolicy secure` when the two certificates differ; the main template
  sets `authonly`. Reproduce it without the relay: `curl -k https://<server IP>/ -H 'Host: <name>'`
  (an IP URL sends no SNI).
- **LiteSpeed Enterprise's stock `httpd_config.xml` has no `<extProcessorList>`**, so the proxy
  handler an internal-mode vhost names must be added with the list created when it is missing;
  else every context answers 403 and the vhost looks correct.
- **The switch** is `webserver.sh --proxy-server`: it renders both sides first (`system:webserver:render`,
  no reload, no project rebuild), swaps the front, then rebuilds every project on the PHP stack
  the mode implies and checks that 80/443 answer. A test of the ordering or the rollback belongs
  in `tests/scripts/webserver-proxy-server.test.sh`; the renderings in
  `tests/unit/Integration/System/Webserver/EdgeProxyServerTest.php`. Changing vhost rendering
  means running both modes; changing the broker's service table means the broker tests too.
