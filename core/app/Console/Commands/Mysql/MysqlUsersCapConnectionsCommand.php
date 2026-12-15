<?php

namespace App\Console\Commands\Mysql;

use App\System;
use App\System\Services\Mysql\Users;
use Illuminate\Console\Command;

class MysqlUsersCapConnectionsCommand extends Command
{
    protected $signature = 'mysql:users:cap-connections';

    protected $description = 'Cap the connections of every project MySQL user that may still open them without limit';

    public function handle(System $system): int
    {
        try {
            $capped = $system->mysql()->users()->capUncapped();
        } catch (\Throwable $e) {
            $this->error('Could not cap the connections of the MySQL users: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info($capped === []
            ? 'Every project MySQL user already has a connection limit.'
            : 'Capped '.count($capped).' MySQL user(s) at '.Users::MAX_USER_CONNECTIONS.' connections.');

        return self::SUCCESS;
    }
}
