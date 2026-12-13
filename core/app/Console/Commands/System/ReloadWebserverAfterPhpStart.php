<?php

namespace App\Console\Commands\System;

use App\System;
use App\System\Services\Webserver\PhpContainerStartReload;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Reload (Open)LiteSpeed once after a PHP hosting account's container started ({@see PhpContainerStartReload}).
 */
class ReloadWebserverAfterPhpStart extends Command
{
    protected $signature = 'webserver:reload-after-php-start';

    protected $description = 'Reload OpenLiteSpeed/LiteSpeed when a PHP hosting account container started since the last check';

    public function handle(System $system): int
    {
        try {
            $started = (new PhpContainerStartReload($system))->run();
        } catch (\Throwable $e) {
            Log::warning('Could not reload the webserver after a PHP container start: '.$e->getMessage());
            $this->warn('Could not reload the webserver after a PHP container start: '.$e->getMessage());

            return self::FAILURE;
        }

        if ($started === null) {
            $this->line('PHP is not served by OpenLiteSpeed or LiteSpeed, or the webserver is being switched: nothing to do.');
        } elseif ($started === []) {
            $this->line('No PHP container started since the last check.');
        } else {
            Log::info('Webserver reloaded after PHP container start', ['containers' => $started]);
            $this->info('Reloaded the webserver after the start of: '.implode(', ', $started));
        }

        return self::SUCCESS;
    }
}
