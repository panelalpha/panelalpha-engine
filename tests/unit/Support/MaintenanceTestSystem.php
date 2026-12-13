<?php

namespace Tests\Support;

use App\Models\Domain;
use App\System;
use App\System\Filesystem;
use App\System\Services\Webserver;

/**
 * A System whose only real effect is the maintenance page file under a temp root.
 */
class MaintenanceTestSystem extends System
{
    /** @var list<string|array> */
    public array $commands = [];

    public bool $rebuilt = false;

    /** @var list<string> the domains whose vhost was rendered */
    public array $renderedDomains = [];

    public bool $reloadResult = true;

    /** How many of the next reloads fail, as one in a container without the webserver's binary does. */
    public int $reloadFailures = 0;

    public string $webserver = 'nginx-proxy';

    /** @var ?\Closure(): void called as each vhost is rendered */
    public ?\Closure $onRender = null;

    public bool $edge = false;

    public function __construct(private readonly string $root) {}

    public function engineDirPath(): string
    {
        return $this->root;
    }

    public function filesystem(): Filesystem
    {
        return new class($this) extends Filesystem
        {
            public function __construct(private readonly MaintenanceTestSystem $outer) {}

            public function writeFileReplacingPath(
                string $path,
                string $contents,
                ?string $chown = null,
                ?string $chmod = null,
            ): void {
                $dir = dirname($path);
                if (! is_dir($dir)) {
                    mkdir($dir, 0777, true);
                }
                file_put_contents($path, $contents);
            }
        };
    }

    public function webserver(): Webserver
    {
        return new class($this) extends Webserver
        {
            public function __construct(private readonly MaintenanceTestSystem $outer) {}

            public function getCurrentWebserver(): string
            {
                return $this->outer->webserver;
            }

            public function isEdge(): bool
            {
                return $this->outer->edge;
            }

            public function rebuildDomainConfig(Domain $domain): void
            {
                $this->outer->renderedDomains[] = $domain->domain;
                if ($this->outer->onRender !== null) {
                    ($this->outer->onRender)();
                }
            }
        };
    }

    public function reloadWebserver(): bool
    {
        $this->rebuilt = true;
        if ($this->reloadFailures > 0) {
            $this->reloadFailures--;

            throw new \RuntimeException('OCI runtime exec failed: exec: "apachectl": executable file not found in $PATH');
        }

        return $this->reloadResult;
    }

    public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
    {
        $this->commands[] = $cmd;

        if (is_array($cmd) && in_array('files.removeIfExists', $cmd, true)) {
            @unlink((string) end($cmd));
        }

        return '';
    }
}
