<?php

namespace App\System\Services\Webserver;

use App\Lib\Domains\HttpsPorts;
use App\Lib\Helpers\Config;
use App\System as EngineSystem;
use App\System\Privileged;
use App\System\Services\Webserver;
use Illuminate\Support\Facades\Cache;

/**
 * The webservers that really run on the host, one entry per container: what the host state says this mode runs
 * (`configured`), each found or reported `missing`, then any other webserver container the engine's project still has
 * (a switch in progress, or one a failed switch left holding its ports).
 *
 * | mode | sites-http | sites-proxy | sites-backend |
 * |---|---|---|---|
 * | nginx-proxy, `account` | `front` nginx-proxy | | |
 * | nginx-proxy, shared PHP server | `front` nginx-proxy | | `php_webserver` on 127.0.0.1:8098 |
 * | edge (design C) | `edge` apache, nginx, litespeed or openlitespeed | `internal_proxy` on 127.0.0.1:8099 | |
 * | 1.x front not moved yet | `front` apache, nginx, litespeed or openlitespeed | | |
 *
 * The containers' states are one broker call, kept a few seconds; a version is read only of a running container.
 */
final class WebserverServers
{
    public const ROLE_FRONT = 'front';

    public const ROLE_EDGE = 'edge';

    public const ROLE_INTERNAL_PROXY = 'internal_proxy';

    public const ROLE_PHP_WEBSERVER = 'php_webserver';

    public const ROLES = [self::ROLE_FRONT, self::ROLE_EDGE, self::ROLE_INTERNAL_PROXY, self::ROLE_PHP_WEBSERVER];

    /** No container of the service, though the host state says one should run. */
    public const STATE_MISSING = 'missing';

    /** The containers could not be read (the broker failed). */
    public const STATE_UNKNOWN = 'unknown';

    public const FRONT_SERVICE = 'sites-http';

    public const CONTAINERS_CACHE_KEY = 'webserver-servers:containers';

    /** Short: a stopped server must show as stopped on the next look, but a panel page's parallel requests share one. */
    public const CONTAINERS_CACHE_SECONDS = 5;

    /** LiteSpeed's and OpenLiteSpeed's WebAdmin console. */
    public const LITESPEED_WEB_ADMIN_PORT = 7080;

    private const NAMES = [
        'nginx-proxy' => 'nginx-proxy',
        'apache' => 'Apache',
        'nginx' => 'Nginx',
        'litespeed' => 'LiteSpeed',
        'openlitespeed' => 'OpenLiteSpeed',
    ];

    /** The label each service names its webserver with. */
    private const SLUG_LABELS = [
        self::FRONT_SERVICE => ProxyServer::LABEL,
        ProxyServer::INTERNAL_SERVICE => ProxyServer::LABEL,
        PhpServer::SERVICE => PhpServer::LABEL,
    ];

    public function __construct(
        private readonly EngineSystem $system,
        private readonly Webserver $webserver,
    ) {}

    /**
     * @return list<array{
     *   role: string, service: string, slug: string, name: string, version: ?string, configured: bool,
     *   state: string, health: ?string, started_at: ?string, finished_at: ?string, exit_code: ?int,
     *   restart_count: ?int, image: ?string, ports: list<array{port: int, address: string, purpose: string}>
     * }>
     */
    public function list(): array
    {
        $containers = $this->containers();
        $servers = [];
        foreach ($this->expected() as [$role, $service, $slug]) {
            $found = $containers === null ? null : self::take($containers, $service, $slug);
            $state = $containers === null ? self::STATE_UNKNOWN : self::STATE_MISSING;
            $servers[] = $this->entry($role, $service, $slug, true, $found, $state);
        }
        foreach ($containers ?? [] as $container) {
            $service = $container['service'];
            $slug = $container['slug'] ?? 'unknown';
            $servers[] = $this->entry($this->roleOf($service), $service, $slug, false, $container, self::STATE_MISSING);
        }

        return $servers;
    }

