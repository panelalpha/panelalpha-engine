<?php

namespace App\Lib\Deploy\Dind;

use App\Lib\Deploy\CacheManager\ImageTransfer;
use App\Lib\Deploy\CacheManager\PhpBaseImage;
use App\Lib\Deploy\Compose\ServiceLimits;
use App\Lib\Deploy\Engine\BuildMemory;
use App\Lib\Deploy\Engine\EngineAccount;
use App\Lib\Deploy\Engine\HostBuilder;
use App\Lib\Deploy\Platform\Runtime\HostNodeBuild;
use App\Lib\Deploy\Platform\Runtime\Images;
use App\Lib\Deploy\Platform\Runtime\Php\PhpHostBuild;
use App\Lib\Deploy\Platform\Runtime\RustRuntimeLibraries;
use App\Lib\Deploy\ProjectCache;
use App\System\Privileged;
use App\System\Privileged\BuildContainer;

/**
 * Throwaway, hardened build containers on the account's own Docker daemon, working on the account's ~/project. Builds
 * argv only.
 */
final class DindHostBuilder implements HostBuilder
{
    /** Used only when no usable limit is handed in: an unreadable host, or direct construction in tests. */
    private const DEFAULT_MEMORY_LIMIT = '2g';

    /**
     * Printed by a failed build whose memory cgroup OOM-killed a process, which otherwise
     * leaves no text when the victim is not the shell's own child.
     */
    public const OOM_REPORT = 'Out of memory: the kernel killed a process in the host build container';

    /**
     * Printed instead of {@see OOM_REPORT} when the kill came while the container was below its own limit: the whole
     * server ran out, and the kernel picks a host build first (its `--oom-score-adj` is 1000). The build's script tells
     * the two apart by the container's `memory.events`: `oom_kill` counts a kill by any OOM killer, `oom` only the
     * container reaching its limit.
     */
    public const SERVER_OOM_REPORT = 'Out of memory: the server ran out of memory and the kernel killed a process in the '
        .'host build container while it was below its own limit';

    /** Where a build finds the project cache, mounted from the account's container. */
    private const CACHE_DIR = '/var/cache/pa-js';

    /** Where a build without the project cache keeps the same caches, for its own run only. */
    private const SCRATCH_CACHE_DIR = '/tmp/pa-js';

    private string $memoryLimit;

    private bool $projectCache = true;

    /**
     * The account image's certificate authority bundle, which the broker mounts into every build at the path Debian
     * images use: the slim Node images ship an empty `/etc/ssl/certs`, which only Node itself does not notice.
     */
    private const CA_BUNDLE = '/etc/ssl/certs/ca-certificates.crt';

    private BuildMemory $memoryOrigin;

    /**
     * Capped by {@see DindEngine}; the limit is passed in, not read from config, because this class has no Laravel
     * dependencies.
     */
    public function __construct(?string $memoryLimit = null, ?BuildMemory $memoryOrigin = null)
    {
        $this->memoryLimit = self::saneMemoryLimit($memoryLimit);
        $this->memoryOrigin = $memoryOrigin ?? new BuildMemory((string) $memoryLimit, BuildMemory::SETTING);
    }

    /**
     * The same builder held to the account's own memory limit, which the build shares with the account's apps;
     * unchanged when the limit is already within it.
     */
    public function withinAccountMemory(int $accountMb): self
    {
        if ($accountMb <= 0 || $accountMb >= $this->memoryLimitMb()) {
            return $this;
        }
        $clone = clone $this;
        $clone->memoryLimit = $accountMb.'m';
        $clone->memoryOrigin = new BuildMemory($clone->memoryLimit, BuildMemory::ACCOUNT, $this->memoryOrigin->host);

        return $clone;
    }

    /**
     * The same builder mounting no project cache: the account's daemon would create a missing source as root, which
     * the build cannot write, so every cache moves into the container's own /tmp.
     */
    public function withoutProjectCache(): self
    {
        $clone = clone $this;
        $clone->projectCache = false;

        return $clone;
    }

    /**
     * The limit this builder will actually use, always spelled in megabytes, since a bare `4096` is bytes to
     * `docker run --memory`. Unusable values get the default.
     */
    private static function saneMemoryLimit(?string $memoryLimit): string
    {
        $memoryLimit = trim((string) $memoryLimit);
        $configured = ServiceLimits::toMegabytes($memoryLimit);
        if ($configured === null || $configured <= 0) {
            return self::DEFAULT_MEMORY_LIMIT;
        }

        return $configured.'m';
    }

