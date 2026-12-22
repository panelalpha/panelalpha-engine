<?php

namespace App\Lib\Deploy\Compose;

use App\Lib\Deploy\Port\EnvVarDefault;
use App\Lib\Deploy\Port\InternalPorts;
use App\Lib\Deploy\Port\PortMapping;
use App\Lib\Deploy\Sidecar\ComposeService;
use App\Lib\Deploy\Sidecar\SidecarDialects;
use App\Lib\Deploy\Sidecar\SidecarEngine;
use App\Lib\Host\HostCpus;
use Symfony\Component\Yaml\Tag\TaggedValue;

/**
 * Makes one service from a customer's compose file safe to run inside an account: removes what would
 * escape the isolation boundary or reach the inner Docker daemon, and caps what it may consume.
 */
final class ServiceHardener
{
    /**
     * Escapes and cgroup/runtime/OOM opt-outs, denied so new keys survive; `privileged`: its caps go singly.
     * An `extends` here skipped the file reader and merges unhardened; `storage_opt` fails off xfs+pquota.
     * `gpus` hands the host's GPUs (or CDI devices) over like `devices`; `use_api_socket` mounts the daemon's socket.
     *
     * @see MountSourcePolicy bind sources, an allowlist
     * @see withSafeCapabilities() `cap_add`, an allowlist
     *
     * @var list<string>
     */
    private const FORBIDDEN_KEYS = [
        'extends',
        'privileged',
        'pid',
        'ipc',
        'uts',
        'devices',
        'gpus',
        'security_opt',
        'userns_mode',
        'cgroup_parent',
        'cgroup',
        'group_add',
        'device_cgroup_rules',
        'cgroupns_mode',
        'runtime',
        'oom_kill_disable',
        'oom_score_adj',
        'storage_opt',
        'use_api_socket',
    ];

    /**
     * Commands Compose runs in a started container, each with a `privileged` of its own.
     *
     * @var list<string>
     */
    private const LIFECYCLE_HOOKS = ['post_start', 'pre_stop'];

    /**
     * Docker's defaults, which `cap_add` may re-add without exceeding a default container's reach, and
     * NET_ADMIN, safe in the service's own netns and needed by binaries carrying it as a file capability.
     *
     * @var list<string>
     */
    private const DEFAULT_CAPABILITIES = [
        'CHOWN', 'DAC_OVERRIDE', 'FSETID', 'FOWNER', 'MKNOD', 'NET_RAW', 'SETGID',
        'SETUID', 'SETFCAP', 'SETPCAP', 'NET_BIND_SERVICE', 'SYS_CHROOT', 'KILL', 'AUDIT_WRITE',
        'NET_ADMIN',
    ];

    /**
     * Capabilities outside {@see DEFAULT_CAPABILITIES} with a default one that covers what a service uses them
     * for. DAC_READ_SEARCH (read and search past file permissions) is left out of Docker's defaults for
     * open_by_handle_at(2), not for file access, which DAC_OVERRIDE already grants: a database image that drops
     * everything and adds it back (postgres scanning its data directory at start) runs on DAC_OVERRIDE instead.
     *
     * @var array<string, string>
     */
    private const DEFAULT_STAND_INS = ['DAC_READ_SEARCH' => 'DAC_OVERRIDE'];

    /**
     * Sysctls scoped to the service's own network namespace; every other one
     * is removed ({@see withNamespacedSysctls()}).
     *
     * @var list<string>
     */
    private const NAMESPACED_SYSCTLS = ['net.ipv4.ping_group_range', 'net.ipv4.ip_unprivileged_port_start'];

    /**
     * Docker's default lets any group open ICMP sockets, but a daemon in the account's user namespace
     * skips it, so non-root ping fails. The upper end is the account's own gid range.
     */
    private const PING_GROUP_RANGE = '0 65535';

    /**
     * The account's hard RLIMIT_NOFILE (Docker's default, measured in an
     * account). runc refuses more: "error setting rlimit type 7".
     */
    private const MAX_NOFILE = 524288;

    /** The kernel's HOST_NAME_MAX; sethostname(2) refuses a longer name. */
    private const MAX_HOSTNAME_LENGTH = 64;

    private const NODE_COMMAND_PATTERN = '/\b(node|nodejs|npm|npx|pnpm|yarn|bun)\b/';

    /** A `--max-old-space-size`, in MB; `null` when the options carry none. */
    private const HEAP_CAP_PATTERN = '/--max-old-space-size=(\d+)/';

    /** Names of languages and servers — vocabulary, not a product catalogue. */
    private const NON_NODE_IMAGE_PATTERN = '#\b(nginx|httpd|caddy|traefik|haproxy|varnish|envoy'
        .'|php|wordpress|ruby|python|golang|openjdk|eclipse-temurin|rust|dotnet|erlang)\b#';

    private const DATABASE_CPUS = '0.50';

    private const APPLICATION_CPUS = '0.75';

    /** Docker's CFS period when a service names a quota without one, in microseconds. */
    private const DEFAULT_CPU_PERIOD = 100000;

    /** Grace a CPU-capped service's own healthcheck gets when its author gave none. */
    private const CAPPED_START_PERIOD = '60s';

    /**
     * The same grace for a datastore, whose first boot initialises its data directory and runs the repository's init
     * scripts on a temporary server the TCP check ({@see MysqlPingOverTcp}) rightly ignores. Under the 0.5 CPU cap on
     * slow storage that took over 100 s for a MySQL 8.0 with a 790 KB schema (freeitsm), past 60 s and the retries
     * after it. A check that passes earlier still ends the start period at once, so a healthy start waits no longer.
     */
    private const DATASTORE_START_PERIOD = '300s';

    /** `localhost` as the host of a URL: `http://localhost:7700/health`, never `localhost.localdomain`. */
    private const LOCALHOST_URL_HOST = '#(?<=://)localhost(?=[:/?\s]|$)#i';

    /**
     * Enough for a supervisor running several daemons that fork per check,
     * still a cap on a fork bomb. A per-service pids_limit overrides it.
     */
    private const PIDS_LIMIT = 1024;

    /**
     * The longest a stop waits for a service before it is killed. A grace period kept as given (`1h`) on a service that
     * ignores SIGTERM held every stop, restart, down and backup past the engine's 600 s limit, and the app kept running.
     */
    public const MAX_STOP_GRACE_SECONDS = 30;

    private const GO_DURATION = '/^(?:\d+(?:\.\d+)?(?:ns|us|µs|ms|s|m|h))+$/';

    private const GO_DURATION_UNIT_SECONDS = ['ns' => 1e-9, 'us' => 1e-6, 'µs' => 1e-6, 'ms' => 1e-3, 's' => 1, 'm' => 60, 'h' => 3600];

    /** At most 30 MB of log per container; the account's daemon defaults to the same. */
    public const LOG_OPTIONS = ['max-size' => '10m', 'max-file' => '3'];

    /**
     * Thread pools sized from the visible core count (OpenMP, MKL, OpenBLAS): a CPU quota does not hide
     * the host's cores, so without these a pool runs a thread per host core under a fraction of one.
     *
     * @var list<string>
     */
    private const THREAD_POOL_VARIABLES = ['OMP_NUM_THREADS', 'MKL_NUM_THREADS', 'OPENBLAS_NUM_THREADS'];

    private const LEGACY_POSTGRES_DATA = '/var/lib/postgresql/data';

    /** The tag in `name:tag@digest`, which only fails the reference checks. */
    private const TAG_BEFORE_DIGEST = '#:[\w][\w.-]*(?=@sha256:)#';

    /** A short-syntax port's `[::]:` host prefix. */
    private const IPV6_WILDCARD = '/^\s*\[\s*::\s*\]:/';

    /**
     * @param  array<string, mixed>  $service
     * @param  array<string, list<?string>|string>  $env  what compose may interpolate with ({@see ComposeInterpolation})
     * @param  (callable(string): list<string>)|null  $imageEnvironment  an image's `Config.Env` ({@see withNodeHeapCap()})
     * @param  bool  $systemProject  a project the engine itself runs (the panel): no default CPU cap ({@see withProcessLimits()})
     * @return array<string, mixed>
     */
    public static function harden(
        string $name,
        array $service,
        ?int $accountMemoryMb = null,
        bool $keepLoopbackPorts = false,
        array $env = [],
        ?string $accountUser = null,
        ?string $projectDir = null,
        ?callable $imageEnvironment = null,
        bool $systemProject = false
    ): array {
        $service = self::withHostNetworkPortPublished($service, $env);
        $service = self::withoutEscapes($service, $env, $accountUser, $projectDir);
        $service = self::withRestartPolicy($service);
        $service = self::withLogRotation($service);
        $service = self::withoutDeployResources($service);
        $service = self::withMemoryLimit($name, $service, $accountMemoryMb, $env);
        $service = self::withNodeHeapCap($name, $service, $accountMemoryMb, $imageEnvironment, $env);
        $service = self::withReachablePublishedPorts($service, $keepLoopbackPorts);
        $service = self::withLegacyPostgresDataDir($service);
        $service = self::withPostgresReadyOverTcp($service);
        $service = self::withPingGroupRange($service);
        $service = self::withIpv4LoopbackHealthcheck($service);
        $service = MysqlPingOverTcp::apply($service);

        $service = self::withProcessLimits($name, $service, $systemProject);
        $service = self::withBoundedStopGrace($service);

        return self::isDatabase($name, $service) ? $service : self::withThreadPoolsSizedToCpus($service);
    }

