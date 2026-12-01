<?php

namespace App\Console\Commands\Pgsql;

use App\Support\PgsqlFeature;
use App\System;
use Illuminate\Console\Command;

/** Turn PostgreSQL databases on for this engine; `pae configure pgsql` does the same from a menu. */
class PgsqlEnableCommand extends Command
{
    protected $signature = 'pgsql:enable';

    protected $description = 'Start sites-pgsql and open the PostgreSQL API';

    public function handle(): int
    {
        $feature = new PgsqlFeature(new System);
        if ($feature->alreadyOn()) {
            $this->info('PostgreSQL is already on.');

            return self::SUCCESS;
        }

        try {
            $feature->enable();
        } catch (\Throwable $e) {
            $this->error('Could not turn PostgreSQL on: '.trim($e->getMessage()));

            return self::FAILURE;
        }

        $this->info('PostgreSQL is on: sites-pgsql is running and the PostgreSQL API is open.');

        return self::SUCCESS;
    }
}
