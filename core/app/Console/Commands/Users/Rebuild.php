<?php

namespace App\Console\Commands\Users;

use App\Console\Commands\Concerns\ProjectOptions;
use App\Console\Commands\ProjectFleetCommand;
use App\Exceptions\DeployAlreadyRunningException;
use App\Lib\Deploy\DeployLog\DeployLock;
use App\Lib\Deploy\DeployLog\DeployLogPaths;
use App\Lib\Domains\DomainPhpVersion;
use App\Models\Domain;
use App\Models\User;
use App\Support\ProcessPool;
use App\System;
use App\System\Project;
use App\System\Services\Webserver\PhpServer;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;

class Rebuild extends ProjectFleetCommand
{
    /** Older spellings still answer, so nothing scripted against them breaks. */
    protected $aliases = ['projects:rebuild', 'users:rebuild'];

    protected $signature = 'project:rebuild'.ProjectOptions::SIGNATURE.' {--wipe-vhosts-dir}'
        .' {--webserver-switch : For webserver.sh: PHP hosting projects first, several at a time, and a container project left running as it is}'
        .' {--concurrency= : With --webserver-switch, how many PHP hosting projects are rebuilt at a time (default: deploy.webserver_switch_concurrency)}'
        .' {--switch-member : Internal: one project of a --webserver-switch run, which does the host-wide steps itself}'
        .' {--wait-for-deploys : For webserver.sh: only the wait a --webserver-switch run starts with, for the PHP hosting projects that are deploying; nothing is rebuilt}'
        .' {--allow-failures : Rebuild a project that failed once more, then name it and succeed, unless more projects failed than were rebuilt}';

    /** Held while a project of a webserver switch writes or reloads the webservers' shared configuration. */
    public const WEBSERVER_CONFIG_LOCK = 'project-rebuild:webserver-config';

    /**
     * How long a switch waits for a project whose deploy lock is held, in seconds. Nothing is rebuilt while a project
     * is deploying: its rebuild would fail on the lock and the switch would roll back for every project.
     */
    public const DEPLOY_WAIT_SECONDS_ENV = 'WEBSERVER_SWITCH_DEPLOY_WAIT_SECONDS';

    /** scripts/migrate-v1/import-v2.sh reads the names after it. */
    public const NOT_REBUILT = 'Not rebuilt: ';

    private const DEPLOY_WAIT_SECONDS_DEFAULT = 120;

    private const DEPLOY_WAIT_POLL_SECONDS = 2;

    private const WEBSERVER_CONFIG_LOCK_SECONDS = 600;

    protected $description = 'Rebuild a project\'s docker compose stack and recreate its domain configuration files';

    private System $system;

    /** @var list<string> the front and, behind it, the shared PHP server: each has its own vhosts directory */
    private array $webservers;

    /** When the current project's rebuild started, for the seconds its finished line reports. */
    private float $started = 0.0;

    /**
     * A webserver switch rebuilds its PHP hosting projects several at a time, each in a process of its own: every PHP
     * site is down from the moment the old server stops until its own project is on the new stack.
     */
    public function handle(): int
    {
        // webserver.sh waits for deploying projects before it stops the PHP webserver it replaces, so the sites keep
        // being served while it waits; the rebuild that follows waits again, for a deploy started in between.
        if ($this->option('wait-for-deploys')) {
            return $this->selectedProjects() === null ? 1 : 0;
        }
        $projects = $this->selectedProjects();
        if ($projects === null) {
            return 1;
        }

        $this->beforeAll();

        $sideBySide = $this->option('webserver-switch') && ! $this->option('switch-member') && $this->concurrency() > 1;
        $failed = $sideBySide ? $this->rebuildSideBySide($projects) : $this->rebuildInTurn($projects);
        $ok = $failed === [] || ($this->option('allow-failures') && $this->mostAreRebuilt($projects, $failed));

        $this->afterAll();

        return (int) ! $ok;
    }