    /**
     * What an override sets on a service the run file hardened, held as {@see harden()} holds it: Compose's merge puts
     * each key the override sets in place of the run file's. A key it leaves out keeps the run file's value, so no
     * default is added here.
     *
     * @param  array<string, mixed>  $service
     * @param  array<string, list<?string>|string>  $env
     * @return array<string, mixed>
     */
    public static function withinBounds(array $service, ?int $accountMemoryMb = null, array $env = []): array
    {
        if (($service['restart'] ?? null) === 'always') {
            $service['restart'] = 'unless-stopped';
        }
        if (array_key_exists('logging', $service)) {
            $service = self::withLogRotation($service);
        }
        $service = self::withMemoryHeldToAccount(self::withoutDeployResources($service), $accountMemoryMb, $env);
        $service = self::withCpusWithinHost(self::withoutQuotaBesideCpus(self::withCpuQuotaAsCpus($service)));

        return self::withBoundedStopGrace($service);
    }

    /**
     * A grace period above {@see MAX_STOP_GRACE_SECONDS}, or one the engine cannot read (interpolated, malformed), is
     * replaced by the bound; a shorter one is kept.
     *
     * @param  array<string, mixed>  $service
     * @return array<string, mixed>
     */
    public static function withBoundedStopGrace(array $service): array
    {
        if (! array_key_exists('stop_grace_period', $service)) {
            return $service;
        }
        $seconds = self::durationSeconds($service['stop_grace_period']);
        if ($seconds === null || $seconds > self::MAX_STOP_GRACE_SECONDS) {
            $service['stop_grace_period'] = self::MAX_STOP_GRACE_SECONDS.'s';
        }

        return $service;
    }

    /** A Go duration (`1m30s`, `500ms`) or a whole number of seconds, in seconds; null when it is neither. */
    private static function durationSeconds(mixed $value): ?float
    {
        if (is_int($value)) {
            return $value >= 0 ? (float) $value : null;
        }
        if (! is_string($value) || preg_match(self::GO_DURATION, trim($value)) !== 1) {
            return null;
        }
        preg_match_all('/(\d+(?:\.\d+)?)(ns|us|µs|ms|s|m|h)/', trim($value), $parts, PREG_SET_ORDER);
        $seconds = 0.0;
        foreach ($parts as [, $amount, $unit]) {
            $seconds += (float) $amount * self::GO_DURATION_UNIT_SECONDS[$unit];
        }

        return $seconds;
    }

    /**
     * @param  array<string, mixed>  $service
     * @return array<string, mixed>
     */
    private static function withThreadPoolsSizedToCpus(array $service): array
    {
        $cpus = EnvVarDefault::resolve(trim((string) ($service['cpus'] ?? $service['cpu_count'] ?? '')));
        if (! is_numeric($cpus) || (float) $cpus <= 0) {
            return $service;
        }

        $threads = (string) max(1, (int) ceil((float) $cpus));
        $defaults = [];
        foreach (self::THREAD_POOL_VARIABLES as $variable) {
            if (! ServiceEnvironment::hasKey($service['environment'] ?? null, $variable)) {
                $defaults[$variable] = $threads;
            }
        }
        if ($defaults !== []) {
            $service['environment'] = ServiceEnvironment::withDefaults($service['environment'] ?? [], $defaults);
        }

        return $service;
    }

    /**
     * `network_mode: host` is removed by {@see withoutEscapes()}, leaving a service that relied on it
     * publishing nothing, so the port its `PORT` env names is published instead.
     *
     * @param  array<string, mixed>  $service
     * @param  array<string, list<?string>|string>  $env
     * @return array<string, mixed>
     */
    private static function withHostNetworkPortPublished(array $service, array $env): array
    {
        if (! self::mayShareTheHostNetwork($service, $env) || ! empty($service['ports']) || ! empty($service['expose'])) {
            return $service;
        }
        $port = self::environmentValue($service['environment'] ?? null, 'PORT');
        if ($port === null || ! ctype_digit($port) || (int) $port < 1 || (int) $port > 65535) {
            return $service;
        }
        $service['ports'] = [$port.':'.$port];

        return $service;
    }

    /**
     * One variable from a service's `environment:`, list or map form.
     */
    private static function environmentValue(mixed $environment, string $name): ?string
    {
        if (! is_array($environment)) {
            return null;
        }
        foreach ($environment as $key => $value) {
            if (is_int($key) && is_string($value) && str_starts_with($value, $name.'=')) {
                return trim(substr($value, strlen($name) + 1), " \"'");
            }
            if ($key === $name && is_scalar($value)) {
                return trim((string) $value);
            }
        }

        return null;
    }

    /**
     * postgres 18+ refuses to start when /var/lib/postgresql/data, where files for 17 mount, is a mount
     * point; naming it as PGDATA skips that check, and on 17 and earlier it is the default anyway.
     *
     * @param  array<string, mixed>  $service
     * @return array<string, mixed>
     */
    private static function withLegacyPostgresDataDir(array $service): array
    {
        $family = ComposeService::familyOf((string) ($service['image'] ?? ''));
        if (SidecarDialects::canonical($family) !== 'postgres'
            || ServiceEnvironment::hasKey($service['environment'] ?? null, 'PGDATA')
        ) {
            return $service;
        }

        foreach ((array) ($service['volumes'] ?? []) as $volume) {
            $target = is_array($volume) ? (string) ($volume['target'] ?? '') : self::shortMountTarget((string) $volume);
            if (rtrim(trim($target), '/') === self::LEGACY_POSTGRES_DATA) {
                $service['environment'] = ServiceEnvironment::withDefaults(
                    $service['environment'] ?? [],
                    ['PGDATA' => self::LEGACY_POSTGRES_DATA]
                );

                return $service;
            }
        }

        return $service;
    }

    /**
     * `pg_isready` without a host asks the Unix socket, where the image runs its init scripts on a temporary
     * server that listens on no TCP port: the check passes, a `service_healthy` dependant starts, and its first
     * connection over the network is refused while that server stops and the real one starts. Under the
     * database's CPU cap the init takes seconds. Asking `localhost` waits for the server the dependants will reach.
     *
     * @param  array<string, mixed>  $service
     * @return array<string, mixed>
     */
    private static function withPostgresReadyOverTcp(array $service): array
    {
        $family = ComposeService::familyOf((string) ($service['image'] ?? ''));
        if (SidecarDialects::canonical($family) !== 'postgres'
            || ! is_array($service['healthcheck'] ?? null)
            || ServiceEnvironment::hasKey($service['environment'] ?? null, 'PGHOST')
        ) {
            return $service;
        }
        $test = $service['healthcheck']['test'] ?? null;
        if (is_string($test)) {
            $service['healthcheck']['test'] = self::shellPgIsReadyOverTcp($test);
        } elseif (is_array($test) && is_string($test[0] ?? null) && is_string($test[1] ?? null)) {
            if (strtoupper($test[0]) === 'CMD-SHELL') {
                $test[1] = self::shellPgIsReadyOverTcp($test[1]);
            } elseif (strtoupper($test[0]) === 'CMD') {
                $test = self::argvPgIsReadyOverTcp($test);
            }
            $service['healthcheck']['test'] = $test;
        }

        return $service;
    }

    /** Every `pg_isready` in a shell command that names no host gets `-h localhost`. */
    private static function shellPgIsReadyOverTcp(string $command): string
    {
        if (str_contains($command, 'PGHOST')) {
            return $command;
        }

        return (string) preg_replace_callback(
            '#(?<![\w./-])((?:/[\w.-]+)*/?pg_isready)(?![\w.-])([^;&|\n)]*)#',
            static fn (array $m): string => self::namesPostgresHost($m[2]) ? $m[0] : $m[1].' -h localhost'.$m[2],
            $command
        );
    }

    /**
     * @param  list<mixed>  $argv  a `CMD` healthcheck
     * @return list<mixed>
     */
    private static function argvPgIsReadyOverTcp(array $argv): array
    {
        $program = $argv[1];
        if (basename($program) !== 'pg_isready') {
            return $argv;
        }
        $arguments = array_slice($argv, 2);
        if (self::namesPostgresHost(implode(' ', array_filter($arguments, 'is_string')))) {
            return $argv;
        }

        return [$argv[0], $program, '-h', 'localhost', ...$arguments];
    }

    /** `-h`/`--host`, a conninfo's `host=` or a URI: the author chose where to ask. */
    private static function namesPostgresHost(string $arguments): bool
    {
        return preg_match('#(?:^|\s)(?:-h|--host\b)|\bhost=|postgres(?:ql)?://#', $arguments) === 1;
    }

    /** The container side of a short mount: its second field, or the only one of an anonymous volume. */
    private static function shortMountTarget(string $volume): string
    {
        $fields = self::splitFields(EnvVarDefault::resolve(trim($volume)));

        return $fields[1] ?? $fields[0];
    }

