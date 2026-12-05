<?php

namespace App\Console\Commands\System;

use App\System;
use Illuminate\Console\Command;

/**
 * Renders the PHP webserver behind the proxy server, its own configuration and every PHP site's, without reloading
 * anything or touching the proxy server: webserver.sh starts the PHP webserver on it before the projects are rebuilt.
 */
class RenderPhpWebserver extends Command
{
    protected $signature = 'system:php-webserver:render';

    protected $description = 'Write the configuration of the PHP webserver behind nginx-proxy, without reloading anything';

    public function handle(): int
    {
        $webserver = app(System::class)->webserver();
        $driver = $webserver->phpServerDriver();
        if ($driver === null) {
            $this->info("The PHP webserver is '{$webserver->phpWebserver()}'; there is no shared PHP webserver to render.");

            return self::SUCCESS;
        }

        try {
            $driver->rebuildConfig();
        } catch (\Throwable $e) {
            $this->error("The {$webserver->phpWebserver()} configuration could not be written: {$e->getMessage()}");

            return self::FAILURE;
        }
        $this->info("The {$webserver->phpWebserver()} configuration is written.");

        return self::SUCCESS;
    }
}
