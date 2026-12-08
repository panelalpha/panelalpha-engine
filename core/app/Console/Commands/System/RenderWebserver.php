<?php

namespace App\Console\Commands\System;

use App\System;
use Illuminate\Console\Command;

/**
 * Writes every webserver's configuration for the mode the host state names, and every domain's vhost, without touching
 * a project's container. A switch between the proxy servers needs exactly this: neither a project's files nor its PHP
 * changes, so the containers stay, and the front reads its new configuration when it is started on it.
 */
class RenderWebserver extends Command
{
    protected $signature = 'system:webserver:render {--reload : Reload each server after writing its configuration}';

    protected $description = 'Write every webserver configuration and every domain vhost, without rebuilding projects';

    public function handle(): int
    {
        try {
            $webserver = (new System)->webserver();
            $webserver->renderConfiguration((bool) $this->option('reload'));
        } catch (\Exception $e) {
            $this->error('[ERROR] '.$e->getMessage());

            return 1;
        }

        $this->info('Webserver configuration written.');

        return 0;
    }
}