    /**
     * A loopback host is dropped, as the account container is the boundary: PortMapping would discard the
     * binding, leaving detection a dead default. With $keepLoopback (another web port published) it stays.
     *
     * @param  array<string, mixed>  $service
     * @return array<string, mixed>
     */
    private static function withReachablePublishedPorts(array $service, bool $keepLoopback = false): array
    {
        $ports = $service['ports'] ?? null;
        if (! is_array($ports)) {
            return $service;
        }

        $publishedOutsideIpv6 = self::hostPortsPublishedOutsideIpv6Wildcard($ports);
        foreach ($ports as $index => $port) {
            $port = self::withIpv6WildcardOnEveryAddress($port, $publishedOutsideIpv6);
            $ports[$index] = self::withReachableHost($port, $keepLoopback);
        }

        $service['ports'] = $ports;

        return $service;
    }

    /**
     * @param  array<mixed>  $ports
     * @return array<int, true>
     */
    private static function hostPortsPublishedOutsideIpv6Wildcard(array $ports): array
    {
        $published = [];
        foreach ($ports as $port) {
            if (! self::isIpv6Wildcard($port) && ($hostPort = self::anyHostPort($port)) !== null) {
                $published[$hostPort] = true;
            }
        }

        return $published;
    }

    /**
     * Docker publishes `[::]` on IPv6 only while the proxy and health check use IPv4, so such a port
     * is published on every address unless another entry already publishes it there.
     *
     * @param  array<int, true>  $publishedOutsideIpv6
     */
    private static function withIpv6WildcardOnEveryAddress(mixed $port, array $publishedOutsideIpv6): mixed
    {
        if (! self::isIpv6Wildcard($port) || isset($publishedOutsideIpv6[self::anyHostPort($port) ?? 0])) {
            return $port;
        }
        if (is_string($port)) {
            return (string) preg_replace(self::IPV6_WILDCARD, '', $port);
        }
        unset($port['host_ip']);

        return $port;
    }

    /** One port entry with its host port defaulted and, unless kept, its loopback host dropped. */
    private static function withReachableHost(mixed $port, bool $keepLoopback): mixed
    {
        if (is_string($port)) {
            $port = self::withDefaultedHostPort($port);
        }

        return $keepLoopback ? $port : self::withoutLoopbackHost($port);
    }

    /**
     * The host port an entry publishes on a loopback host, or null: a literal host (`127.0.0.1:8080:80`),
     * a long-syntax `host_ip`, or a host whose default is one (`${HOST_PORT:-127.0.0.1:8080}:80`, zeroclaw).
     * Compose resolves that default when the variable is unset, so the account binds it on loopback.
     */
    public static function loopbackHostPort(mixed $port): ?int
    {
        if (is_array($port)) {
            $hostIp = $port['host_ip'] ?? null;
            if (! is_string($hostIp) || ! self::isLoopbackHost(EnvVarDefault::resolve($hostIp))) {
                return null;
            }

            return PortMapping::parse(array_diff_key($port, ['host_ip' => true]))?->hostPort;
        }
        if (! is_string($port)) {
            return null;
        }

        $parts = self::splitFields(trim($port));
        if (count($parts) === 3) {
            return self::isLoopbackHost(EnvVarDefault::resolve(trim($parts[0]))) ? self::portField($parts[1]) : null;
        }
        if (count($parts) !== 2) {
            return null;
        }
        [$host, $hostPort] = self::hostAndPortOf(EnvVarDefault::resolve(trim($parts[0])));

        return $host !== null && self::isLoopbackHost($host) ? $hostPort : null;
    }

    /** A port field's number, or null when it names no number (a variable with no default, a range's text). */
    private static function portField(string $field): ?int
    {
        $port = explode('/', trim($field))[0];

        return ctype_digit($port) ? (int) $port : null;
    }

    /**
     * A resolved host field's address and port: `127.0.0.1:8080` gives both, a bare address or a bare
     * port gives null for the other.
     *
     * @return array{0: ?string, 1: ?int}
     */
    private static function hostAndPortOf(string $field): array
    {
        $pieces = explode(':', trim($field));
        if (count($pieces) !== 2 || ! ctype_digit($pieces[1])) {
            return [null, null];
        }

        return [$pieces[0], (int) $pieces[1]];
    }

    /**
     * Whether a service publishes a port the site could be served on, once
     * its host-port variables are defaulted.
     *
     * @param  array<string, mixed>  $service
     * @param  array<string, list<?string>|string>  $env  what compose may interpolate the file with
     */
    public static function publishesWebPort(array $service, array $env = []): bool
    {
        $ports = self::withHostNetworkPortPublished($service, $env)['ports'] ?? null;
        foreach (is_array($ports) ? $ports : [] as $port) {
            $mapping = PortMapping::parse(is_string($port) ? self::withDefaultedHostPort($port) : $port);
            if ($mapping !== null && ! InternalPorts::coversBinding($mapping, $service)) {
                return true;
            }
        }

        return false;
    }

    /**
     * `${HTTP_WEB_PORT}:80` with the variable unset publishes on a random host port, so it defaults to
     * the container port, `${HTTP_WEB_PORT:-80}:80`, and an operator who sets it still chooses.
     */
    private static function withDefaultedHostPort(string $port): string
    {
        $parts = self::splitFields(trim($port));
        $count = count($parts);
        if ($count < 2 || $count > 3) {
            return $port;
        }
        $host = trim($parts[$count - 2]);
        $container = explode('/', $parts[$count - 1])[0];
        if (preg_match('/^\$\{?([A-Za-z_][A-Za-z0-9_]*)\}?$/', $host, $m) !== 1 || ! ctype_digit(trim($container))) {
            return $port;
        }
        $parts[$count - 2] = '${'.$m[1].':-'.trim($container).'}';

        return implode(':', $parts);
    }

    /** The host port an entry publishes, on whatever address. */
    private static function anyHostPort(mixed $port): ?int
    {
        if (is_string($port)) {
            $port = (string) preg_replace('/^\s*\[[^\]]*\]:/', '', self::withDefaultedHostPort($port));
            $parts = self::splitFields(trim($port));
            if (count($parts) === 3) {
                array_shift($parts);
                $port = implode(':', $parts);
            }
        } elseif (is_array($port)) {
            unset($port['host_ip']);
        }

        return PortMapping::parse($port)?->hostPort;
    }

    /** `[::]:8080:80`, or the long form with `host_ip: "::"`. */
    private static function isIpv6Wildcard(mixed $port): bool
    {
        if (is_string($port)) {
            return preg_match(self::IPV6_WILDCARD, $port) === 1;
        }

        return is_array($port) && trim((string) ($port['host_ip'] ?? ''), '[] ') === '::';
    }

    /**
     * The same entry without its loopback host, ports as written: `127.0.0.1:8080:80` becomes `8080:80`, the long
     * form loses `host_ip`, and `${HOST_PORT:-127.0.0.1:8080}:80` keeps its variable while only the default
     * loses the address, so an operator who sets it still chooses.
     */
    public static function withoutLoopbackHost(mixed $port): mixed
    {
        if (is_array($port)) {
            if (isset($port['host_ip']) && self::isLoopbackHost(EnvVarDefault::resolve((string) $port['host_ip']))) {
                unset($port['host_ip']);
            }

            return $port;
        }
        if (! is_string($port)) {
            return $port;
        }
        $port = trim($port);

        if (preg_match('/^\[([^\]]*)\]:(\d.*)$/', $port, $m) === 1) {
            return self::isLoopbackHost($m[1]) ? $m[2] : $port;
        }

        $parts = self::splitFields($port);
        if (count($parts) === 3 && self::isLoopbackHost(EnvVarDefault::resolve($parts[0]))) {
            return $parts[1].':'.$parts[2];
        }
        if (count($parts) === 2 && ($default = self::withoutLoopbackFromDefault($parts[0])) !== null) {
            $parts[0] = $default;

            return implode(':', $parts);
        }

        return $port;
    }

    /** `${HOST_PORT:-127.0.0.1:8080}` with only the loopback address dropped: `${HOST_PORT:-8080}`. */
    private static function withoutLoopbackFromDefault(string $host): ?string
    {
        if (preg_match('/^\$\{([A-Za-z_][A-Za-z0-9_]*)(:?-)([^}]*)\}$/', trim($host), $m) !== 1) {
            return null;
        }
        [$address, $port] = self::hostAndPortOf($m[3]);
        if ($address === null || ! self::isLoopbackHost($address)) {
            return null;
        }

        return '${'.$m[1].$m[2].$port.'}';
    }

    /**
     * A compose port entry's colon-separated fields.
     *
     * @return list<string>
     */
    private static function splitFields(string $port): array
    {
        return PortMapping::splitFields($port);
    }

    private static function isLoopbackHost(string $host): bool
    {
        return PortMapping::isLoopbackHost($host);
    }

    /**
     * Top-level volumes mount a path of their own, and a service only names them, so its mount
     * checks never see it: each keeps its name and loses `driver_opts` unless they are a tmpfs
     * whatever compose interpolates them to.
     *
     * @param  array<string, mixed>  $compose
     * @param  array<string, list<?string>|string>  $env
     * @return array{0: array<string, mixed>, 1: list<string>} the file, and what was removed
     */
    public static function withoutVolumeDriverOptions(array $compose, array $env = []): array
    {
        $removed = [];
        foreach ((is_array($compose['volumes'] ?? null) ? $compose['volumes'] : []) as $name => $volume) {
            $options = is_array($volume) ? ($volume['driver_opts'] ?? null) : null;
            if ($options !== null && ! self::isTmpfsDriverOptions($options, $env)) {
                unset($compose['volumes'][$name]['driver_opts']);
                $removed[] = "volume {$name}: driver_opts";
            }
        }

        return [$compose, $removed];
    }

