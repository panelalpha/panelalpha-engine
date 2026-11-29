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