    private function memoryLimit(): string
    {
        return $this->memoryLimit;
    }

    /**
     * The whole checkout stays the mount and the subtree only the working directory, so a symlinked
     * app_root cannot point the bind mount outside the checkout.
     *
     * @param  array<string, string|int>  $env
     * @return list<string>
     */
    public function nodeBuildArgv(
        EngineAccount $account,
        string $image,
        string $install,
        string $build,
        array $env = [],
        bool $isolateNodeModules = true,
        bool $isNode = true,
        string $appRoot = ''
    ): array {
        $projectDir = $account->projectDir();
        $workdir = PhpHostBuild::workingDir($appRoot);
        $script = $isNode
            ? HostNodeBuild::innerScript($install, $build, $workdir)
            : HostNodeBuild::plainScript($install, $build);
        $this->assertBuildable($projectDir, $image, $script);
        $mounts = $this->cacheMounts($account, $projectDir);
        if ($isolateNodeModules && $this->projectCache) {
            $mounts[$workdir.'/node_modules'] = HostNodeBuild::cacheDirFor($account->username).'/node_modules';
        }

        $env = [...$this->trustStoreEnv(), ...$this->toolchainEnv(), ...$this->callerEnv($env)];

        return $this->commandArgv($account, $this->container($mounts, $workdir, $env, $image), $script);
    }

    /**
     * The checkout and the project cache, as the compile that built the binary mounted them.
     *
     * @return list<string>
     */
    public function rustLibrariesArgv(EngineAccount $account, string $image, string $step): array
    {
        $projectDir = $account->projectDir();
        $script = RustRuntimeLibraries::script($step);
        $this->assertBuildable($projectDir, $image, $script);
        $mounts = $this->cacheMounts($account, $projectDir);
        $env = [...$this->trustStoreEnv(), ...$this->toolchainEnv()];

        return $this->commandArgv($account, $this->container($mounts, PhpHostBuild::workingDir(''), $env, $image), $script);
    }

    /**
     * The checkout and the project's cache mounted as for a Node build; the generator keeps its own caches in the latter.
     *
     * @param  array<string, string|int>  $env
     * @return list<string>
     */
    public function siteBuildArgv(EngineAccount $account, string $image, string $install, string $build, array $env = [], string $appRoot = ''): array
    {
        $projectDir = $account->projectDir();
        $script = HostNodeBuild::plainScript($install, $build);
        $this->assertBuildable($projectDir, $image, $script);
        $mounts = $this->cacheMounts($account, $projectDir);
        $env = [...$this->trustStoreEnv(), ...$this->toolchainEnv(), ...$this->callerEnv($env)];

        return $this->shellArgv($account, $this->container($mounts, PhpHostBuild::workingDir($appRoot), $env, $image), $script);
    }

    /**
     * $script through the image's own entrypoint, which a compiler image passes a command through.
     *
     * @return list<string>
     */
    private function commandArgv(EngineAccount $account, BuildContainer $container, string $script): array
    {
        return Privileged::accountDocker($account->username)->build($container, [], ['sh', '-c', self::reportingOom($script)]);
    }

    /**
     * $script past the image's own entrypoint.
     *
     * @param  list<string>  $options  the shell's own
     * @return list<string>
     */
    private function shellArgv(EngineAccount $account, BuildContainer $container, string $script, array $options = []): array
    {
        return Privileged::accountDocker($account->username)
            ->build($container, ['sh'], [...$options, '-c', self::reportingOom($script)]);
    }

    /** $script, saying {@see OOM_REPORT} or {@see SERVER_OOM_REPORT} on the way out when it failed on an OOM kill. */
    private static function reportingOom(string $script): string
    {
        return 'trap \'rc=$?; if [ "$rc" -ne 0 ] && grep -qs "^oom_kill [1-9]" /sys/fs/cgroup/memory.events; '
            .'then if grep -qs "^oom [1-9]" /sys/fs/cgroup/memory.events; '
            .'then echo "'.self::OOM_REPORT.'" >&2; else echo "'.self::SERVER_OOM_REPORT.'" >&2; fi; fi; '
            .'exit "$rc"\' EXIT; '.$script;
    }

    /**
     * The checkout, and the project cache when the account's container has it.
     *
     * @return array<string, string>
     */
    private function cacheMounts(EngineAccount $account, string $projectDir): array
    {
        return $this->projectCache
            ? ['/app' => $projectDir, self::CACHE_DIR => HostNodeBuild::cacheDirFor($account->username)]
            : ['/app' => $projectDir];
    }

