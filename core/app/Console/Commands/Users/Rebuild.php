<?php

namespace App\Console\Commands\Users;

use App\Console\Commands\Concerns\ProjectOptions;
use App\Console\Commands\ProjectFleetCommand;
use App\Models\User;
use App\System;
use App\System\Project;
use App\System\Services\Webserver\PhpServer;
use App\Support\ProcessPool;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;

class Rebuild extends ProjectFleetCommand
{
    /** Older spellings still answer, so nothing scripted against them breaks. */
    protected $aliases = ['projects:rebuild', 'users:rebuild'];

    protected $signature = 'project:rebuild'.ProjectOptions::SIGNATURE.' {--wipe-vhosts-dir}'
        .' {--webserver-switch : For webserver.sh: PHP hosting projects first, several at a time, and a container project left running as it is}'
        .' {--concurrency= : With --webserver-switch, how many PHP hosting projects are rebuilt at a time (default: deploy.webserver_switch_concurrency)}'
        .' {--switch-member : Internal: one project of a --webserver-switch run, which does the host-wide steps itself}';

    /** Held while a project of a webserver switch writes or reloads the webservers' shared configuration. */
    public const WEBSERVER_CONFIG_LOCK = 'project-rebuild:webserver-config';

    private const WEBSERVER_CONFIG_LOCK_SECONDS = 600;

    protected $description = 'Rebuild a project\'s docker compose stack and recreate its domain configuration files';

    private System $system;

    /** @var list<string> the front and, behind it, the shared PHP server: each has its own vhosts directory */
    private array $webservers;

    /** When the current project's rebuild started, for the seconds its finished line reports. */
    private float $started = 0.0;

    /**
     * A webserver switch rebuilds its PHP hosting projects several at a time, each in a process of its own: every PHP
     * site is down from the moment the old server stops until its own project is on the new stack, so one at a time
     * left the last site down for the whole run (74 s for five projects on a test host, ~15 s each).
     */
    public function handle(): int
    {
        if (! $this->option('webserver-switch') || $this->option('switch-member') || $this->concurrency() <= 1) {
            return parent::handle();
        }
        $projects = $this->selectedProjects();
        if ($projects === null) {
            return 1;
        }

        $this->beforeAll();

        $php = [];
        $containers = [];
        foreach ($projects as $user) {
            if (PhpServer::servesUser($user)) {
                $php[] = $user;
            } else {
                $containers[] = $user;
            }
        }
        $ok = count($php) > 1 ? $this->rebuildTogether($php) : $this->rebuildInTurn($php);
        $ok = $this->rebuildInTurn($containers) && $ok;

        $this->afterAll();

        return (int) ! $ok;
    }

    /** @param  list<User>  $users */
    private function rebuildInTurn(array $users): bool
    {
        $ok = true;
        foreach ($users as $user) {
            $ok = $this->runFor($user) && $ok;
        }

        return $ok;
    }

    /**
     * Each project in a process of its own, at most {@see concurrency()} at a time; a process prints what a project
     * rebuilt one at a time prints, once it is done.
     *
     * @param  list<User>  $users
     */
    private function rebuildTogether(array $users): bool
    {
        $concurrency = min($this->concurrency(), count($users));
        $this->line(sprintf('Rebuilding %d PHP hosting projects, %d at a time...', count($users), $concurrency));
        $commands = [];
        foreach ($users as $user) {
            $commands[$user->username] = $this->memberCommand($user->username);
        }

        $ok = true;
        $this->pool()->run($commands, $concurrency, function (string $username, int $code, string $output, float $seconds) use (&$ok): void {
            $this->output->write(rtrim($output, "\n")."\n");
            if ($code !== 0) {
                $ok = false;
                $this->error(sprintf("  Rebuilding project '%s' failed (exit %d).", $username, $code));
            }
        });

        return $ok;
    }

    /** @return list<string> */
    protected function memberCommand(string $username): array
    {
        $command = [PHP_BINARY, base_path('artisan'), 'project:rebuild', "--project={$username}", '--webserver-switch', '--switch-member'];
        if ($this->option('wipe-vhosts-dir')) {
            $command[] = '--wipe-vhosts-dir';
        }

        return $command;
    }

    protected function pool(): ProcessPool
    {
        return new ProcessPool();
    }

    private function concurrency(): int
    {
        $option = $this->option('concurrency');
        $value = $option !== null && $option !== '' ? $option : config('deploy.webserver_switch_concurrency', 4);

        return max(1, (int) $value);
    }

    /**
     * Projects of a switch rebuilt side by side write the webservers' shared files (LiteSpeed's httpd_config.xml is
     * read, edited and copied back whole) and reload them: one project at a time does that part.
     *
     * @template T
     *
     * @param  callable(): T  $step
     * @return T
     */
    protected function withWebserverConfig(callable $step): mixed
    {
        if (! $this->option('switch-member')) {
            return $step();
        }

        return Cache::lock(self::WEBSERVER_CONFIG_LOCK, self::WEBSERVER_CONFIG_LOCK_SECONDS)
            ->block(self::WEBSERVER_CONFIG_LOCK_SECONDS, $step);
    }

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
        $this->started = microtime(true);
        $project = $this->project($user);

        if ($this->option('wipe-vhosts-dir')) {
            $this->withWebserverConfig(fn () => $project->deleteAllDomainsConfigs());
        }

        $project->rebuildFromSource();

        $user->save();

        if (count($user->domains)) {
            $this->withWebserverConfig(fn () => $project->rebuildDomains());
            $project->waitForAllRunning();
            $this->withWebserverConfig(fn () => $project->reloadWebserver());
        }
    }

    protected function finished(User $user): string
    {
        if ($this->keepsItsContainer($user)) {
            return '  Its domains are routed by the render that follows.';
        }

        return $this->started > 0
            ? sprintf('  Finished rebuilding project in %.1f s.', microtime(true) - $this->started)
            : '  Finished rebuilding project.';
    }

    protected function afterAll(): void
    {
        // The run that started this one wipes and renders the host's vhosts once every project is done.
        if ($this->option('switch-member')) {
            return;
        }
        if ($this->option('wipe-vhosts-dir')) {
            foreach ($this->webservers as $webserver) {
                try {
                    $dir = $this->system->engineDirPath()."/webserver-config/{$webserver}/vhosts";
                    // .[!.]* and ..?* match every dot entry but . and .., which rm refuses aloud.
                    $this->system->exec("rm -rf {$dir}/* {$dir}/.[!.]* {$dir}/..?*");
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
