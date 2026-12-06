<?php

namespace App\System\Services\Webserver;

use App\System as EngineSystem;
use App\System\Privileged;
use App\System\Privileged\RootEngineServices;
use Illuminate\Support\Facades\Cache;

/** The version the running webserver reports of itself, kept for a few minutes; null when it cannot be read. */
final class WebserverVersion
{
    private const CACHE_PREFIX = 'webserver-version:';

    private const CACHE_SECONDS = 300;

    private const NGINX = '~\bnginx/([0-9][\w.-]*)~';

    private const APACHE = '~\bApache/([0-9][\w.-]*)~';

    private const FIRST_LINE = '~(\S(?:.*\S)?)~';

    public function __construct(private readonly EngineSystem $system) {}

    public function nginx(): ?string
    {
        return $this->cached('nginx', fn (RootEngineServices $services): array => $services->nginxVersion(), self::NGINX);
    }

    public function apache(): ?string
    {
        return $this->cached('apache', fn (RootEngineServices $services): array => $services->apacheVersion(), self::APACHE);
    }

    /** The first line of LiteSpeed's or OpenLiteSpeed's VERSION file, cached under the webserver's slug. */
    public function litespeed(string $slug): ?string
    {
        return $this->cached($slug, fn (RootEngineServices $services): array => $services->litespeedVersion(), self::FIRST_LINE);
    }

    /**
     * The version of the webserver $slug as the container of $service runs it: the front (`sites-http`), the internal
     * nginx-proxy behind an edge (`sites-proxy`) or the shared PHP server (`sites-backend`), each read in its own
     * container. Null for any other pair, or when it cannot be read.
     */
    public function ofService(string $service, string $slug): ?string
    {
        $litespeed = in_array($slug, ['litespeed', 'openlitespeed'], true);

        return match (true) {
            $service === 'sites-http' && in_array($slug, ['nginx-proxy', 'nginx'], true) => $this->nginx(),
            $service === 'sites-http' && $slug === 'apache' => $this->apache(),
            $service === 'sites-http' && $litespeed => $this->litespeed($slug),
            $service === ProxyServer::INTERNAL_SERVICE && $slug === ProxyServer::NGINX_PROXY => $this->cached(
                'proxy:nginx', fn (RootEngineServices $services): array => $services->proxyNginxVersion(), self::NGINX
            ),
            $service === PhpServer::SERVICE && $slug === 'nginx' => $this->cached(
                'php-server:nginx', fn (RootEngineServices $services): array => $services->phpServerNginxVersion(), self::NGINX
            ),
            $service === PhpServer::SERVICE && $slug === 'apache' => $this->cached(
                'php-server:apache', fn (RootEngineServices $services): array => $services->phpServerApacheVersion(), self::APACHE
            ),
            $service === PhpServer::SERVICE && $litespeed => $this->cached(
                'php-server:'.$slug, fn (RootEngineServices $services): array => $services->phpServerLitespeedVersion(), self::FIRST_LINE
            ),
            default => null,
        };
    }

    /** @param \Closure(RootEngineServices): list<string> $command */
    private function cached(string $name, \Closure $command, string $pattern): ?string
    {
        return Cache::remember(
            self::CACHE_PREFIX.$name,
            self::CACHE_SECONDS,
            fn (): ?string => $this->read($command(Privileged::engineServices($this->system->composeFilePath())), $pattern)
        );
    }

    /** @param list<string> $command */
    private function read(array $command, string $pattern): ?string
    {
        try {
            $output = $this->system->exec($command);
        } catch (\Exception $e) {
            return null;
        }

        return preg_match($pattern, $output, $matches) === 1 ? $matches[1] : null;
    }
}
