<?php

namespace App\System\Privileged;

/** Docker commands as root. */
final class RootDocker
{
    private const AREA = 'docker';

    private const RUNS = ['nodeBuild', 'commandBuild', 'rustLibraries', 'phpBuild', 'composerInstall', 'readFileFromImage', 'checkLiteSpeedSerial'];

    private const RUST_LIBRARY_STEPS = ['check', 'bundle', 'verify'];

    private const PHP_MINOR = '/\A[0-9]+\.[0-9]+\z/';

    private const CLASSMAP_DIRECTORY = '~\A[A-Za-z0-9_][A-Za-z0-9_./-]*\z~';

    /** @return list<string> */
    public function info(): array
    {
        return $this->docker(__FUNCTION__, []);
    }

    /** @return list<string> */
    public function registryMirrors(): array
    {
        return $this->docker(__FUNCTION__, []);
    }

    /** @return list<string> */
    public function containerImages(): array
    {
        return $this->docker(__FUNCTION__, []);
    }

    /**
     * Exactly $name, in any state.
     *
     * @return list<string>
     */
    public function containerNamed(string $name): array
    {
        return $this->docker(__FUNCTION__, [Arguments::name($name)]);
    }

    /**
     * Exactly $name, only when its $label is $value.
     *
     * @return list<string>
     */
    public function containerNamedWithLabel(string $name, string $label, string $value): array
    {
        return $this->docker(__FUNCTION__, [Arguments::name($name), Arguments::name($label), Arguments::operand($value)]);
    }

    /** @return list<string> */
    public function runningContainerIdsLabelled(string $label): array
    {
        return $this->docker(__FUNCTION__, [Arguments::name($label)]);
    }

    /** @return list<string> */
    public function runningContainerIdsWithLabel(string $label, string $value): array
    {
        return $this->docker(__FUNCTION__, [Arguments::name($label), Arguments::operand($value)]);
    }

    /** @return list<string> */
    public function stoppedContainerIdsLabelled(string $label): array
    {
        return $this->docker(__FUNCTION__, [Arguments::name($label)]);
    }

    /**
     * Name, state and $label's value, tab-separated.
     *
     * @return list<string>
     */
    public function containersLabelled(string $label): array
    {
        return $this->docker(__FUNCTION__, [Arguments::name($label)]);
    }

    /**
     * Name, runtime, working directory, start time and last start's error of each, tab-separated.
     *
     * @return list<string>
     */
    public function inspect(string ...$containers): array
    {
        return $this->docker(__FUNCTION__, $this->names(array_values($containers)));
    }

    /** @return list<string> */
    public function isRunning(string $container): array
    {
        return $this->docker(__FUNCTION__, [Arguments::name($container)]);
    }

    /** @return list<string> */
    public function startedAt(string $container): array
    {
        return $this->docker(__FUNCTION__, [Arguments::name($container)]);
    }

    /**
     * The container's CPU limit in billionths of a CPU, 0 for none.
     *
     * @return list<string>
     */
    public function nanoCpus(string $container): array
    {
        return $this->docker(__FUNCTION__, [Arguments::name($container)]);
    }

    /** @return list<string> */
    public function containerNetworks(string $container): array
    {
        return $this->docker(__FUNCTION__, [Arguments::name($container)]);
    }

    /**
     * One `{{.CPUPerc}}` line per container.
     *
     * @return list<string>
     */
    public function cpuPercents(string ...$containers): array
    {
        return $this->docker(__FUNCTION__, $this->names(array_values($containers)));
    }

    /**
     * Cumulative CPU microseconds and bytes of block plus network I/O of each container,
     * one `<CPU microseconds> <bytes>` line apiece; every number only grows while the
     * container works.
     *
     * @return list<string>
     */
    public function workCounters(string ...$containers): array
    {
        return $this->docker(__FUNCTION__, $this->names(array_values($containers)));
    }

    /**
     * One variable per line, nothing when the container is not running.
     *
     * @return list<string>
     */
    public function runningEnvironment(string $container): array
    {
        return $this->docker(__FUNCTION__, [Arguments::name($container)]);
    }

    /** @return list<string> */
    public function limitMemory(string $container, int $megabytes): array
    {
        return $this->docker(__FUNCTION__, [Arguments::name($container), HostValues::positive($megabytes, 'memory')]);
    }

    /** @return list<string> */
    public function limitCpu(string $container, int|float $cpus): array
    {
        return $this->docker(__FUNCTION__, [Arguments::name($container), HostValues::cpus($cpus)]);
    }