    /** Outside ~/project, a bad image reference or nothing to run is not recoverable, so it throws instead of returning a partial argv. */
    private function assertBuildable(string $projectDir, string $image, string $script): void
    {
        if (! HostNodeBuild::isSafeProjectDir($projectDir)) {
            throw new \InvalidArgumentException('Refusing host Node build outside ~/project');
        }
        if (! ImageTransfer::isSafeImageRef($image)) {
            throw new \InvalidArgumentException('Unsafe Node image ref');
        }
        if ($script === '') {
            throw new \InvalidArgumentException('Host Node build has no install/build command');
        }
    }

    /**
     * Every host build's environment: per-project caches, CI so nothing prompts, no `packageManager` pinned in the
     * checkout, the runtimes' heap share of the limit (JAVA_TOOL_OPTIONS, which MAVEN_ARGS cannot carry), and
     * parallel jobs sized by the limit as well as the CPUs (cargo; Next.js workers through CIRCLE_NODE_TOTAL).
     *
     * @return array<string, string>
     */
    private function toolchainEnv(): array
    {
        $cache = $this->projectCache ? self::CACHE_DIR : self::SCRATCH_CACHE_DIR;

        return [
            'CI' => 'true',
            'HOME' => '/tmp',
            'NODE_OPTIONS' => '--max-old-space-size='.ServiceLimits::nodeHeapMbFor($this->memoryLimit()),
            'COREPACK_HOME' => '/tmp/corepack',
            'COREPACK_ENABLE_AUTO_PIN' => '0',
            'npm_config_cache' => $cache.'/npm',
            'npm_config_audit' => 'false',
            'npm_config_fund' => 'false',
            'npm_config_update_notifier' => 'false',
            'PNPM_STORE_DIR' => $cache.'/pnpm',
            'YARN_CACHE_FOLDER' => $cache.'/yarn',
            'BUN_INSTALL_CACHE_DIR' => $cache.'/bun',
            'COREPACK_ENABLE_DOWNLOAD_PROMPT' => '0',
            'PIP_CACHE_DIR' => $cache.'/pip',
            'GOMODCACHE' => $cache.'/go/mod',
            'GOCACHE' => $cache.'/go/build',
            'CARGO_HOME' => $cache.'/cargo',
            'CARGO_BUILD_JOBS' => (string) ServiceLimits::cargoJobsFor($this->memoryLimit(), self::hostCpus()),
            'CIRCLE_NODE_TOTAL' => (string) ServiceLimits::nextWorkerTotalFor($this->memoryLimit(), self::hostCpus()),
            'MAVEN_ARGS' => '-Dmaven.repo.local='.$cache.'/m2',
            'MAVEN_CONFIG' => $cache.'/maven',
            'GRADLE_USER_HOME' => $cache.'/gradle',
            'JAVA_TOOL_OPTIONS' => '-Xmx'.ServiceLimits::javaHeapMbFor($this->memoryLimit()).'m',
            'ASTRO_TELEMETRY_DISABLED' => '1',
            'NEXT_TELEMETRY_DISABLED' => '1',
            'NUXT_TELEMETRY_DISABLED' => '1',
        ];
    }

    /**
     * A recipe's own `SSL_CERT_FILE`, merged after, wins.
     *
     * @return array<string, string>
     */
    private function trustStoreEnv(): array
    {
        return ['SSL_CERT_FILE' => self::CA_BUNDLE];
    }

    /** The host's CPU count; /proc/cpuinfo is not namespaced. Null when unreadable. */
    private static function hostCpus(): ?int
    {
        $raw = is_readable('/proc/cpuinfo') ? (string) @file_get_contents('/proc/cpuinfo') : '';
        $cpus = preg_match_all('/^processor\s*:/m', $raw);

        return $cpus > 0 ? $cpus : null;
    }

    /**
     * Shell-valid names and scalar values only, since a key with a space would inject a `docker run` flag.
     *
     * @return array<string, string>
     */
    private function callerEnv(array $env): array
    {
        $valid = [];
        foreach ($env as $key => $value) {
            if (! is_string($key) || preg_match('/^[A-Z_][A-Z0-9_]*$/', $key) !== 1) {
                continue;
            }
            if (! is_string($value) && ! is_int($value)) {
                continue;
            }
            $valid[$key] = (string) $value;
        }

        return $valid;
    }