    /**
     * One broken account must not undo a run over all of them; when most fail, the cause is the host's.
     *
     * @param  iterable<User>  $projects
     * @param  list<User>  $failed
     */
    private function mostAreRebuilt(iterable $projects, array $failed): bool
    {
        $rebuilt = 0;
        foreach ($projects as $user) {
            $rebuilt += $this->keepsItsContainer($user) ? 0 : 1;
        }
        if (count($failed) * 2 > $rebuilt) {
            return false;
        }
        $this->line('Rebuilding once more: '.implode(', ', array_column($failed, 'username')));
        $failed = $this->rebuildInTurn($failed);
        if ($failed !== []) {
            $this->warn(self::NOT_REBUILT.implode(' ', array_column($failed, 'username')));
        }

        return true;
    }

    /**
     * @param  iterable<User>  $projects
     * @return list<User> the projects that failed
     */
    private function rebuildSideBySide(iterable $projects): array
    {
        $php = [];
        $containers = [];
        foreach ($projects as $user) {
            if (PhpServer::servesUser($user)) {
                $php[] = $user;
            } else {
                $containers[] = $user;
            }
        }
        $failed = count($php) > 1 ? $this->rebuildTogether($php) : $this->rebuildInTurn($php);

        return [...$failed, ...$this->rebuildInTurn($containers)];
    }

    /**
     * @param  iterable<User>  $users
     * @return list<User> the projects that failed
     */
    private function rebuildInTurn(iterable $users): array
    {
        $failed = [];
        foreach ($users as $user) {
            if (! $this->runFor($user)) {
                $failed[] = $user;
            }
        }

        return $failed;
    }

    /**
     * Each project in a process of its own, at most {@see concurrency()} at a time; a process prints what a project
     * rebuilt one at a time prints, once it is done.
     *
     * @param  list<User>  $users
     * @return list<User> the projects that failed
     */
    private function rebuildTogether(array $users): array
    {
        $concurrency = min($this->concurrency(), count($users));
        $this->line(sprintf('Rebuilding %d PHP hosting projects, %d at a time...', count($users), $concurrency));
        $commands = [];
        foreach ($users as $user) {
            $commands[$user->username] = $this->memberCommand($user->username);
        }

        $failed = [];
        $this->pool()->run($commands, $concurrency, function (string $username, int $code, string $output, float $seconds) use (&$failed): void {
            $this->output->write(rtrim($output, "\n")."\n");
            // A project deleted after the switch read the list failed its process on "Invalid username", and that
            // failed the whole switch, which rolled every project back to the old webserver. It is
            // skipped, as a project deleted before its turn is when they are rebuilt one at a time.
            if ($code !== 0 && ! User::query()->where('username', $username)->exists()) {
                $this->warn("Skipping '{$username}': the project no longer exists.");

                return;
            }
            if ($code !== 0) {
                $failed[] = $username;
                $reason = $this->memberReason($username, $output);
                $this->error($reason === null
                    ? sprintf("  Rebuilding project '%s' failed (exit %d).", $username, $code)
                    : sprintf("  Project '%s' %s", $username, $reason));
            }
        });

        return array_values(array_filter($users, static fn (User $user): bool => in_array($user->username, $failed, true)));
    }

    /**
     * Why a member process failed, as the line it printed for its project says it, without the project name this run's
     * line already carries; null when the process died without naming anything.
     */
    private function memberReason(string $username, string $output): ?string
    {
        foreach (array_reverse(preg_split('/\R/', $output) ?: []) as $line) {
            if (preg_match("/^Project '".preg_quote($username, '/')."' (.*)$/", trim($line), $matches)) {
                return $matches[1];
            }
        }

        return null;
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
        return new ProcessPool;
    }

