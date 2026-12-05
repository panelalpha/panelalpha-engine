<?php

namespace App\Console\Commands\Users;

use App\Console\Commands\Concerns\ProjectOptions;
use App\Console\Commands\ProjectFleetCommand;
use App\Models\User;
use App\System;
use App\System\Project;
use App\System\Services\Webserver\PhpServer;
use Illuminate\Database\Eloquent\Collection;

class Rebuild extends ProjectFleetCommand
{
    /** Older spellings still answer, so nothing scripted against them breaks. */
    protected $aliases = ['projects:rebuild', 'users:rebuild'];

    protected $signature = 'project:rebuild'.ProjectOptions::SIGNATURE.' {--wipe-vhosts-dir}'
        .' {--webserver-switch : For webserver.sh: PHP hosting projects first, and a container project left running as it is}';

    protected $description = 'Rebuild a project\'s docker compose stack and recreate its domain configuration files';

    private System $system;

    /** @var list<string> the front and, behind it, the shared PHP server: each has its own vhosts directory */
    private array $webservers;

    protected function beforeAll(): void
    {
        $this->system = app(System::class);
        $webserver = $this->system->webserver();
        $this->webservers = array_values(array_unique([$webserver->getCurrentWebserver(), $webserver->phpServingWebserver()]));
    }

    /**
     * A webserver switch moves only what serves PHP sites, so the PHP hosting projects, whose sites are down until each
     * is rebuilt on the new stack, come first; a container project (Docker or git) has no PHP stack and keeps running,
     * its domains routed by the host-wide render at the end. It used to be redeployed first, a new container for the
     * panel included, while every PHP site waited behind it.
     */
    protected function selectedProjects(): array|Collection|null
    {
        $projects = parent::selectedProjects();
        if ($projects === null || ! $this->option('webserver-switch')) {
            return $projects;
        }
        $php = [];
        $containers = [];
        foreach ($projects as $user) {
            if (PhpServer::servesUser($user)) {
                $php[] = $user;
            } else {
                $containers[] = $user;
            }
        }

        return [...$php, ...$containers];
    }

    private function keepsItsContainer(User $user): bool
    {
        return $this->option('webserver-switch') && ! PhpServer::servesUser($user);
    }

    protected function progress(User $user): string
    {
        return $this->keepsItsContainer($user)
            ? "Leaving project '{$user->username}' running: it has its own container and no PHP stack to move."
            : "Rebuilding project '{$user->username}'...";
    }

    protected function applyTo(User $user): void
    {
        if ($this->keepsItsContainer($user)) {
            return;
        }
        $project = $this->project($user);

        if ($this->option('wipe-vhosts-dir')) {
            $project->deleteAllDomainsConfigs();
        }

        $project->rebuildFromSource();

        $user->save();

        if (count($user->domains)) {
            $project->rebuildDomains();
            $project->waitForAllRunning();
            $project->reloadWebserver();
        }
    }

    protected function finished(User $user): string
    {
        return $this->keepsItsContainer($user) ? '  Its domains are routed by the render that follows.' : '  Finished rebuilding project.';
    }

    protected function afterAll(): void
    {
        if ($this->option('wipe-vhosts-dir')) {
            foreach ($this->webservers as $webserver) {
                try {
                    $dir = $this->system->engineDirPath()."/webserver-config/{$webserver}/vhosts";
                    $this->system->exec("rm -rf {$dir}/* {$dir}/.*");
                } catch (\Exception) {
                }
            }
        }

        $this->system->webserver()->rebuildDomains();
    }

    protected function project(User $user): Project
    {
        return $user->project();
    }
}