    /**
     * What the host state says runs: [role, compose service, webserver slug] each.
     *
     * @return list<array{string, string, string}>
     */
    public function expected(): array
    {
        $front = $this->webserver->getCurrentWebserver();
        if ($this->webserver->isEdge()) {
            return [
                [self::ROLE_EDGE, self::FRONT_SERVICE, $front],
                [self::ROLE_INTERNAL_PROXY, ProxyServer::INTERNAL_SERVICE, ProxyServer::NGINX_PROXY],
            ];
        }
        $expected = [[self::ROLE_FRONT, self::FRONT_SERVICE, $front]];
        if ($this->webserver->hasSharedPhpServer()) {
            $expected[] = [self::ROLE_PHP_WEBSERVER, PhpServer::SERVICE, $this->webserver->phpServer()];
        }

        return $expected;
    }

    /**
     * The ports a server of $role holds, as the engine renders its configuration: nginx-proxy (front or internal) and
     * a 1.x front also hold the panel's Client and Admin Area ports, nginx-proxy the ports projects answer HTTPS on.
     *
     * @return list<array{port: int, address: string, purpose: string}>
     */
    public static function ports(string $role, string $slug): array
    {
        $ports = match ($role) {
            self::ROLE_INTERNAL_PROXY => [self::port(ProxyServer::INTERNAL_PORT, ProxyServer::INTERNAL_HOST, 'internal_http')],
            self::ROLE_PHP_WEBSERVER => [self::port(PhpServer::LISTEN_PORT, PhpServer::LISTEN_HOST, 'php_sites')],
            default => [self::port(80, '*', 'http'), self::port(443, '*', 'https')],
        };
        if ($role === self::ROLE_FRONT || $role === self::ROLE_INTERNAL_PROXY) {
            $ports = [...$ports, ...self::appLitePorts()];
        }
        if ($slug === ProxyServer::NGINX_PROXY && $role !== self::ROLE_PHP_WEBSERVER) {
            $taken = array_column($ports, 'port');
            foreach (array_keys(HttpsPorts::held()) as $port) {
                if (! in_array($port, $taken, true)) {
                    $ports[] = self::port($port, '*', 'project_https');
                }
            }
        }
        if (in_array($slug, ['litespeed', 'openlitespeed'], true)) {
            $ports[] = self::port(self::LITESPEED_WEB_ADMIN_PORT, '*', 'web_admin');
        }

        return $ports;
    }

    /** @return list<array{port: int, address: string, purpose: string}> the panel's own ports, while the engine fronts it */
    private static function appLitePorts(): array
    {
        if (! config('env.APP_LITE_PROXY_ENABLED')) {
            return [];
        }
        $ports = [];
        foreach (['client_area' => 'env.APP_LITE_CA_PORT', 'admin_area' => 'env.APP_LITE_AA_PORT'] as $purpose => $key) {
            $port = Config::getIntValue($key);
            if ($port !== null && $port >= 1 && $port <= 65535 && ! in_array($port, [80, 443], true)) {
                $ports[] = self::port($port, '*', $purpose);
            }
        }

        return $ports;
    }

    /** @return array{port: int, address: string, purpose: string} */
    private static function port(int $port, string $address, string $purpose): array
    {
        return ['port' => $port, 'address' => $address, 'purpose' => $purpose];
    }

    private function roleOf(string $service): string
    {
        return match ($service) {
            ProxyServer::INTERNAL_SERVICE => self::ROLE_INTERNAL_PROXY,
            PhpServer::SERVICE => self::ROLE_PHP_WEBSERVER,
            default => $this->webserver->isEdge() ? self::ROLE_EDGE : self::ROLE_FRONT,
        };
    }