    /**
     * The PHP webservers that resolve each site's account container to an address once, when they start, and keep it:
     * webserver.sh restarts them only after the whole rebuild.
     */
    public const RESOLVES_ONCE = ['litespeed', 'openlitespeed'];

    /**
     * An explicit --concurrency wins. Otherwise deploy.webserver_switch_concurrency, but one at a time when the new PHP
     * webserver is (Open)LiteSpeed: projects rebuilt side by side recreate their containers together, the containers
     * take each other's addresses on the shared tenant network, and until the restart at the end that webserver sent
     * one account's requests to another account's PHP, and a client saw another's home path and
     * domain in its PHP log.
     */
    private function concurrency(): int
    {
        $option = $this->option('concurrency');
        if ($option !== null && $option !== '') {
            return max(1, (int) $option);
        }
        $value = max(1, (int) config('deploy.webserver_switch_concurrency', 4));
        if ($value > 1 && in_array(app(System::class)->webserver()->phpServingWebserver(), self::RESOLVES_ONCE, true)) {
            return 1;
        }

        return $value;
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
     * its domains routed by the host-wide render at the end, so no PHP site waits behind a container's redeploy.
     */
    protected function selectedProjects(): array|Collection|null
    {
        $projects = parent::selectedProjects();
        if ($projects === null || ! ($this->option('webserver-switch') || $this->option('wait-for-deploys'))) {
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
        // One project of a switch waits only for its own deploy, in applyTo(): the run that started it waited for all.
        if (! $this->option('switch-member') && ($deploying = $this->waitForDeploys($php)) !== null) {
            $this->error($this->stillDeployingLine($deploying, $this->deployWaitSeconds()));

            return null;
        }

        return [...$php, ...$containers];
    }

    /**
     * A project whose deploy lock is held is deploying, and rebuilding it under that lock fails. So the switch waits
     * for these projects first, up to a bound, and names the one still deploying when the bound is reached -- before
     * any project is touched, so there is nothing to roll back.
     *
     * @param  list<User>  $users
     * @return ?string the project still holding its deploy lock when the wait ran out, null when none is
     */
    private function waitForDeploys(array $users): ?string
    {
        $seconds = $this->deployWaitSeconds();
        $waited = 0;
        $said = [];
        while (($deploying = $this->deployingAmong($users)) !== []) {
            foreach ($deploying as $username) {
                if (isset($said[$username])) {
                    continue;
                }
                $said[$username] = true;
                $this->line("Waiting for project '{$username}' to finish deploying before rebuilding it for the PHP webserver switch");
            }
            if ($waited >= $seconds) {
                return $deploying[0];
            }
            $step = min($this->deployWaitPollSeconds(), $seconds - $waited);
            sleep($step);
            $waited += $step;
        }

        return null;
    }

    /**
     * @param  list<User>  $users
     * @return list<string>
     */
    private function deployingAmong(array $users): array
    {
        $deploying = [];
        foreach ($users as $user) {
            if ($this->projectIsDeploying($user->username)) {
                $deploying[] = $user->username;
            }
        }

        return $deploying;
    }

    /** Whether the account's deploy lock is held: its project is deploying, or being backed up or restored. */
    protected function projectIsDeploying(string $username): bool
    {
        return (new DeployLock(new DeployLogPaths($username)))->isHeld();
    }

    private function deployWaitSeconds(): int
    {
        $seconds = getenv(self::DEPLOY_WAIT_SECONDS_ENV);

        return max(0, (int) ($seconds === false || $seconds === '' ? self::DEPLOY_WAIT_SECONDS_DEFAULT : $seconds));
    }

    protected function deployWaitPollSeconds(): int
    {
        return self::DEPLOY_WAIT_POLL_SECONDS;
    }

    private function stillDeployingLine(string $username, int $seconds): string
    {
        $holder = DeployLock::heldBy($username);
        $busy = in_array($holder, [
            DeployLock::HOLDER_DELETE,
            DeployLock::HOLDER_BACKUP,
            DeployLock::HOLDER_RESTORE,
            DeployLock::HOLDER_ENV_VARS,
        ], true) ? 'is still busy' : 'is still deploying';

        return sprintf(
            "Project '%s' %s after waiting %d s (%s); not rebuilding any project for the PHP webserver switch.",
            $username,
            $busy,
            $seconds,
            rtrim(DeployLock::busyMessage($username), '.'),
        );
    }

    /** A project that failed because it is deploying says so: that is the reason the switch could not rebuild it. */
    protected function failed(User $user, \Throwable $e): string
    {
        if ($e instanceof DeployAlreadyRunningException) {
            return sprintf("Project '%s' is deploying (%s).", $user->username, rtrim($e->getMessage(), '.'));
        }

        return parent::failed($user, $e);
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

    /**
     * A project of a switch waits, bounded, for a deploy of its own first: the run waited for every project before it
     * stopped the old PHP webserver, but a deploy, push or staging copy started after that wait took the project's lock,
     * its rebuild failed on it, and the whole switch rolled back with every PHP site on a webserver that was already
     * gone. Still deploying when the wait runs out, it fails as before and names the deploy.
     */
    protected function applyTo(User $user): void
    {
        if ($this->keepsItsContainer($user)) {
            return;
        }
        if ($this->option('webserver-switch')) {
            $this->waitForDeploys([$user]);
        }
        $this->started = microtime(true);
        Cache::lock(DomainPhpVersion::lockKey($user), DomainPhpVersion::LOCK_SECONDS)
            ->block(DomainPhpVersion::LOCK_SECONDS, fn () => $this->rebuildProject($user->fresh() ?? $user));
    }

    /**
     * Under the account's PHP version lock: a version change writes the same handler services and FPM pool this
     * rebuild writes, so the two must not run at once. The project is read again once the lock is held, so the
     * rebuild writes the version a change that ran before it stored.
     */
    private function rebuildProject(User $user): void
    {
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
            if ($this->option('webserver-switch')) {
                $this->withWebserverConfig(fn () => $this->routeOwnSitesOnFront($user));
            }
        }
    }

    /**
     * This project's sites on the front, right after its rebuild: the PHP webserver it moved to serves them now, and
     * without this the front keeps sending them to the one the switch replaced until the host-wide render at the end,
     * which on a fleet of a hundred projects is minutes of 502 for every site rebuilt early.
     */
    private function routeOwnSitesOnFront(User $user): void
    {
        $this->system->webserver()->routeOnFront(...$user->getDomains());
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
            $kept = self::storedDomainVhostFiles();
            foreach ($this->webservers as $webserver) {
                try {
                    $dir = $this->system->engineDirPath()."/webserver-config/{$webserver}/vhosts";
                    $this->system->exec(self::wipeCommand($dir, $kept));
                } catch (\Exception) {
                }
            }
        }

        $this->system->webserver()->rebuildDomains();
    }

    /**
     * Kept for the render that ends the run: a webserver reloaded before it reached a site would drop its vhost and 404.
     *
     * @return list<string>
     */
    private static function storedDomainVhostFiles(): array
    {
        $files = [];
        foreach (Domain::query()->pluck('domain') as $name) {
            $files[] = "{$name}.conf";
            $files[] = "{$name}.xml";
        }

        return $files;
    }

    /**
     * An argv, as one shell line naming every domain of a large host would pass the kernel's argument limit.
     *
     * @param  list<string>  $kept
     * @return list<string>
     */
    private static function wipeCommand(string $dir, array $kept): array
    {
        $command = ['find', $dir, '-mindepth', '1', '-maxdepth', '1'];
        foreach ($kept as $name) {
            array_push($command, '!', '-name', $name);
        }

        return [...$command, '-exec', 'rm', '-rf', '{}', '+'];
    }

    protected function project(User $user): Project
    {
        return $user->project();
    }
}