    /** @return list<string> */
    public function restart(string $container): array
    {
        return $this->docker(__FUNCTION__, [Arguments::name($container)]);
    }

    /** @return list<string> */
    public function forceRemoveContainer(string $container): array
    {
        return $this->docker(__FUNCTION__, [Arguments::name($container)]);
    }

    /** @return list<string> */
    public function forceRemoveContainers(string ...$containers): array
    {
        return $this->docker(__FUNCTION__, $this->names(array_values($containers)));
    }

    /** @param  list<string>  $argv */
    public function isRun(array $argv): bool
    {
        return in_array(Root::askedAction($argv), $this->runActions(), true);
    }

    /**
     * Adds `--label $label=$value` before the run's other options.
     *
     * @param  list<string>  $argv
     * @return list<string>
     */
    public function withRunLabel(array $argv, string $label, string $value): array
    {
        if (! $this->isRun($argv)) {
            throw InvalidArgument::of('docker run', implode(' ', $argv));
        }

        return Root::reasked($argv, ActionValues::withPairInFront(Root::askedValues($argv), 0, [Arguments::name($label), Arguments::operand($value)]));
    }

    /**
     * One `<subnet> <gateway>` line per IPv4 subnet.
     *
     * @return list<string>
     */
    public function networkSubnetsAndGateways(string $network): array
    {
        return $this->docker(__FUNCTION__, [Arguments::name($network)]);
    }

    /** @return list<string> */
    public function networkId(string $network): array
    {
        return $this->docker(__FUNCTION__, [Arguments::name($network)]);
    }

    /** @return list<string> */
    public function createBridgeNetwork(string $network, string $bridge, string $role): array
    {
        return $this->docker(__FUNCTION__, [Arguments::name($network), Arguments::name($bridge), Arguments::name($role)]);
    }

    /** @return list<string> */
    public function connectNetwork(string $network, string $container): array
    {
        return $this->docker(__FUNCTION__, [Arguments::name($network), Arguments::name($container)]);
    }

    /** @return list<string> */
    public function disconnectNetwork(string $network, string $container): array
    {
        return $this->docker(__FUNCTION__, [Arguments::name($network), Arguments::name($container)]);
    }

    /** @return list<string> */
    public function pull(string $image): array
    {
        return $this->docker(__FUNCTION__, [Arguments::image($image)]);
    }

    /** @return list<string> */
    public function inspectManifest(string $image): array
    {
        return $this->docker(__FUNCTION__, [Arguments::image($image)]);
    }

    /** @return list<string> */
    public function inspectImage(string $image): array
    {
        return $this->docker(__FUNCTION__, [Arguments::image($image)]);
    }

    /** @return list<string> */
    public function imageId(string $image): array
    {
        return $this->docker(__FUNCTION__, [Arguments::image($image)]);
    }

    /** @return list<string> */
    public function imageExposedPorts(string $image): array
    {
        return $this->docker(__FUNCTION__, [Arguments::image($image)]);
    }

    /** @return list<string> */
    public function imagesLastTagTime(string ...$images): array
    {
        return $this->docker(__FUNCTION__, Arguments::images(array_values($images)));
    }

    /** @return list<string> */
    public function imageNames(): array
    {
        return $this->docker(__FUNCTION__, []);
    }

    /** @return list<string> */
    public function imageNamesWithSizes(): array
    {
        return $this->docker(__FUNCTION__, []);
    }

    /** @return list<string> */
    public function removeImages(string ...$images): array
    {
        return $this->docker(__FUNCTION__, Arguments::images(array_values($images)));
    }

    /** @return list<string> */
    public function forceRemoveImages(string ...$images): array
    {
        return $this->docker(__FUNCTION__, Arguments::images(array_values($images)));
    }

    /**
     * The operator's Dockerfile comes on stdin and is the whole context; the broker always pulls.
     *
     * @param  array<string, string>  $buildArgs
     * @return list<string>
     */
    public function buildOperatorImage(string $tag, array $buildArgs, bool $noCache): array
    {
        return $this->docker(__FUNCTION__, [Arguments::image($tag), $noCache ? 'no-cache' : '', ...$this->environment($buildArgs)]);
    }

    /** @return list<string> */
    public function pruneBuildCache(): array
    {
        return $this->docker(__FUNCTION__, []);
    }

    /** @return list<string> */
    public function pruneBuildCacheUnusedFor(int $seconds): array
    {
        return $this->docker(__FUNCTION__, [HostValues::count($seconds, 'seconds')]);
    }

