<?php

namespace App\Console\Commands\Domains;

use App\Console\Commands\Concerns\ReadsProjectOption;
use App\Exceptions\ProblemException;
use App\Lib\Domains\PanelDomainWithdrawal;
use App\System\PanelSelfProject;
use App\System\Services\Webserver\PanelHostNames;
use Illuminate\Console\Command;

class ProjectDomainWithdrawCommand extends Command
{
    use ReadsProjectOption;

    protected $signature = 'project:domain:withdraw
                            {--project= : The engine-hosted panel\'s project}';

    protected $description = 'Serve the engine-hosted panel on the server\'s own address only: remove the main domain the engine generated for it';

    public function handle(PanelDomainWithdrawal $withdrawal, PanelSelfProject $panels): int
    {
        try {
            $project = $this->projectOption();
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        if (! PanelHostNames::isPanel($project) && $panels->find($project->username) !== $project->username) {
            $this->error("{$project->username} is not the engine-hosted panel: only the panel is served on the server's own address.");

            return self::FAILURE;
        }

        try {
            $removed = $withdrawal->withdraw($project);
        } catch (ProblemException|\InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        if ($removed === null) {
            $this->info("{$project->username} has no domain of its own: nothing to do.");

            return self::SUCCESS;
        }
        try {
            $withdrawal->rebuildWebserver();
        } catch (\Throwable $e) {
            $this->warn("The webserver could not be rendered again: {$e->getMessage()} (run: pae system:domain:rebuild)");
        }
        $this->info("Removed {$removed} from {$project->username}: it is served on the server's own address only.");

        return self::SUCCESS;
    }
}