    /** @param  array<string, list<?string>|string>  $env */
    private static function isTmpfsDriverOptions(mixed $options, array $env): bool
    {
        if (! is_array($options) || ! is_scalar($options['type'] ?? '') || ! is_scalar($options['o'] ?? '')) {
            return false;
        }
        $types = ComposeInterpolation::candidates((string) ($options['type'] ?? ''), $env);
        $mountOptions = ComposeInterpolation::candidates((string) ($options['o'] ?? ''), $env);
        if ($types === null || $mountOptions === null) {
            return false;
        }

        return array_filter($types, static fn (string $type): bool => strtolower(trim($type)) !== 'tmpfs') === []
            && array_filter($mountOptions, static fn (string $o): bool => preg_match('/(^|,)\s*r?bind\s*(,|$)/i', $o) === 1) === [];
    }

    /**
     * Only the isolation part of {@see harden()}: no limits or defaults, so a
     * compose override that sets none does not start overriding its base.
     *
     * @param  array<string, mixed>  $service
     * @param  array<string, list<?string>|string>  $env
     * @return array<string, mixed>
     */
    public static function withoutEscapes(array $service, array $env = [], ?string $accountUser = null, ?string $projectDir = null): array
    {
        foreach (self::FORBIDDEN_KEYS as $key) {
            unset($service[$key]);
        }
        $service = self::withoutPrivilegedHooks($service);
        $service = self::withDomainInHostname($service);
        $service = self::withSafeCapabilities($service);
        $service = self::withoutMemlockUlimit($service);
        $service = self::withNofileWithinAccount($service);
        $service = self::withNamespacedSysctls($service);
        if (self::mayShareTheHostNetwork($service, $env)) {
            unset($service['network_mode']);
        }

        $service = self::withoutForbiddenEnvFiles($service, $env, $accountUser, $projectDir);
        $service = self::withoutForbiddenBuildSources($service, $env, $accountUser, $projectDir);

        return self::withoutForbiddenMounts($service, $env, $accountUser, $projectDir);
    }

    /**
     * Compose reads every `env_file:` as the account and puts each of its lines into the service's environment, so a
     * file outside the project (`/etc/passwd`) would be read into the app. The same sources a bind may name
     * ({@see MountSourcePolicy}); a removed entry is reported by {@see forbiddenEnvFiles()}.
     *
     * @param  array<string, mixed>  $service
     * @param  array<string, list<?string>|string>  $env
     * @return array<string, mixed>
     */
    private static function withoutForbiddenEnvFiles(array $service, array $env, ?string $accountUser, ?string $projectDir): array
    {
        if (! array_key_exists('env_file', $service)) {
            return $service;
        }
        $entries = self::envFileEntries($service['env_file']);
        $kept = array_values(array_filter(
            $entries,
            static fn (mixed $entry): bool => ! self::isForbiddenEnvFile($entry, $env, $accountUser, $projectDir)
        ));
        if (count($kept) === count($entries)) {
            return $service;
        }

        return self::withListOrWithout($service, 'env_file', $kept);
    }

    /**
     * The service's `env_file:` paths {@see withoutEscapes()} removes, as written.
     *
     * @param  array<string, mixed>  $service
     * @param  array<string, list<?string>|string>  $env
     * @return list<string>
     */
    public static function forbiddenEnvFiles(array $service, array $env = [], ?string $accountUser = null, ?string $projectDir = null): array
    {
        $forbidden = [];
        foreach (self::envFileEntries($service['env_file'] ?? null) as $entry) {
            if (self::isForbiddenEnvFile($entry, $env, $accountUser, $projectDir)) {
                $forbidden[] = (string) self::envFilePath($entry);
            }
        }

        return $forbidden;
    }

    /**
     * `env_file: path`, a list of paths, or of `{path, required}` maps.
     *
     * @return list<mixed>
     */
    private static function envFileEntries(mixed $value): array
    {
        $value = self::untagged($value);
        if ($value === null) {
            return [];
        }

        return is_array($value) && array_is_list($value) ? $value : [$value];
    }

    private static function envFilePath(mixed $entry): ?string
    {
        $entry = self::untagged($entry);
        $path = self::untagged(is_array($entry) ? ($entry['path'] ?? null) : $entry);

        return is_string($path) ? $path : null;
    }

    /** @param  array<string, list<?string>|string>  $env */
    private static function isForbiddenEnvFile(mixed $entry, array $env, ?string $accountUser, ?string $projectDir): bool
    {
        $path = self::envFilePath($entry);

        return $path !== null && trim($path) !== ''
            && MountSourcePolicy::isForbiddenPathIn($path, $env, $accountUser, $projectDir);
    }

    /**
     * Compose hands the builder a build's context, Dockerfile and additional contexts as files the account reads, so
     * one outside the project is copied into the image: the same sources a bind may name ({@see MountSourcePolicy}).
     * A context outside gives way to the checkout, a Dockerfile to the context's own, and an additional context goes.
     *
     * @param  array<string, mixed>  $service
     * @param  array<string, list<?string>|string>  $env
     * @return array<string, mixed>
     */
    private static function withoutForbiddenBuildSources(array $service, array $env, ?string $accountUser, ?string $projectDir): array
    {
        if (! array_key_exists('build', $service)) {
            return $service;
        }
        [$build, $removed] = self::buildWithoutForbiddenSources($service['build'], $env, $accountUser, $projectDir);
        if ($removed !== []) {
            $service['build'] = $build;
        }

        return $service;
    }

    /**
     * The service's build sources {@see withoutEscapes()} removes, as written.
     *
     * @param  array<string, mixed>  $service
     * @param  array<string, list<?string>|string>  $env
     * @return list<string>
     */
    public static function forbiddenBuildSources(array $service, array $env = [], ?string $accountUser = null, ?string $projectDir = null): array
    {
        return array_key_exists('build', $service)
            ? self::buildWithoutForbiddenSources($service['build'], $env, $accountUser, $projectDir)[1]
            : [];
    }

    /**
     * @param  array<string, list<?string>|string>  $env
     * @return array{0: mixed, 1: list<string>} the build, and what was removed from it
     */
    private static function buildWithoutForbiddenSources(mixed $build, array $env, ?string $accountUser, ?string $projectDir): array
    {
        $tag = $build instanceof TaggedValue ? $build->getTag() : null;
        $build = self::untagged($build);
        if (is_string($build)) {
            $build = ['context' => $build];
        }
        if (! is_array($build)) {
            return [$build, []];
        }
        $forbidden = static fn (string $source): bool => self::isForbiddenBuildSource($source, $env, $accountUser, $projectDir);
        $forbiddenDockerfile = static fn (string $context, string $dockerfile): bool => self::isForbiddenDockerfile($context, $dockerfile, $env, $accountUser, $projectDir);
        $removed = [];

        $build = self::withoutForbiddenContext($build, $forbidden, $removed);
        $build = self::withoutForbiddenDockerfile($build, $forbiddenDockerfile, $removed);
        $build = self::withoutForbiddenAdditionalContexts($build, $forbidden, $removed);

        return [self::retagged($tag, $build), $removed];
    }

    /**
     * @param  array<mixed>  $build
     * @param  \Closure(string): bool  $forbidden
     * @param  list<string>  $removed
     * @return array<mixed>
     */
    private static function withoutForbiddenContext(array $build, \Closure $forbidden, array &$removed): array
    {
        $context = self::untagged($build['context'] ?? null);
        if (is_string($context) && $forbidden($context)) {
            $removed[] = "build context {$context}";
            $build['context'] = '.';
        }

        return $build;
    }

    /**
     * The Dockerfile is read from the context it names, so it is checked against that context; a remote context holds it.
     *
     * @param  array<mixed>  $build
     * @param  \Closure(string, string): bool  $forbidden  given the context and the Dockerfile
     * @param  list<string>  $removed
     * @return array<mixed>
     */
    private static function withoutForbiddenDockerfile(array $build, \Closure $forbidden, array &$removed): array
    {
        $context = is_string($build['context'] ?? null) && trim($build['context']) !== '' ? trim($build['context']) : '.';
        $dockerfile = self::untagged($build['dockerfile'] ?? null);
        if (is_string($dockerfile) && trim($dockerfile) !== '' && ! self::isRemoteBuildSource($context)
            && $forbidden($context, trim($dockerfile))
        ) {
            $removed[] = "build dockerfile {$dockerfile}";
            unset($build['dockerfile']);
        }

        return $build;
    }

    /**
     * @param  array<mixed>  $build
     * @param  \Closure(string): bool  $forbidden
     * @param  list<string>  $removed
     * @return array<mixed>
     */
    private static function withoutForbiddenAdditionalContexts(array $build, \Closure $forbidden, array &$removed): array
    {
        $additional = self::untagged($build['additional_contexts'] ?? null);
        if (! is_array($additional)) {
            return $build;
        }

        $kept = [];
        foreach ($additional as $key => $entry) {
            $source = is_string($key) ? $entry : (is_string($entry) && str_contains($entry, '=') ? explode('=', $entry, 2)[1] : null);
            if (is_string($source) && $forbidden($source)) {
                $removed[] = 'build additional_contexts '.(is_string($key) ? "{$key}={$source}" : $entry);

                continue;
            }
            $kept[$key] = $entry;
        }
        if (count($kept) === count($additional)) {
            return $build;
        }
        if ($kept === []) {
            unset($build['additional_contexts']);
        } else {
            $build['additional_contexts'] = array_is_list($additional) ? array_values($kept) : $kept;
        }

        return $build;
    }

