<?php

namespace App\Lib\Deploy\Engine;

use App\Lib\Deploy\Platform\Runtime\HostBuildCommands;
use App\Lib\Deploy\Platform\Runtime\Php\PhpHostBuild;
use App\Lib\Deploy\Platform\Runtime\RustRuntimeLibraries;
use App\System;
use App\System\Privileged\BuildCommands;
use App\System\Privileged\PhpBuildSteps;

/**
 * Builds on the host, which has the base image and a warm cache a fresh account lacks; argv for {@see System}.
 * Customer code on the host daemon: the account's uid:gid, no new privileges or caps, bounded, its ~/project only.
 */
interface HostBuilder
{
    /**
     * Run the install then the build of $commands for the account's JS project in $image.
     *
     * @param  string  $image  compiler image the recipe picked (Node or bun)
     * @param  BuildCommands  $commands  what the build runs ({@see HostBuildCommands::of()})
     * @param  array<string, string|int>  $env  extra environment the recipe asked
     *                                          for (NITRO_PRESET, NODE_ENV, …); keys that are not plain
     *                                          SHOUTING_CASE are dropped
     * @param  bool  $isolateNodeModules  keep node_modules in the host cache
     *                                    instead of leaving it in the account's ~/project. False only for
     *                                    a standalone Node runtime, which has to serve the tree it built.
     * @param  string  $appRoot  application subtree the build runs in, '' for
     *                           the checkout root
     * @return list<string>
     */
    public function nodeBuildArgv(
        EngineAccount $account,
        string $image,
        BuildCommands $commands,
        array $env = [],
        bool $isolateNodeModules = true,
        bool $isNode = true,
        string $appRoot = ''
    ): array;

    /**
     * Run one of the {@see RustRuntimeLibraries} steps for the account's ~/project in $image.
     *
     * @return list<string>
     */
    public function rustLibrariesArgv(EngineAccount $account, string $image, string $step): array;

    /**
     * Run a site generator's install and build for the account's ~/project in the generator's own $image, past its entrypoint.
     *
     * @param  array<string, string|int>  $env  as for {@see nodeBuildArgv()}
     * @param  string  $appRoot  the site's subtree the commands run in, '' for the checkout root
     * @return list<string>
     */
    public function siteBuildArgv(EngineAccount $account, string $image, BuildCommands $commands, array $env = [], string $appRoot = ''): array;

    /**
     * Run a PHP project's build-stage commands on the host in its shared base, there being no per-project image;
     * `vendor/` lands in ~/project, the document root, so the running container picks it up without a restart.
     *
     * @param  string  $image  the shared PHP base assigned to this account
     * @param  PhpBuildSteps  $steps  what the build runs ({@see PhpHostBuild::steps()})
     * @param  string  $appRoot  application subtree inside the repository, '' when
     *                           they are the same
     * @param  ?string  $manifest  a manifest for Composer to resolve from
     *                             instead of composer.json, exported as COMPOSER; see
     *                             {@see PhpHostBuild::runtimeManifest()}
     * @return list<string>
     */
    public function phpBuildArgv(
        EngineAccount $account,
        string $image,
        PhpBuildSteps $steps,
        string $appRoot = '',
        bool $withCache = true,
        ?string $manifest = null
    ): array;

    /**
     * Resolve vendor/ for a PHP project whose frontend build imports from it, scripts and plugins disabled:
     * both run the customer's PHP, and this runs on the host daemon outside the account's sandbox.
     *
     * @return list<string>
     */
    public function composerInstallArgv(
        EngineAccount $account,
        ?string $phpVersion = null,
        ?string $manifest = null,
        string $appRoot = ''
    ): array;

    /**
     * Create the account's host-side package cache directories and hand them
     * to its uid:gid, so the unprivileged build container can write them.
     *
     * @return list<string>
     */
    public function prepareCacheArgv(EngineAccount $account): array;

    /** The memory, in MB, every build container above is started with. */
    public function memoryLimitMb(): int;

    /** Where that figure came from, for the deploy log. */
    public function memoryOrigin(): BuildMemory;
}