    /**
     * Run a PHP project's build in the image it will be served from, so composer checks the
     * real PHP minor and extensions; `--entrypoint sh` keeps it off the image's shim.
     *
     * @param  string  $image  the shared PHP base this account was assigned
     * @param  string  $script  the build steps, already ordered ({@see PhpHostBuild::script()})
     * @param  string  $appRoot  application subtree inside the repository, '' when
     *                           they are the same
     * @return list<string>
     */
    public function phpBuildArgv(
        EngineAccount $account,
        string $image,
        string $script,
        string $appRoot = '',
        bool $withCache = true,
        ?string $manifest = null
    ): array {
        $projectDir = $account->projectDir();
        self::assertPhpBuildable($projectDir, $image, $script);
        $withCache = $withCache && $this->projectCache;

        $mounts = ['/app' => $projectDir];
        if ($withCache) {
            $mounts[PhpBaseImage::COMPOSER_CACHE_DIR] = PhpHostBuild::cacheDirFor($account->username);
        }
        $env = [
            ...PhpHostBuild::environment($withCache),
            ...($manifest !== null ? [PhpHostBuild::MANIFEST_ENV => $manifest] : []),
        ];

        return $this->shellArgv(
            $account,
            $this->container($mounts, PhpHostBuild::workingDir($appRoot), $env, $image),
            $script,
            ['-e'],
        );
    }

    private static function assertPhpBuildable(string $projectDir, string $image, string $script): void
    {
        if (! HostNodeBuild::isSafeProjectDir($projectDir)) {
            throw new \InvalidArgumentException('Refusing host PHP build outside ~/project');
        }
        if (! ImageTransfer::isSafeImageRef($image)) {
            throw new \InvalidArgumentException('Unsafe PHP image ref');
        }
        if (trim($script) === '') {
            throw new \InvalidArgumentException('Host PHP build has no commands to run');
        }
    }

    /**
     * In the official composer image, pinned to the app's own PHP minor ($phpVersion), with scripts and
     * plugins disabled and extensions ignored, as the image does not carry the app's set; advisories never
     * refuse the build ({@see PhpHostBuild::environment()}).
     *
     * @return list<string>
     */
    public function composerInstallArgv(
        EngineAccount $account,
        ?string $phpVersion = null,
        ?string $manifest = null,
        string $appRoot = ''
    ): array {
        $projectDir = $account->projectDir();
        if (! HostNodeBuild::isSafeProjectDir($projectDir)) {
            throw new \InvalidArgumentException('Refusing host Composer install outside ~/project');
        }

        $env = [
            'COMPOSER_ALLOW_SUPERUSER' => '1',
            'COMPOSER_MAX_PARALLEL_HTTP' => '6',
            'COMPOSER_HOME' => '/tmp/composer',
            'COMPOSER_NO_BLOCKING' => '1',
            ...($manifest !== null ? [PhpHostBuild::MANIFEST_ENV => $manifest] : []),
        ];

        return $this->shellArgv(
            $account,
            $this->container(['/app' => $projectDir], PhpHostBuild::workingDir($appRoot), $env, Images::COMPOSER_IMAGE),
            self::composerCommand($phpVersion),
        );
    }

    private static function composerCommand(?string $phpVersion): string
    {
        $install = 'composer install --no-dev --no-interaction --no-scripts --no-plugins';
        $pin = PhpHostBuild::platformPin($phpVersion);

        return $pin === '' ? $install.' --ignore-platform-reqs' : "{$pin} && {$install} --ignore-platform-req='ext-*'";
    }

    /**
     * The {@see ProjectCache} directories, made on the host and handed to the account, whose container mounts them at
     * the same path: its daemon would otherwise create a missing one as root, which the build cannot write.
     *
     * @return list<string>
     */
    public function prepareCacheArgv(EngineAccount $account): array
    {
        return Privileged::host()->prepareProjectCache($account->username, $account->identity, ProjectCache::NAMES);
    }

    /**
     * A build container, memory-limited; the broker runs it as the account.
     *
     * @param  array<string, string>  $mounts  container path => path in the account's container
     * @param  array<string, string>  $env
     */
    private function container(array $mounts, string $workdir, array $env, string $image): BuildContainer
    {
        return new BuildContainer($this->memoryLimit(), $mounts, $workdir, $env, $image);
    }

    public function memoryLimitMb(): int
    {
        return (int) ServiceLimits::toMegabytes($this->memoryLimit);
    }

    public function memoryOrigin(): BuildMemory
    {
        return $this->memoryOrigin;
    }
}