    /**
     * A git or HTTP URL, an image (`docker-image://`) or another service's image (`service:`) is no path on the host,
     * and read as one it stays in the checkout, so only one that climbs out is refused; an OCI layout is a host
     * directory under a URL.
     *
     * @param  array<string, list<?string>|string>  $env
     */
    private static function isForbiddenBuildSource(string $source, array $env, ?string $accountUser, ?string $projectDir): bool
    {
        $candidates = ComposeInterpolation::candidates($source, $env);
        if ($candidates === null) {
            return ! self::isRemoteBuildSource($source);
        }

        return preg_grep('#^\s*oci-layout://#i', $candidates) !== []
            || MountSourcePolicy::isAnyForbiddenPath($candidates, $accountUser, $projectDir);
    }

    private static function isRemoteBuildSource(string $source): bool
    {
        return preg_match('#^([a-z][a-z0-9+.-]*://|git@|service:)#i', trim($source)) === 1
            && preg_match('#^oci-layout://#i', trim($source)) !== 1;
    }

    /**
     * Compose reads a relative Dockerfile from the context, whichever values the two take.
     *
     * @param  array<string, list<?string>|string>  $env
     */
    private static function isForbiddenDockerfile(string $context, string $dockerfile, array $env, ?string $accountUser, ?string $projectDir): bool
    {
        $contexts = ComposeInterpolation::candidates($context, $env);
        $dockerfiles = ComposeInterpolation::candidates($dockerfile, $env);
        if ($contexts === null || $dockerfiles === null) {
            return true;
        }
        $paths = [];
        foreach ($dockerfiles as $file) {
            foreach (str_starts_with(trim($file), '/') ? [''] : $contexts as $from) {
                $paths[] = trim($from) === '' ? $file : rtrim(MountSourcePolicy::asPath($from), '/').'/'.trim($file);
            }
        }

        return MountSourcePolicy::isAnyForbiddenPath($paths, $accountUser, $projectDir);
    }

    /**
     * `domainname` folded into `hostname` as one FQDN. Under sysbox the account's seccomp filter refuses
     * setdomainname(2) but allows sethostname(2), so runc fails the container with "setdomainname: operation
     * not permitted"; an FQDN hostname gives `hostname -f` the same answer. Without a hostname, or when the
     * FQDN would pass the kernel's 64-byte limit, the domain is only dropped.
     *
     * @param  array<string, mixed>  $service
     * @return array<string, mixed>
     */
    private static function withDomainInHostname(array $service): array
    {
        if (! array_key_exists('domainname', $service)) {
            return $service;
        }

        $domain = is_scalar($service['domainname']) ? trim((string) $service['domainname'], " \t.") : '';
        unset($service['domainname']);
        $hostname = is_scalar($service['hostname'] ?? null) ? trim((string) $service['hostname']) : '';
        if ($domain === '' || $hostname === '' || str_contains($hostname, '.')) {
            return $service;
        }

        $fqdn = $hostname.'.'.$domain;
        if (! str_contains($fqdn, '$') && strlen($fqdn) > self::MAX_HOSTNAME_LENGTH) {
            return $service;
        }
        $service['hostname'] = $fqdn;

        return $service;
    }

    /**
     * @param  array<string, mixed>  $service
     * @param  array<string, list<?string>|string>  $env
     * @return array<string, mixed>
     */
    private static function withoutForbiddenMounts(array $service, array $env, ?string $accountUser, ?string $projectDir): array
    {
        if (! is_array($service['volumes'] ?? null)) {
            return $service;
        }
        $kept = array_values(array_filter(
            $service['volumes'],
            static fn ($volume): bool => ! MountSourcePolicy::isForbiddenMount($volume, $env, $accountUser, $projectDir)
        ));

        return self::withListOrWithout($service, 'volumes', $kept);
    }

    /**
     * $service with $key set to $value, or without $key when $value is empty:
     * an empty PHP array dumps as `{  }`, a map Compose refuses where it wants a list.
     *
     * @param  array<string, mixed>  $service
     * @return array<string, mixed>
     */
    private static function withListOrWithout(array $service, string $key, mixed $value): array
    {
        if ($value === []) {
            unset($service[$key]);
        } else {
            $service[$key] = $value;
        }

        return $service;
    }

    /**
     * What {@see withoutEscapes()} would take from a service that should already have been through it, such as a
     * run file the account can rewrite: each forbidden key, host networking, a capability or sysctl outside the
     * allowlists, and every mount, env file and build source outside the project.
     *
     * @param  array<string, mixed>  $service
     * @param  array<string, list<?string>|string>  $env
     * @return list<string>
     */
    public static function escapesIn(array $service, array $env = [], ?string $accountUser = null, ?string $projectDir = null): array
    {
        $escapes = array_values(array_intersect(self::FORBIDDEN_KEYS, array_keys($service)));
        if (self::mayShareTheHostNetwork($service, $env)) {
            $escapes[] = 'network_mode: host';
        }
        foreach (array_keys(self::privilegedHooks($service)) as $hook) {
            $escapes[] = "{$hook}: privileged";
        }
        foreach (self::capabilitiesBeyondDefaults($service) as $capability) {
            $escapes[] = "cap_add {$capability}";
        }
        foreach (self::sysctlsNotNamespaced($service) as $sysctl) {
            $escapes[] = "sysctl {$sysctl}";
        }
        foreach (self::forbiddenMounts($service, $env, $accountUser, $projectDir) as $mount) {
            $escapes[] = "volume {$mount}";
        }
        foreach (self::forbiddenEnvFiles($service, $env, $accountUser, $projectDir) as $file) {
            $escapes[] = "env_file {$file}";
        }

        return [...$escapes, ...self::forbiddenBuildSources($service, $env, $accountUser, $projectDir)];
    }

    /**
     * A hook still runs, with what its container may do and no more.
     *
     * @param  array<string, mixed>  $service
     * @return array<string, mixed>
     */
    private static function withoutPrivilegedHooks(array $service): array
    {
        foreach (self::privilegedHooks($service) as $name => $indexes) {
            $hooks = self::untagged($service[$name]);
            foreach ($indexes as $index) {
                $hook = self::untagged($hooks[$index]);
                unset($hook['privileged']);
                $hooks[$index] = self::retagged(self::tagOf($hooks[$index]), $hook);
            }
            $service[$name] = self::retagged(self::tagOf($service[$name]), $hooks);
        }

        return $service;
    }

    /**
     * @param  array<string, mixed>  $service
     * @return array<string, list<array-key>> hook name => which of its entries may be privileged
     */
    private static function privilegedHooks(array $service): array
    {
        $privileged = [];
        foreach (self::LIFECYCLE_HOOKS as $name) {
            $hooks = self::untagged($service[$name] ?? null);
            foreach (is_array($hooks) ? $hooks : [] as $index => $hook) {
                $hook = self::untagged($hook);
                if (is_array($hook) && ! in_array(self::untagged($hook['privileged'] ?? false), [false, 'false'], true)) {
                    $privileged[$name][] = $index;
                }
            }
        }

        return $privileged;
    }

    /**
     * `network_mode` as Compose will read it: a variable that may become `host`, or one that cannot be told, counts.
     *
     * @param  array<string, mixed>  $service
     * @param  array<string, list<?string>|string>  $env
     */
    private static function mayShareTheHostNetwork(array $service, array $env): bool
    {
        $mode = $service['network_mode'] ?? null;
        if (! is_string($mode)) {
            return false;
        }
        $candidates = ComposeInterpolation::candidates($mode, $env);

        return $candidates === null || in_array('host', array_map(static fn (string $c): string => strtolower(trim($c)), $candidates), true);
    }

    /**
     * @param  array<string, mixed>  $service
     * @return list<string>
     */
    private static function capabilitiesBeyondDefaults(array $service): array
    {
        $requested = is_string($service['cap_add'] ?? null) ? [$service['cap_add']] : (array) ($service['cap_add'] ?? []);

        return array_values(array_filter(
            array_map(static fn (mixed $capability): string => is_string($capability) ? trim($capability) : (string) json_encode($capability), $requested),
            static fn (string $capability): bool => ! in_array(preg_replace('/^CAP_/', '', strtoupper($capability)), self::DEFAULT_CAPABILITIES, true)
        ));
    }

