<?php

namespace App\Jobs;

use App\Jobs\Concerns\AttachTask;
use App\Support\JobBudget;
use App\System\Services\Pgsql\ProjectDatabases;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class RenamePgsqlDatabase implements ShouldQueue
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
        public string $from,
        public string $to,
    ) {
        $this->onQueue('default');
    }

    public function handle(): void
    {
        $this->runTask(fn () => app(ProjectDatabases::class)->renameByName($this->username, $this->from, $this->to));
    }
}
