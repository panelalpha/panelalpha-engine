<?php

namespace App\Console\Commands\System;

use App\System;
use Illuminate\Console\Command;

class UpdateWebserverConfig extends Command
{
    /** The old spelling still answers, so nothing scripted against it breaks. */
    protected $aliases = ['system:update-webserver-config'];

    protected $signature = 'system:webserver:update {name : serial_number, the one entry there is} {value}';

    protected $description = 'Set a LiteSpeed config entry (its serial_number); refused on every other webserver';

    public function handle(): int
    {
        /** @var string */
        $name = $this->argument('name');
        /** @var string */
        $value = $this->argument('value');

        try {
            $system = new System;
            $webserver = $system->webserver();
            if (! $webserver->isLiteSpeed()) {
                $this->error("Only a LiteSpeed webserver has config entries to set; this engine serves PHP sites with {$webserver->phpServingWebserver()}.");

                return 1;
            }
            $webserver->updateConfig($name, $value);
            $this->info("`{$name}` set to `{$value}`");
        } catch (\Exception $e) {
            $this->error('[ERROR] '.$e->getMessage());

            return 1;
        }

        return 0;
    }
}