    /**
     * @param  array<string, mixed>  $service
     * @return list<string>
     */
    private static function sysctlsNotNamespaced(array $service): array
    {
        $names = [];
        foreach ((array) ($service['sysctls'] ?? []) as $key => $value) {
            $name = self::sysctlName($key, $value);
            if (! in_array($name, self::NAMESPACED_SYSCTLS, true)) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * The service's mounts {@see withoutEscapes()} removes, as written.
     *
     * @param  array<string, mixed>  $service
     * @param  array<string, list<?string>|string>  $env
     * @return list<string>
     */
    public static function forbiddenMounts(array $service, array $env = [], ?string $accountUser = null, ?string $projectDir = null): array
    {
        $forbidden = [];
        foreach (is_array($service['volumes'] ?? null) ? $service['volumes'] : [] as $volume) {
            if (MountSourcePolicy::isForbiddenMount($volume, $env, $accountUser, $projectDir)) {
                $volume = self::untagged($volume);
                $forbidden[] = is_string($volume) ? $volume : (string) json_encode($volume, JSON_UNESCAPED_SLASHES);
            }
        }

        return $forbidden;
    }

    /**
     * Secrets/configs whose `file:` is or interpolates to a forbidden source, which Compose bind-mounts into
     * each service naming it; removed with their references, or Compose fails "refers to undefined secret".
     *
     * @param  array<string, mixed>  $compose
     * @param  array<string, list<?string>|string>  $env
     * @return array{0: array<string, mixed>, 1: list<string>} the file, and what was removed
     */
    public static function withoutUnsafeFileSources(array $compose, array $env = [], ?string $accountUser = null, ?string $projectDir = null): array
    {
        $removed = [];
        foreach (['secrets', 'configs'] as $section) {
            [$compose, $removedFromSection] = self::withoutUnsafeFileSourcesIn($section, $compose, $env, $accountUser, $projectDir);
            $removed = [...$removed, ...$removedFromSection];
        }

        return [$compose, $removed];
    }

    /**
     * One top-level `secrets:` or `configs:` block; an override's tag on it
     * (`!override`) is kept and is no way around the check.
     *
     * @param  array<string, mixed>  $compose
     * @param  array<string, list<?string>|string>  $env
     * @return array{0: array<string, mixed>, 1: list<string>}
     */
    private static function withoutUnsafeFileSourcesIn(string $section, array $compose, array $env, ?string $accountUser, ?string $projectDir): array
    {
        $block = $compose[$section] ?? null;
        $entries = self::untagged($block);
        if (! is_array($entries)) {
            return [$compose, []];
        }
        $names = [];
        $removed = [];
        foreach ($entries as $name => $entry) {
            $file = self::fileOfEntry($entry);
            if ($file !== null && MountSourcePolicy::isForbiddenPathIn($file, $env, $accountUser, $projectDir)) {
                unset($entries[$name]);
                $names[] = (string) $name;
                $removed[] = rtrim($section, 's')." {$name}: file {$file}";
            }
        }
        if ($names !== []) {
            $compose[$section] = self::retagged(self::tagOf($block), $entries);
            $compose = self::withoutReferencesTo($compose, $section, $names);
        }

        return [$compose, $removed];
    }

    /** A secret's or config's `file:`, or null when it names none; `file: !override /x` is still /x. */
    private static function fileOfEntry(mixed $entry): ?string
    {
        $entry = self::untagged($entry);
        $file = self::untagged(is_array($entry) ? ($entry['file'] ?? null) : null);

        return is_string($file) ? $file : null;
    }

    /**
     * Each service's `secrets:`/`configs:` without the named entries, in both
     * the short (`- pw`) and the long (`- source: pw`) form.
     *
     * @param  array<string, mixed>  $compose
     * @param  list<string>  $names
     * @return array<string, mixed>
     */
    private static function withoutReferencesTo(array $compose, string $section, array $names): array
    {
        if (! is_array($compose['services'] ?? null)) {
            return $compose;
        }
        foreach ($compose['services'] as $serviceName => $service) {
            $pruned = self::serviceWithoutReferencesTo($service, $section, $names);
            if ($pruned !== null) {
                $compose['services'][$serviceName] = $pruned;
            }
        }

        return $compose;
    }

    /**
     * The service without references to $names, or null when it had none.
     *
     * @param  list<string>  $names
     */
    private static function serviceWithoutReferencesTo(mixed $taggedService, string $section, array $names): mixed
    {
        $service = self::untagged($taggedService);
        $taggedList = is_array($service) ? ($service[$section] ?? null) : null;
        $list = self::untagged($taggedList);
        if (! is_array($list)) {
            return null;
        }
        $kept = array_values(array_filter(
            $list,
            static fn (mixed $ref): bool => ! in_array(is_array($ref) ? ($ref['source'] ?? null) : $ref, $names, true)
        ));
        if (count($kept) === count($list)) {
            return null;
        }
        $service = self::withListOrWithout($service, $section, $kept === [] ? [] : self::retagged(self::tagOf($taggedList), $kept));

        return self::retagged(self::tagOf($taggedService), $service);
    }

    private static function tagOf(mixed $value): ?string
    {
        return $value instanceof TaggedValue ? $value->getTag() : null;
    }

    private static function untagged(mixed $value): mixed
    {
        return $value instanceof TaggedValue ? $value->getValue() : $value;
    }

    private static function retagged(?string $tag, mixed $value): mixed
    {
        return $tag === null ? $value : new TaggedValue($tag, $value);
    }

    /**
     * True when the service asks for a locked-memory ulimit, which
     * {@see withoutEscapes()} removes.
     *
     * @param  array<string, mixed>  $service
     */
    public static function requestsMemlockUlimit(array $service): bool
    {
        return is_array($service['ulimits'] ?? null) && array_key_exists('memlock', $service['ulimits']);
    }

    /**
     * An account cannot raise RLIMIT_MEMLOCK above its own 8 MB, so runc refuses Elasticsearch's
     * documented `memlock: -1`; dropping it leaves the account's limit, which any request gets anyway.
     *
     * @param  array<string, mixed>  $service
     * @return array<string, mixed>
     */
    private static function withoutMemlockUlimit(array $service): array
    {
        if (! self::requestsMemlockUlimit($service)) {
            return $service;
        }

        unset($service['ulimits']['memlock']);

        return self::withListOrWithout($service, 'ulimits', $service['ulimits']);
    }

    /**
     * `nofile` above the account's own hard limit lowered to it, so the service gets what it could have
     * anyway instead of a raw OCI error. -1 (unlimited) counts as above.
     *
     * @param  array<string, mixed>  $service
     * @return array<string, mixed>
     */
    private static function withNofileWithinAccount(array $service): array
    {
        $nofile = is_array($service['ulimits'] ?? null) ? ($service['ulimits']['nofile'] ?? null) : null;
        if (is_array($nofile)) {
            foreach (['soft', 'hard'] as $bound) {
                if (isset($nofile[$bound]) && is_numeric($nofile[$bound])) {
                    $nofile[$bound] = self::nofileWithinAccount((int) $nofile[$bound]);
                }
            }
        } elseif (is_numeric($nofile)) {
            $nofile = self::nofileWithinAccount((int) $nofile);
        } else {
            return $service;
        }
        $service['ulimits']['nofile'] = $nofile;

        return $service;
    }

    private static function nofileWithinAccount(int $value): int
    {
        return $value < 0 || $value > self::MAX_NOFILE ? self::MAX_NOFILE : $value;
    }

    /**
     * Keeps the `cap_add` entries in {@see DEFAULT_CAPABILITIES}, so a service that drops everything and
     * adds back CHOWN/SETUID/SETGID can still drop to its own user; one with a {@see DEFAULT_STAND_INS}
     * entry is replaced by it. ALL, SYS_ADMIN and the rest go.
     *
     * @param  array<string, mixed>  $service
     * @return array<string, mixed>
     */
    private static function withSafeCapabilities(array $service): array
    {
        if (! array_key_exists('cap_add', $service)) {
            return $service;
        }

        $requested = is_string($service['cap_add']) ? [$service['cap_add']] : (array) $service['cap_add'];

        return self::withListOrWithout($service, 'cap_add', self::defaultCapabilitiesIn($requested));
    }

    /**
     * @param  array<mixed>  $requested
     * @return list<string>
     */
    private static function defaultCapabilitiesIn(array $requested): array
    {
        $kept = [];
        foreach ($requested as $capability) {
            if (! is_string($capability)) {
                continue;
            }
            $bare = preg_replace('/^CAP_/', '', strtoupper(trim($capability)));
            if (in_array($bare, self::DEFAULT_CAPABILITIES, true)) {
                $kept[$bare] ??= trim($capability);
            } elseif (isset(self::DEFAULT_STAND_INS[$bare])) {
                $kept[self::DEFAULT_STAND_INS[$bare]] ??= self::DEFAULT_STAND_INS[$bare];
            }
        }

        return array_values($kept);
    }

    /**
     * `sysctls` as a map or as `key=value` entries, keeping only
     * {@see NAMESPACED_SYSCTLS}; dropped entirely when nothing is left.
     *
     * @param  array<string, mixed>  $service
     * @return array<string, mixed>
     */
    private static function withNamespacedSysctls(array $service): array
    {
        if (! array_key_exists('sysctls', $service)) {
            return $service;
        }

        $sysctls = (array) $service['sysctls'];
        $kept = [];
        foreach ($sysctls as $key => $value) {
            if (in_array(self::sysctlName($key, $value), self::NAMESPACED_SYSCTLS, true)) {
                $kept[$key] = $value;
            }
        }

        return self::withListOrWithout($service, 'sysctls', array_is_list($sysctls) ? array_values($kept) : $kept);
    }

    /**
     * Skipped for a service sharing another's network namespace, which cannot
     * set net.* sysctls, and one that sets the range itself.
     *
     * @param  array<string, mixed>  $service
     * @return array<string, mixed>
     */
    private static function withPingGroupRange(array $service): array
    {
        if (self::sharesAnotherNetworkNamespace($service)) {
            return $service;
        }

        $sysctls = $service['sysctls'] ?? [];
        if (! is_array($sysctls) || self::setsSysctl($sysctls, 'net.ipv4.ping_group_range')) {
            return $service;
        }

        if ($sysctls !== [] && array_is_list($sysctls)) {
            $sysctls[] = 'net.ipv4.ping_group_range='.self::PING_GROUP_RANGE;
        } else {
            $sysctls['net.ipv4.ping_group_range'] = self::PING_GROUP_RANGE;
        }
        $service['sysctls'] = $sysctls;

        return $service;
    }

    /**
     * An account's containers resolve `localhost` to `::1` first, where a server bound to 0.0.0.0 refuses, and
     * busybox wget tries no other address: Sail's meilisearch check never passed.
     *
     * @param  array<string, mixed>  $service
     * @return array<string, mixed>
     */
    private static function withIpv4LoopbackHealthcheck(array $service): array
    {
        $test = is_array($service['healthcheck'] ?? null) ? ($service['healthcheck']['test'] ?? null) : null;
        if (is_string($test)) {
            $service['healthcheck']['test'] = self::withIpv4LoopbackUrl($test);
        } elseif (is_array($test)) {
            $service['healthcheck']['test'] = array_map(
                static fn ($part) => is_string($part) ? self::withIpv4LoopbackUrl($part) : $part,
                $test
            );
        }

        return $service;
    }

    private static function withIpv4LoopbackUrl(string $command): string
    {
        return (string) preg_replace(self::LOCALHOST_URL_HOST, '127.0.0.1', $command);
    }

    /** @param array<string, mixed> $service */
    private static function sharesAnotherNetworkNamespace(array $service): bool
    {
        return preg_match('/^(service|container):/', (string) ($service['network_mode'] ?? '')) === 1;
    }

    /** @param array<mixed> $sysctls */
    private static function setsSysctl(array $sysctls, string $name): bool
    {
        foreach ($sysctls as $key => $value) {
            if (self::sysctlName($key, $value) === $name) {
                return true;
            }
        }

        return false;
    }

    /** A sysctl's name, from a map key or a `key=value` list entry. */
    private static function sysctlName(int|string $key, mixed $value): string
    {
        return trim(is_string($key) ? $key : (is_string($value) ? explode('=', $value, 2)[0] : ''));
    }

    /**
     * `unless-stopped` for a service that publishes a port and names no policy; one publishing none,
     * such as a `wp shell` helper, keeps compose's default and exits instead of restarting forever.
     * `always` becomes `unless-stopped`: both bring a crashed service back, but `always` also starts a service the
     * client stopped again whenever the account's runtime restarts.
     *
     * @see ComposeHarden::applyReporting() which gives the policy to services others depend on
     *
     * @param  array<string, mixed>  $service
     * @return array<string, mixed>
     */
    public static function withRestartPolicy(array $service): array
    {
        $restart = $service['restart'] ?? null;
        if ($restart === 'always') {
            $service['restart'] = 'unless-stopped';

            return $service;
        }
        if ($restart !== null && $restart !== '' && $restart !== false) {
            return $service;
        }
        if (empty($service['ports'])) {
            unset($service['restart']);
        } else {
            $service['restart'] = 'unless-stopped';
        }

        return $service;
    }

    /**
     * Docker's json-file driver keeps a container's log forever, inside the account's quota. A service
     * naming another driver, or sizing its own, is left as it is.
     *
     * @param  array<string, mixed>  $service
     * @return array<string, mixed>
     */
    public static function withLogRotation(array $service): array
    {
        $logging = $service['logging'] ?? null;
        if ($logging === null) {
            $service['logging'] = ['driver' => 'json-file', 'options' => self::LOG_OPTIONS];

            return $service;
        }
        $driver = is_array($logging) ? ($logging['driver'] ?? 'json-file') : null;
        if ($driver !== 'json-file') {
            return $service;
        }
        $options = is_array($logging['options'] ?? null) ? $logging['options'] : [];
        if (! isset($options['max-size'])) {
            $service['logging']['options'] = $options + self::LOG_OPTIONS;
        }

        return $service;
    }

    /**
     * `deploy.resources` moved into `mem_limit` / `cpus` / `pids_limit`: both with different values fail
     * the project with `can't set distinct values`. Other `deploy:` keys are Swarm's and inert here.
     *
     * @param  array<string, mixed>  $service
     * @return array<string, mixed>
     */
    private static function withoutDeployResources(array $service): array
    {
        $deploy = $service['deploy'] ?? null;
        if (! is_array($deploy) || ! is_array($deploy['resources'] ?? null)) {
            return $service;
        }

        $service = self::withResourcesFrom($service, $deploy['resources']);
        unset($deploy['resources']);

        return self::withListOrWithout($service, 'deploy', $deploy);
    }

    /**
     * `deploy.resources` limits and memory reservation as service keys, where
     * the service does not already set them.
     *
     * @param  array<string, mixed>  $service
     * @param  array<mixed>  $resources
     * @return array<string, mixed>
     */
    private static function withResourcesFrom(array $service, array $resources): array
    {
        $limits = is_array($resources['limits'] ?? null) ? $resources['limits'] : [];
        foreach (['memory' => 'mem_limit', 'cpus' => 'cpus', 'pids' => 'pids_limit'] as $from => $to) {
            if (isset($limits[$from]) && ! isset($service[$to])) {
                $service[$to] = $limits[$from];
            }
        }

        $reservation = $resources['reservations']['memory'] ?? null;
        if ($reservation !== null && ! isset($service['mem_reservation'])) {
            $service['mem_reservation'] = $reservation;
        }

        return $service;
    }

    /**
     * @param  array<string, mixed>  $service
     * @param  array<string, list<?string>|string>  $env
     * @return array<string, mixed>
     */
    private static function withMemoryLimit(string $name, array $service, ?int $accountMemoryMb = null, array $env = []): array
    {
        if (! isset($service['mem_limit']) && ! isset($service['mem_reservation'])) {
            $service['mem_limit'] = ServiceLimits::memoryFor($name, $service, $accountMemoryMb);
        }

        return self::withMemoryHeldToAccount($service, $accountMemoryMb, $env);
    }

    /**
     * A limit or reservation above the account's is held to what the account leaves its services, so the
     * container's own cgroup, and the heap sized from it, match what it can really use.
     *
     * @param  array<string, mixed>  $service
     * @param  array<string, list<?string>|string>  $env
     * @return array<string, mixed>
     */
    private static function withMemoryHeldToAccount(array $service, ?int $accountMemoryMb, array $env): array
    {
        foreach (['mem_limit', 'mem_reservation'] as $key) {
            if (isset($service[$key])) {
                $service[$key] = self::memoryHeldToAccount($service[$key], $accountMemoryMb, $env);
            }
        }

        return $service;
    }

    /**
     * An interpolated size is held only when every value Compose can give it is above the ceiling.
     *
     * @param  mixed  $limit
     * @param  array<string, list<?string>|string>  $env
     * @return mixed
     */
    private static function memoryHeldToAccount($limit, ?int $accountMemoryMb, array $env)
    {
        if (! self::isInterpolated($limit)) {
            return ServiceLimits::heldToAccount($limit, $accountMemoryMb);
        }

        $candidates = ComposeInterpolation::candidates($limit, $env) ?? [];
        $held = array_map(static fn (string $size) => ServiceLimits::heldToAccount($size, $accountMemoryMb), $candidates);
        foreach ($candidates as $i => $size) {
            if ($held[$i] === $size) {
                return $limit;
            }
        }

        return $held[0] ?? $limit;
    }

    /**
     * The smallest size an interpolated limit can take, so the heap fits whichever one Compose picks.
     *
     * @param  mixed  $limit
     * @param  array<string, list<?string>|string>  $env
     * @return mixed
     */
    private static function smallestMemory($limit, array $env)
    {
        if (! self::isInterpolated($limit)) {
            return $limit;
        }

        $sizes = array_map(ServiceLimits::toMegabytes(...), ComposeInterpolation::candidates($limit, $env) ?? []);

        return $sizes === [] || in_array(null, $sizes, true) ? $limit : min($sizes).'m';
    }

    /** @param  mixed  $value */
    private static function isInterpolated($value): bool
    {
        return is_string($value) && str_contains($value, '$');
    }

    /**
     * For a Node service or a local build (stray NODE_OPTIONS elsewhere are inert), appended to the
     * image's own NODE_OPTIONS (Yarn PnP's `--require`), since an `environment:` one replaces it.
     *
     * @param  array<string, mixed>  $service
     * @param  (callable(string): list<string>)|null  $imageEnvironment  an image's `Config.Env`
     * @param  array<string, list<?string>|string>  $env
     * @return array<string, mixed>
     */
    private static function withNodeHeapCap(string $name, array $service, ?int $accountMemoryMb = null, ?callable $imageEnvironment = null, array $env = []): array
    {
        if (ServiceEnvironment::hasKey($service['environment'] ?? null, 'NODE_OPTIONS')) {
            return $service;
        }
        if (! self::shouldCapNodeHeap($name, $service)) {
            return $service;
        }

        $own = $imageEnvironment === null ? null : self::imageNodeOptions($service, $imageEnvironment);
        $limit = $service['mem_limit'] ?? $service['mem_reservation']
            ?? ServiceLimits::memoryFor($name, $service, $accountMemoryMb);
        $heapMb = ServiceLimits::nodeHeapMbFor(self::smallestMemory($limit, $env));

        $ownHeapMb = $own === null ? null : self::ownHeapMb($own);
        if ($ownHeapMb !== null) {
            if ($ownHeapMb <= $heapMb) {
                return $service;
            }

            // The image asks for a heap this container cannot hold (`--max-old-space-size=4096`
            // under a 1536m limit), so V8 grows until the cgroup OOM-kills the process
            // mid-boot. Lowered, not appended:
            // the last --max-old-space-size wins in node.
            $service['environment'] = ServiceEnvironment::withDefaults(
                $service['environment'] ?? [],
                ['NODE_OPTIONS' => self::nodeOptionsWithHeap($own, $heapMb)]
            );

            return $service;
        }

        $cap = '--max-old-space-size='.$heapMb;
        $service['environment'] = ServiceEnvironment::withDefaults(
            $service['environment'] ?? [],
            ['NODE_OPTIONS' => self::nodeOptionsWithCap($own, $cap)]
        );

        return $service;
    }

    /** The largest heap the image asks for, in MB; null when it asks for none. */
    private static function ownHeapMb(string $options): ?int
    {
        if (preg_match_all(self::HEAP_CAP_PATTERN, $options, $m) === 0) {
            return null;
        }

        return max(array_map('intval', $m[1]));
    }

    /** The image's own options, escaped for compose, with every heap cap held to the container's. */
    private static function nodeOptionsWithHeap(string $imageOptions, int $heapMb): string
    {
        return (string) preg_replace(
            self::HEAP_CAP_PATTERN,
            '--max-old-space-size='.$heapMb,
            str_replace('$', '$$', $imageOptions)
        );
    }

    /** The image's own options escaped as `$$`, which compose would interpolate otherwise, then the cap. */
    private static function nodeOptionsWithCap(?string $imageOptions, string $cap): string
    {
        return $imageOptions === null || $imageOptions === '' ? $cap : str_replace('$', '$$', $imageOptions).' '.$cap;
    }

    /**
     * NODE_OPTIONS the service's image sets, or null when none, built locally or unreadable. A
     * `name:tag@digest` reference is looked up by its digest alone.
     *
     * @param  array<string, mixed>  $service
     * @param  callable(string): list<string>  $imageEnvironment
     */
    private static function imageNodeOptions(array $service, callable $imageEnvironment): ?string
    {
        $image = $service['image'] ?? null;
        if (! is_string($image) || $image === '' || isset($service['build'])) {
            return null;
        }
        $image = (string) preg_replace(self::TAG_BEFORE_DIGEST, '', $image);
        foreach ($imageEnvironment($image) as $line) {
            if (is_string($line) && str_starts_with($line, 'NODE_OPTIONS=')) {
                return trim(substr($line, strlen('NODE_OPTIONS=')));
            }
        }

        return null;
    }

    /**
     * A service the project gave no CPU setting shares the account's CPUs at a fraction of one core, so one busy project
     * does not starve the rest. A system project's services are left without that cap: the panel serves every customer
     * from its one container, and at 0.75 of a core its own requests queue behind each other (seconds per page). The
     * account's own CPU limit, when it has one, still applies.
     *
     * @param  array<string, mixed>  $service
     * @return array<string, mixed>
     */
    private static function withProcessLimits(string $name, array $service, bool $systemProject = false): array
    {
        $service = self::withCpuQuotaAsCpus($service);
        if (! $systemProject && ! isset($service['cpus']) && ! isset($service['cpu_count'])) {
            if (self::needsStartPeriodUnderCap($service)) {
                $service['healthcheck']['start_period'] = self::startPeriodUnderCap($name, $service);
            }
            $service['cpus'] = self::isDatabase($name, $service) ? self::DATABASE_CPUS : self::APPLICATION_CPUS;
        }
        $service = self::withCpusWithinHost(self::withoutQuotaBesideCpus($service));
        $service['pids_limit'] ??= self::PIDS_LIMIT;

        return $service;
    }

    /**
     * A quota the service names without `cpus` is the same limit written as `cpus`, so the default is not added beside
     * it: Docker refuses a container with both. An interpolated quota cannot be converted and gets the default instead.
     *
     * @param  array<string, mixed>  $service
     * @return array<string, mixed>
     */
    private static function withCpuQuotaAsCpus(array $service): array
    {
        $quota = self::literalNumber($service['cpu_quota'] ?? null);
        if (isset($service['cpus']) || isset($service['cpu_count']) || $quota === null || $quota <= 0) {
            return $service;
        }
        $period = self::literalNumber($service['cpu_period'] ?? null);
        $cpus = $quota / ($period !== null && $period > 0 ? $period : self::DEFAULT_CPU_PERIOD);
        unset($service['cpu_quota'], $service['cpu_period']);
        $service['cpus'] = self::cpusValue(max(HostCpus::MIN, $cpus));

        return $service;
    }

    /**
     * Docker refuses `cpus` together with `cpu_quota` or `cpu_period` ("Conflicting options"); `cpus` sets both itself,
     * so it is the one kept. A `cpus` of 0 or below sets neither and leaves them as written.
     *
     * @param  array<string, mixed>  $service
     * @return array<string, mixed>
     */
    private static function withoutQuotaBesideCpus(array $service): array
    {
        if (! isset($service['cpus'])) {
            return $service;
        }
        $cpus = self::literalNumber($service['cpus']);
        if ($cpus === null || $cpus > 0) {
            unset($service['cpu_quota'], $service['cpu_period']);
        }

        return $service;
    }

    /**
     * Docker takes 0.01 up to the host's CPU count and refuses the container otherwise, as `mem_limit` is held to the
     * account rather than failing the deploy. An interpolated value, or one when the count is unknown, is left as written.
     *
     * @param  array<string, mixed>  $service
     * @return array<string, mixed>
     */
    private static function withCpusWithinHost(array $service): array
    {
        $cpus = self::literalNumber($service['cpus'] ?? null);
        if ($cpus === null || $cpus <= 0) {
            return $service;
        }
        $hostCpus = HostCpus::count();
        if ($hostCpus !== null && $cpus > $hostCpus) {
            $service['cpus'] = (string) $hostCpus;
        } elseif ($cpus < HostCpus::MIN) {
            $service['cpus'] = self::cpusValue(HostCpus::MIN);
        }

        return $service;
    }

    private static function literalNumber(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }

        return is_string($value) && is_numeric(trim($value)) ? (float) trim($value) : null;
    }

    private static function cpusValue(float $cpus): string
    {
        return rtrim(rtrim(number_format($cpus, 3, '.', ''), '0'), '.');
    }

    /**
     * A healthcheck tuned for an unthrottled container on a CPU-capped service (`retries: 1`, no start
     * period may never pass under 0.5 CPU); a start period fixes it, as probes failing in it do not count.
     *
     * @param  array<string, mixed>  $service
     */
    public static function needsStartPeriodUnderCap(array $service): bool
    {
        $check = $service['healthcheck'] ?? null;
        if (isset($service['cpus']) || isset($service['cpu_count']) || ! is_array($check)
            || ! empty($check['disable']) || isset($check['start_period'])) {
            return false;
        }
        $test = $check['test'] ?? null;

        return ! empty($test) && strtoupper(is_array($test) ? (string) ($test[0] ?? '') : (string) $test) !== 'NONE';
    }

    /**
     * The start period {@see needsStartPeriodUnderCap()} gives the service: a datastore's covers its first boot.
     *
     * @param  array<string, mixed>  $service
     */
    public static function startPeriodUnderCap(string $name, array $service): string
    {
        return self::isDatabase($name, $service) ? self::DATASTORE_START_PERIOD : self::CAPPED_START_PERIOD;
    }

    /**
     * @param  array<string, mixed>  $service
     */
    private static function shouldCapNodeHeap(string $name, array $service): bool
    {
        if (self::isDatabase($name)) {
            return false;
        }

        return self::isNodeService($name, $service) || ! self::hasKnownNonNodeImage($service);
    }

    /**
     * @param  array<string, mixed>  $service
     */
    private static function isNodeService(string $name, array $service): bool
    {
        $haystack = strtolower(implode(' ', [
            $name,
            is_string($service['image'] ?? null) ? $service['image'] : '',
            ComposeCommand::asString($service['command'] ?? null),
            ComposeCommand::asString($service['entrypoint'] ?? null),
        ]));

        return preg_match(self::NODE_COMMAND_PATTERN, $haystack) === 1;
    }

    /**
     * An `image:` naming a runtime that is definitely not Node; no `image:` means a local build, which
     * tells us nothing.
     *
     * @param  array<string, mixed>  $service
     */
    private static function hasKnownNonNodeImage(array $service): bool
    {
        $image = strtolower(is_string($service['image'] ?? null) ? $service['image'] : '');
        if ($image === '') {
            return false;
        }

        return SidecarEngine::isKnownDatastore('', $service)
            || preg_match(self::NON_NODE_IMAGE_PATTERN, $image) === 1;
    }

    /**
     * @param  array<string, mixed>  $service
     */
    private static function isDatabase(string $name, array $service = []): bool
    {
        return SidecarEngine::isKnownDatastore($name, $service);
    }
}
