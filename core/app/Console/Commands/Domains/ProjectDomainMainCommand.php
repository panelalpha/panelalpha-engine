<?php

namespace App\Console\Commands\Domains;

use App\Console\Commands\Concerns\ReadsProjectOption;
use App\Exceptions\DeployBusyException;
use App\Exceptions\ProblemException;
use App\Exceptions\ProjectBusyException;
use App\Lib\Domains\DomainAddressChange;
use App\Lib\Domains\DomainSetLock;
use App\Models\Domain;
use Illuminate\Console\Command;

class ProjectDomainMainCommand extends Command
{
    use ReadsProjectOption;

    protected $signature = 'project:domain:main
                            {domain : An addon domain of the project}
                            {--project= : Project username}';

    protected $description = 'Make an addon domain of a project its main domain; the old main domain stays as an addon';

    public function handle(DomainAddressChange $address): int
    {
        try {
            $project = $this->projectOption();
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $name = strtolower(trim((string) $this->argument('domain')));
        $domain = $project->domains()->getQuery()->where('domain', $name)->first();
        if (! $domain instanceof Domain) {
            $this->error("'{$name}' is not a domain of {$project->username}.");

            return self::FAILURE;
        }
        $before = (string) $project->domain;
        // A project served on the server's address only reserves its name: there is no old main domain to keep.
        $hadMain = $project->getMainDomain() !== null;

        try {
            $task = DomainSetLock::hold($project, static fn () => $address->apply($project, $domain, ['main' => true]));
        } catch (ProblemException|DeployBusyException|ProjectBusyException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($before === $domain->domain) {
            $this->info("{$domain->domain} is already the main domain of {$project->username}.");

            return self::SUCCESS;
        }
        $this->info($hadMain
            ? "{$domain->domain} is the main domain of {$project->username} now; {$before} stays as an addon domain."
            : "{$domain->domain} is the main domain of {$project->username} now.");
        if ($task !== null) {
            $this->line("Redeploying so the app is told its new address (task {$task->id}).");
        } elseif ($project->getTemplate() === 'dind') {
            $this->line('The project has not been deployed, so nothing is redeployed.');
        } else {
            $this->line('Each domain keeps serving its own document root.');
        }

        return self::SUCCESS;
    }
}