    /** @return list<string> */
    public function pruneBuildCacheAbove(int $bytes): array
    {
        return $this->docker(__FUNCTION__, [HostValues::count($bytes, 'bytes')]);
    }

    /** @return list<string> */
    public function pruneBuildCacheUntilFree(int $bytes): array
    {
        return $this->docker(__FUNCTION__, [HostValues::count($bytes, 'bytes')]);
    }

    /**
     * A Node project's install, reusing node_modules, then its build, under `sh -c` behind the image's own entrypoint;
     * the broker owns the script around both.
     *
     * @return list<string>
     */
    public function nodeBuild(BuildContainer $container, BuildCommands $commands): array
    {
        return $this->hostBuild(__FUNCTION__, $container, [
            ...$commands->jsValues(),
            $commands->keepLockfiles ? 'keep-lockfiles' : '',
            $commands->legacyOpenssl ? 'legacy-openssl' : '',
            ...BuildStep::listed(self::stepsOf($commands->install, [])),
            ...BuildStep::listed(self::stepsOf($commands->build, [])),
        ]);
    }

    /**
     * A command runtime's install and build in the image it runs in, under `sh -c` behind the image's own entrypoint.
     *
     * @return list<string>
     */
    public function commandBuild(BuildContainer $container, BuildCommands $commands): array
    {
        return $this->hostBuild(__FUNCTION__, $container, $this->plainSteps($commands, [BuildStep::PYTHON, BuildStep::RUST_PACKAGES], [
            BuildStep::GO, BuildStep::CARGO_LOCKED, BuildStep::GRADLE_WRAPPER, BuildStep::JAVA_ARTIFACT,
        ]));
    }

    /**
     * One $step of bundling the libraries a Rust binary links and its runtime image lacks: `check`, `bundle` or `verify`.
     *
     * @return list<string>
     */
    public function rustLibraries(BuildContainer $container, string $step): array
    {
        if (! in_array($step, self::RUST_LIBRARY_STEPS, true)) {
            throw InvalidArgument::of('Rust library step', $step);
        }

        return $this->hostBuild(__FUNCTION__, $container, [$step]);
    }

    /**
     * The install and build under `--entrypoint sh`, for a site generator's image whose entrypoint runs the generator
     * itself (Hugo's).
     *
     * @return list<string>
     */
    public function siteBuild(BuildContainer $container, BuildCommands $commands): array
    {
        return $this->hostBuild(__FUNCTION__, $container, $this->plainSteps($commands, [], []));
    }

    /**
     * Runs in the image the app is served from, with `--entrypoint sh` to skip the image's shim.
     *
     * @return list<string>
     */
    public function phpBuild(BuildContainer $container, PhpBuildSteps $steps): array
    {
        return $this->hostBuild(__FUNCTION__, $container, [
            $steps->hasComposer ? 'composer' : '',
            self::phpMinor($steps->phpMinor),
            $steps->lockPhpContradicted ? 'lock-contradicted' : '',
            $steps->pluginsRestricted ? 'restricted-plugins' : '',
            $steps->mirrorLock ? 'mirrored-lock' : '',
            $steps->mergesManifests ? 'merged-manifests' : '',
            (string) count($steps->classmapDirs),
            ...array_map(self::classmapDirectory(...), $steps->classmapDirs),
            ...BuildStep::listed(self::stepsOf($steps->install, [])),
            ...BuildStep::listed(self::stepsOf($steps->build, [BuildStep::PUBLISH])),
        ]);
    }

    /**
     * `composer install` with scripts and plugins off, pinned to $phpMinor ('' for none).
     *
     * @return list<string>
     */
    public function composerInstall(BuildContainer $container, string $phpMinor): array
    {
        return $this->hostBuild(__FUNCTION__, $container, [self::phpMinor($phpMinor)]);
    }

    /**
     * Reads only the host's copy of $image.
     *
     * @return list<string>
     */
    public function readFileFromImage(string $image, string $path): array
    {
        return $this->docker(__FUNCTION__, ['0', Arguments::image($image), Arguments::path($path)]);
    }

    /** @return list<string> */
    public function checkLiteSpeedSerial(string $serialFile): array
    {
        return $this->docker(__FUNCTION__, ['0', Arguments::mountPath($serialFile)]);
    }

    /** @return list<string> */
    public function registryGarbageCollect(string $container, string $config): array
    {
        return $this->docker(__FUNCTION__, [Arguments::name($container), Arguments::path($config)]);
    }

    /**
     * `<mtime> <digest> <path>` per tag link.
     *
     * @return list<string>
     */
    public function registryTagLinks(string $container, string $repositories): array
    {
        return $this->docker(__FUNCTION__, [Arguments::name($container), Arguments::path($repositories)]);
    }