    /**
     * @param  ?array<string, mixed>  $container
     * @return array<string, mixed>
     */
    private function entry(string $role, string $service, string $slug, bool $configured, ?array $container, string $absent): array
    {
        $state = $container['state'] ?? $absent;
        $running = $state === 'running';

        return [
            'role' => $role,
            'service' => $service,
            'slug' => $slug,
            'name' => self::NAMES[$slug] ?? $slug,
            'version' => $running ? (new WebserverVersion($this->system))->ofService($service, $slug) : null,
            'configured' => $configured,
            'state' => $state,
            'health' => $container['health'] ?? null,
            'started_at' => $container['started_at'] ?? null,
            'finished_at' => $running ? null : ($container['finished_at'] ?? null),
            'exit_code' => $running ? null : ($container['exit_code'] ?? null),
            'restart_count' => $container['restart_count'] ?? null,
            'image' => $container['image'] ?? null,
            'ports' => self::ports($role, $slug),
        ];
    }

    /**
     * The container of $service running $slug, removed from $containers; a running one first. A container whose label
     * names no webserver is taken as the one expected.
     *
     * @param  list<array<string, mixed>>  $containers
     * @return ?array<string, mixed>
     */
    private static function take(array &$containers, string $service, string $slug): ?array
    {
        $best = null;
        foreach ($containers as $at => $container) {
            if ($container['service'] !== $service || ($container['slug'] !== null && $container['slug'] !== $slug)) {
                continue;
            }
            if ($best === null || ($container['state'] === 'running' && $containers[$best]['state'] !== 'running')) {
                $best = $at;
            }
        }
        if ($best === null) {
            return null;
        }
        $found = $containers[$best];
        array_splice($containers, $best, 1);

        return $found;
    }

    /**
     * The engine's webserver containers, or null when the broker could not list them.
     *
     * @return ?list<array{service: string, slug: ?string, state: string, health: ?string, started_at: ?string, finished_at: ?string, exit_code: ?int, restart_count: ?int, image: ?string}>
     */
    public function containers(): ?array
    {
        $cached = Cache::get(self::CONTAINERS_CACHE_KEY);
        if (is_array($cached)) {
            return $cached;
        }
        try {
            $output = $this->system->exec(Privileged::engineServices($this->system->composeFilePath())->webserverContainers());
        } catch (\Throwable) {
            return null;
        }
        $containers = self::parse($output);
        Cache::put(self::CONTAINERS_CACHE_KEY, $containers, self::CONTAINERS_CACHE_SECONDS);

        return $containers;
    }

    /**
     * The broker's lines, one container each.
     *
     * @return list<array{service: string, slug: ?string, state: string, health: ?string, started_at: ?string, finished_at: ?string, exit_code: ?int, restart_count: ?int, image: ?string}>
     */
    public static function parse(string $output): array
    {
        $containers = [];
        foreach (preg_split('/\R/', trim($output)) ?: [] as $line) {
            $row = json_decode($line, true);
            if (! is_array($row) || ! is_string($row['Service'] ?? null) || ! isset(self::SLUG_LABELS[$row['Service']])) {
                continue;
            }
            $labels = is_array($row['Labels'] ?? null) ? $row['Labels'] : [];
            $slug = $labels[self::SLUG_LABELS[$row['Service']]] ?? null;
            $containers[] = [
                'service' => $row['Service'],
                'slug' => is_string($slug) && $slug !== '' ? strtolower($slug) : null,
                'state' => is_string($row['State'] ?? null) && $row['State'] !== '' ? $row['State'] : self::STATE_UNKNOWN,
                'health' => is_string($row['Health'] ?? null) && $row['Health'] !== '' ? $row['Health'] : null,
                'started_at' => self::time($row['StartedAt'] ?? null),
                'finished_at' => self::time($row['FinishedAt'] ?? null),
                'exit_code' => is_int($row['ExitCode'] ?? null) ? $row['ExitCode'] : null,
                'restart_count' => is_int($row['RestartCount'] ?? null) ? $row['RestartCount'] : null,
                'image' => is_string($row['Image'] ?? null) ? $row['Image'] : null,
            ];
        }

        return $containers;
    }

    /** Docker's RFC 3339 time, null for the zero time it gives a container that never started or stopped. */
    private static function time(mixed $value): ?string
    {
        return is_string($value) && $value !== '' && ! str_starts_with($value, '0001-') ? $value : null;
    }
}
