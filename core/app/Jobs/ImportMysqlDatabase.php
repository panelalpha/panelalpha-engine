<?php

namespace App\Jobs;

use App\Jobs\Concerns\AttachTask;
use App\Support\JobBudget;
use App\System;
use App\System\Services\Mysql\DatabaseImporter;
use App\System\Services\Mysql\SsoAccount;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class ImportMysqlDatabase implements ShouldQueue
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
        public string $file,
    ) {
        $this->onQueue('default');
    }

    public function handle(): void
    {
        $this->runTask(function (): void {
            $mysql = app(System::class)->mysql();
            (new DatabaseImporter($mysql, new SsoAccount($mysql)))->importByName(
                $this->username,
                $this->database,
                $this->file,
                fn (string $line, string $level) => $this->logTaskStep($line, $level),
            );
        });
    }
}