    /** @return list<string> */
    public function registryStorageKilobytes(string $container): array
    {
        return $this->docker(__FUNCTION__, [Arguments::name($container)]);
    }

    /** @return list<string> */
    public function removeRegistryRepository(string $container, string $repositories, string $repository): array
    {
        return $this->docker(__FUNCTION__, [Arguments::name($container), Arguments::path($repositories), Arguments::registryRepository($repository)]);
    }

    /** @return list<string> */
    public function wipeRegistryStorage(string $container): array
    {
        return $this->docker(__FUNCTION__, [Arguments::name($container)]);
    }

    /**
     * @param  list<string>  $steps
     * @return list<string>
     */
    private function hostBuild(string $action, BuildContainer $container, array $steps): array
    {
        return $this->docker($action, ['0', ...$this->buildValues($container), ...$steps]);
    }

    /**
     * A build in an image of its own, which neither keeps lockfiles nor turns on legacy OpenSSL: those are a Node build's.
     *
     * @param  list<string>  $installKinds  the steps its install may hold besides commands
     * @param  list<string>  $buildKinds  the steps its build may hold besides commands
     * @return list<string>
     */
    private function plainSteps(BuildCommands $commands, array $installKinds, array $buildKinds): array
    {
        if ($commands->keepLockfiles || $commands->legacyOpenssl) {
            throw InvalidArgument::of('build option', $commands->keepLockfiles ? 'keep-lockfiles' : 'legacy-openssl');
        }

        return [
            ...$commands->jsValues(),
            ...BuildStep::listed(self::stepsOf($commands->install, $installKinds)),
            ...BuildStep::listed(self::stepsOf($commands->build, $buildKinds)),
        ];
    }

    /**
     * @param  list<BuildStep>  $steps
     * @param  list<string>  $kinds  the kinds allowed besides commands
     * @return list<BuildStep>
     */
    private static function stepsOf(array $steps, array $kinds): array
    {
        foreach ($steps as $step) {
            if ($step->kind !== BuildStep::COMMAND && ! in_array($step->kind, $kinds, true)) {
                throw InvalidArgument::of('build step', $step->kind);
            }
        }

        return $steps;
    }

    private static function phpMinor(string $minor): string
    {
        if ($minor !== '' && preg_match(self::PHP_MINOR, $minor) !== 1) {
            throw InvalidArgument::of('PHP minor', $minor);
        }

        return $minor;
    }

    private static function classmapDirectory(string $directory): string
    {
        $parts = explode('/', $directory);
        if (preg_match(self::CLASSMAP_DIRECTORY, $directory) !== 1 || str_contains(end($parts), '.')
            || array_intersect(['', '.', '..'], $parts) !== []) {
            throw InvalidArgument::of('classmap directory', $directory);
        }

        return $directory;
    }

    /**
     * In the order the broker reads them. A null network is sent as ''.
     *
     * @return list<string>
     */
    private function buildValues(BuildContainer $container): array
    {
        return [
            Arguments::owner($container->user),
            Arguments::operand($container->memory),
            $container->network === null ? '' : Arguments::name($container->network),
            ...$this->mounts($container->mounts),
            ...$this->mounts($container->readOnlyMounts),
            Arguments::path($container->workdir),
            ...$this->environment($container->environment),
            Arguments::image($container->image),
        ];
    }

    /**
     * @param  array<string, string>  $mounts  container path => host path
     * @return list<string>
     */
    private function mounts(array $mounts): array
    {
        foreach ($mounts as $target => $source) {
            Arguments::mountPath($source);
            Arguments::mountPath((string) $target);
        }

        return ActionValues::pairs($mounts);
    }

    /**
     * @param  array<string, string>  $environment
     * @return list<string>
     */
    private function environment(array $environment): array
    {
        foreach (array_keys($environment) as $name) {
            Arguments::environmentName((string) $name);
        }

        return ActionValues::pairs($environment);
    }

    /**
     * @param  array<int, string>  $containers
     * @return list<string>
     */
    private function names(array $containers): array
    {
        return array_map(Arguments::name(...), array_values($containers));
    }

    /** @return list<string> */
    private function runActions(): array
    {
        return array_map(static fn (string $action): string => self::AREA.'.'.$action, self::RUNS);
    }

    /**
     * @param  list<string>  $values
     * @return list<string>
     */
    private function docker(string $action, array $values): array
    {
        return Root::action(self::AREA, $action, $values);
    }
}
