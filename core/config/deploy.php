<?php

return [
    /*
     * The Docker network host build containers run on. The engine
     * creates it and scripts/build-network-firewall.sh lets it reach the
     * internet only -- not the engine API, the host, its private network or
     * 169.254.169.254. Empty runs builds on Docker's default bridge as before,
     * for a host whose registries or proxy sit on a private address.
     */
    'build_network' => env('DEPLOY_BUILD_NETWORK', 'panelalpha-build'),

    /*
     * Memory a host build container may use, or empty to size it from the host.
     *
     * Empty (the default) gives it 8g. Set or not, it never gets more than half
     * the host's RAM, nor the host's RAM less engine_memory below.
     * Builds run one at a time (HostBuildSlot).
     *
     * Accepts a Docker size string: 512m, 2g, 4096m. An unparseable value
     * falls back to the host-derived default rather than failing every deploy.
     */
    'build_memory' => env('DEPLOY_BUILD_MEMORY', ''),

    /*
     * MB of the host's RAM kept for the engine. No project may have a
     * memory_limit above the host's RAM less this. Empty: 512.
     */
    'engine_memory' => env('DEPLOY_ENGINE_MEMORY', ''),

    /*
     * The memory_limit a project is created with when none is given, in MB.
     * Empty: the most a project may have, the host's RAM less engine_memory.
     */
    'project_memory_default' => env('DEPLOY_PROJECT_MEMORY_DEFAULT', ''),

    /*
     * Seconds a streamed deploy step may go without printing anything before
     * it is killed and the deploy fails as `build-stalled`. Deploys share one
     * worker, so a hung step blocks every account. 0 turns the watchdog off.
     */
    'step_idle_timeout' => (int) env('DEPLOY_STEP_IDLE_TIMEOUT', 900),

    /*
     * How many PHP hosting projects a webserver switch rebuilds at a time
     * (`project:rebuild --webserver-switch`). Each site is down until its own
     * project is on the new stack; 1 rebuilds them one after another. A switch
     * to litespeed or openlitespeed always rebuilds one at a time: they keep
     * the account addresses they resolved at start.
     */
    'webserver_switch_concurrency' => (int) env('DEPLOY_WEBSERVER_SWITCH_CONCURRENCY', 4),

    /*
     * Catalogue ids the host prewarms (`php:8.3`, `php:8.3+mongodb`, `composer`);
     * empty warms nothing. Budget and reserve override images.yaml's `host`
     * block. `pae configure prewarm` and the API store them in the database,
     * which wins over these: {@see \App\Lib\Deploy\CacheManager\PrewarmSettings}.
     */
    'prewarm_images' => env('DEPLOY_PREWARM_IMAGES', ''),
    'prewarm_budget' => env('DEPLOY_PREWARM_BUDGET', ''),
    'prewarm_reserve' => env('DEPLOY_PREWARM_RESERVE', ''),

    /*
     * Where PanelAlpha publishes our base images. A host keeps
     * a pulled one only when built from the same Dockerfile; empty or `none` compiles.
     */
    'base_image_registry' => env('DEPLOY_BASE_IMAGE_REGISTRY', 'ghcr.io/panelalpha'),

    /*
     * Seconds the deploy's `git clone` may take before it is stopped and the
     * deploy fails as `clone-timed-out`. Raise it for very large repositories
     * on a slow link.
     */
    'clone_timeout' => (int) env('DEPLOY_CLONE_TIMEOUT', 600),

    /*
     * Deploy logs kept per project, newest first: the history GET
     * /projects/{username}/deploys lists. Older logs are deleted when a
     * deploy starts. At least 1.
     */
    'log_keep' => (int) env('DEPLOY_LOG_KEEP', 10),

    /*
     * Free disk the engine host must have for a deploy to start, checked on
     * the Docker root and /home. Below it the deploy is refused with that
     * reason instead of failing later on ENOSPC. A size (3G, 512M); 0 or `off`
     * turns the check off. See App\System\Project\Dind\HostDiskGuard.
     */
    'host_min_free' => env('DEPLOY_HOST_MIN_FREE', '3G'),

    /*
     * `system:image:prune` (once a day, retried hourly past a deploy) removes deploy base images from the host
     * that were not pulled, built or named by a deploy for this long. The
     * prewarm catalogue and images a container uses are always kept. A
     * duration (3d, 72h); `off` stops the image half of the prune.
     */
    'host_image_retention' => env('DEPLOY_HOST_IMAGE_RETENTION', '3d'),

    /*
     * The same prune drops host build cache unused for this long; `off` keeps
     * it for the weekly `system:image:prewarm` to clear.
     */
    'host_build_cache_retention' => env('DEPLOY_HOST_BUILD_CACHE_RETENTION', '24h'),

    /*
     * `system:disk:guard` (every five minutes) trims host build cache over
     * this size, oldest first, as BuildKit measures it (shared layers once, so
     * `buildx du` can read higher). A size (10G); `off` leaves it uncapped.
     */
    'host_build_cache_max' => env('DEPLOY_HOST_BUILD_CACHE_MAX', '10G'),

    /*
     * Each container project builds in its own Docker, whose build cache lives
     * under /home. After a deploy that serves, the project keeps this much of
     * it, the most recently used (what its next build reuses); a deploy that
     * would be refused for host disk first prunes every project's cache down
     * to it, then whole. A size (2G); `off` keeps it all.
     * See App\System\Project\Dind\ProjectBuildCaches.
     */
    'project_build_cache_max' => env('DEPLOY_PROJECT_BUILD_CACHE_MAX', '2G'),

    /*
     * Free space the same guard keeps on the Docker root and /home: a share
     * of the filesystem (15%) or a size (20G). Below it the guard prunes build
     * cache and then base images unused for 6h, then 3h, 1.5h and so on until
     * this much is free or only images in use are left. `off` stops that half.
     */
    'disk_pressure_free' => env('DEPLOY_DISK_PRESSURE_FREE', '15%'),

    /*
     * Seconds a worker project's process must stay running, with no restart,
     * before its deploy succeeds. A worker answers nothing on HTTP, so this
     * settle window is its only health gate.
     */
    'worker_settle_seconds' => (int) env('DEPLOY_WORKER_SETTLE_SECONDS', 30),

    /*
     * App recipes downloaded from a Git repository: the engine ships none. `recipes:update` runs at install, at every
     * engine update and once a day; the operator's own in storage/recipes/local/ win over the downloaded ones.
     * `pae configure recipes` and PUT /api/system/recipes store download, source and branch in the engine database
     * instead, where they win over these.
     */
    'recipes' => [
        'download' => env('RECIPES_DOWNLOAD', true),
        'source' => env('RECIPES_SOURCE', 'https://github.com/panelalpha/panelalpha-engine-recipes'),
        'branch' => env('RECIPES_BRANCH', 'master'),
        'store' => env('RECIPES_STORE', ''),
        'timeout' => (int) env('RECIPES_TIMEOUT', 300),
        'max_bytes' => (int) env('RECIPES_MAX_BYTES', 268435456),
    ],
];
