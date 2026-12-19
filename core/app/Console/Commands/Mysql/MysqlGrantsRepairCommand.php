<?php

namespace App\Console\Commands\Mysql;

use App\System;
use App\System\Services\Mysql\GrantRepair;
use Illuminate\Console\Command;

class MysqlGrantsRepairCommand extends Command
{
    protected $signature = 'mysql:grants:repair';

    protected $description = 'Grant again, escaped, every MySQL database grant with live wildcards, and take other projects\' databases from project users named sso_*';

    public function handle(System $system): int
    {
        try {
            $result = (new GrantRepair($system->mysql()))->repair();
        } catch (\Throwable $e) {
            $this->error('Could not repair the MySQL database grants: '.$e->getMessage());

            return self::FAILURE;
        }

        foreach ($result['exposing_projects'] as $project) {
            $this->warn("Project '{$project}' has a MySQL user named as a phpMyAdmin account that held other projects' databases; they were revoked.");
        }
        $this->info($result['escaped'] === 0
            ? 'Every MySQL database grant is already escaped.'
            : 'Granted the databases of '.$result['escaped'].' MySQL user(s) again, escaped.');

        return self::SUCCESS;
    }
}
