<?php

namespace App\Jobs;

use App\Exceptions\NotFoundException;
use App\Jobs\Concerns\AttachTask;
use App\Models\MysqlDatabase;
use App\Models\User;
use App\Support\JobBudget;
use App\System\Services\Mysql\DatabaseExporter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class ExportMysqlDatabase implements ShouldQueue
{
    use AttachTask;
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public int $timeout = JobBudget::SECONDS;

    public function __construct(
        public string $username,
        public string $database,
        public ?string $table = null,
    ) {
        $this->onQueue('default');
    }

    public function handle(): void
    {
        $this->runTask(function (): void {
            $user = User::findByUsername($this->username)
                ?? throw new NotFoundException("Project '{$this->username}' not found.", User::class);
            /** @var ?MysqlDatabase $database */
            $database = $user->mysqlDatabases()->getQuery()->where('database', $this->database)->first();
            if ($database === null) {
                throw new NotFoundException("MySQL database '{$this->database}' not found.", MysqlDatabase::class);
            }

            $project = $user->project();
            $result = (new DatabaseExporter($project->system()->mysql(), $project))->export($database, $this->table);

            $this->task()?->mergeDetails($result->details());
        });
    }
}
