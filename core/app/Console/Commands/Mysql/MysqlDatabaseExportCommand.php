<?php

namespace App\Console\Commands\Mysql;

use App\Models\MysqlDatabase;
use App\Models\User;
use App\System\Services\Mysql\DatabaseExporter;
use Illuminate\Console\Command;

class MysqlDatabaseExportCommand extends Command
{
    protected $signature = 'mysql:database:export
                            {project : Project username}
                            {database : Database name, with or without the project prefix}
                            {--table= : Only this table; omitted, every table of the database}';

    protected $description = 'Export a project MySQL database to a gzip dump in its home';

    public function handle(): int
    {
        $user = User::findByUsername((string) $this->argument('project'));
        if ($user === null) {
            $this->error("Project '{$this->argument('project')}' not found.");

            return self::FAILURE;
        }

        /** @var ?MysqlDatabase $database */
        $database = $user->mysqlDatabases()->getQuery()
            ->where('database', $user->qualifyMysqlDatabase((string) $this->argument('database')))
            ->first();
        if ($database === null) {
            $this->error("MySQL database '{$this->argument('database')}' not found.");

            return self::FAILURE;
        }

        try {
            $project = $user->project();
            $result = (new DatabaseExporter($project->system()->mysql(), $project))->export($database, $this->tableOption());
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Exported {$database->database} to {$result->path}");
        $this->line("Size {$result->sizeBytes} bytes, sha256 {$result->sha256}");

        return self::SUCCESS;
    }

    private function tableOption(): ?string
    {
        $table = $this->option('table');

        return is_string($table) && $table !== '' ? $table : null;
    }
}
