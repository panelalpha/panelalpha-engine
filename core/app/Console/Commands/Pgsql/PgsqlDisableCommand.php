<?php

namespace App\Console\Commands\Pgsql;

use App\Support\PgsqlFeature;
use App\System;
use Illuminate\Console\Command;

/** Turn PostgreSQL databases off for this engine; refused while a project still uses them. */
class PgsqlDisableCommand extends Command
{
    protected $signature = 'pgsql:disable';

    protected $description = 'Stop sites-pgsql and refuse the PostgreSQL API; its data volume is kept';

    public function handle(): int
    {
        $feature = new PgsqlFeature(new System);
        if ($feature->alreadyOff()) {
            $this->info('PostgreSQL is already off.');

            return self::SUCCESS;
        }

        try {
            $feature->disable();
        } catch (\Throwable $e) {
            $this->error('Could not turn PostgreSQL off: '.trim($e->getMessage()));

            return self::FAILURE;
        }

        $this->info('PostgreSQL is off: sites-pgsql is stopped and the PostgreSQL API refuses every call.');

        return self::SUCCESS;
    }
}
