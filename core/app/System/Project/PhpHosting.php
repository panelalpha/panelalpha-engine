<?php

namespace App\System\Project;

use App\Exceptions\DockerErrorException;
use App\Lib\Deploy\Dind\TenantNetwork;
use App\Models\Domain as DomainModel;
use App\Models\User as ModelsUser;
use App\System;
use App\System\Privileged;
use App\System\Privileged\Arguments;
use App\System\Project as ProjectAggregate;
use App\System\Project\Dind\AccountCpu;
use App\System\Project\Dind\AccountMemory;
use App\System\Project\Dind\CpuLimitDeferred;
use App\System\Project\PhpHosting\EnvironmentSetup;
use App\System\Project\PhpHosting\FpmApacheStack;
use App\System\Project\PhpHosting\PhpRuntime;
use App\System\Project\PhpHosting\PhpStack;
use App\System\Project\PhpHosting\PhpStackResolver;
use App\System\Project\PhpHosting\Services\RunnerServiceManager;
use App\System\Project\PhpHosting\Services\S6ServiceManager;
use App\System\Project\PhpHosting\Services\ServiceManager;
use App\System\Project\PhpHosting\TenantNetworkMove;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Yaml\Yaml;

/**
 * PHP hosting Runtime (classic stack).
 */
class PhpHosting implements Runtime
{
    private ?PhpStack $stackAdapter = null;

    private ?PhpRuntime $phpRuntime = null;

    public function __construct(
        private readonly ProjectAggregate $project,
    ) {}

    public function kind(): string
    {
        return 'php-hosting';
    }

    public function project(): ProjectAggregate
    {
        return $this->project;
    }

    public function system(): System
    {
        return $this->project->system();
    }

    public function username(): string
    {
        return $this->project->username();
    }

    public function userModel(): ModelsUser
    {
        return $this->requireUserModel();
    }

    public function composeFilePath(): string
    {
        return $this->project->projectDirPath().'/docker-compose.yml';
    }

    public function exists(): bool
    {
        return file_exists($this->composeFilePath());
    }

    public function defaultServiceName(): string
    {
        return 'php';
    }

    /**
     * Project-wide PHP handler / ini / WP-CLI — not a customer Application.
     */
    public function phpRuntime(): PhpRuntime
    {
        return $this->phpRuntime ??= new PhpRuntime($this);
    }

    /**
     * @internal PHP hosting stack adapters
     */
    public function stackVariant(): PhpStack
    {
        return $this->stack();
    }

    /**
     * Put the project's memory limit on its account container, live. Without a compose file there is no container yet,
     * and the one created later takes the stored limit from the template.
     */
    public function applyMemoryLimit(): void
    {
        if ($this->exists()) {
            (new AccountMemory($this))->apply();
        }
    }

    /**
     * Put the project's CPU limit on its account container, live.
     *
     * @throws CpuLimitDeferred when the running account takes it only once it is recreated
     */
    public function applyCpuLimit(): void
    {
        if ($this->exists()) {
            (new AccountCpu($this))->apply();
        }
    }

    public function materialize(): void
    {
        $this->createFromTemplate();
        $this->buildIfMissing();
    }

    public function createFromTemplate(): void
    {
        (new EnvironmentSetup)->createFromTemplate($this, $this->stack());
    }

    /**
     * The firewall goes on again after `up`: the account's bridge port carries nothing until it is bound. An account
     * still on pash-default-network is recreated on pash-tenants, as the update moves a running one.
     */
    public function start(): void
    {
        $this->prepareTenantNetwork();
        $move = new TenantNetworkMove($this);
        $moved = $move->beforeStart();
        try {
            $this->system()->exec(Privileged::compose($this->composeFilePath())->up($moved));
        } catch (\Throwable $e) {
            if ($moved) {
                $move->startFailed();
            }
            throw $e;
        }
        $this->prepareTenantNetwork();
        if ($moved) {
            $move->afterStart();
        }
    }

    /**
     * The pash-tenants firewall, which compose needs and a reboot drops. A failure is only a warning:
     * with no rules, enable_icc still keeps the network's members apart.
     */
    private function prepareTenantNetwork(): void
    {
        try {
            $this->system()->exec(TenantNetwork::firewallArgv(), [], 60);
        } catch (\Exception $e) {
            Log::warning("Tenant network firewall not applied for {$this->username()}: ".trim($e->getMessage()));
        }
    }

    public function stop(): void
    {
        $this->system()->exec(Privileged::compose($this->composeFilePath())->down());
    }

    public function remove(): void
    {
        if ($this->exists()) {
            $this->system()->runProcess(
                Privileged::compose($this->composeFilePath())->downWithVolumes()
            );
        }
    }

    /** The php service first, which every exec into the account needs, then what the stack serves through it. */
    public function awaitReady(int $tries = 12, int $intervalSeconds = 5): void
    {
        $this->awaitServiceRunning($tries, $intervalSeconds);
        $this->stack()->waitForAllRunning($this, $tries, $intervalSeconds);
    }

    /** @throws \RuntimeException when compose still lists no running php container after the last try */
    private function awaitServiceRunning(int $tries, int $intervalSeconds): void
    {
        $tries = max(1, $tries);
        for ($try = 1; $try <= $tries; $try++) {
            if ($this->serviceRunning()) {
                return;
            }
            if ($try < $tries) {
                sleep(max(0, $intervalSeconds));
            }
        }

        throw new \RuntimeException(sprintf(
            'The %s service of %s is not running %d seconds after it was started; its container is still starting, restarting or has stopped.',
            $this->defaultServiceName(),
            $this->username(),
            ($tries - 1) * max(0, $intervalSeconds),
        ));
    }

    private function serviceRunning(): bool
    {
        try {
            $running = $this->system()->exec(Privileged::compose($this->composeFilePath())->runningServices());
        } catch (\Exception) {
            return false;
        }

        return in_array($this->defaultServiceName(), preg_split('/\R/', trim($running)) ?: [], true);
    }

    public function isRunning(): bool
    {
        $command = Privileged::compose($this->composeFilePath())->runningServices();
        $result = trim($this->system()->exec($command));

        return $result !== '';
    }

    public function build(): void
    {
        $this->system()->exec(Privileged::compose($this->composeFilePath())->build());
    }

    public function buildIfMissing(): void
    {
        $image = null;
        try {
            /** @var mixed */
            $parsed = Yaml::parseFile($this->composeFilePath());
            if (
                is_array($parsed)
                && is_array($parsed['services'])
                && is_array($parsed['services']['php'])
                && is_string($parsed['services']['php']['image'])
            ) {
                $image = Arguments::image($parsed['services']['php']['image']);
            }
        } catch (\Exception $e) {
        }
        if ($image) {
            $compose = Privileged::composeLines($this->composeFilePath());
            $this->system()->exec(
                Privileged::dockerLines()->inspectImage($image).' >/dev/null 2>&1'
                    ." || {$compose->pull()}"
                    ." || {$compose->build()}"
            );

            return;
        }

        $this->build();
    }

    /**
     * Apache-in-container domain mechanics (nginx-proxy stack only).
     */
    public function fpmApache(): ?FpmApacheStack
    {
        $stack = $this->stack();

        return $stack instanceof FpmApacheStack ? $stack : null;
    }

    public function createDomainConfig(DomainModel $domain): void
    {
        $this->fpmApache()?->createDomainConfig($this, $domain);
    }

    public function reloadWebserver(): void
    {
        $this->fpmApache()?->reloadWebserver($this);
    }

    public function rebuildDomain(DomainModel $domain): void
    {
        $apache = $this->fpmApache();
        if ($apache === null) {
            return;
        }

        $apache->rebuildDomain($this, $domain);
    }

    public function deleteDomainConfig(string $domainName): void
    {
        $this->fpmApache()?->deleteDomainConfig($this, $domainName);
    }

    /**
     * What keeps the account's processes up: s6, or the entrypoint runner on
     * an account rendered before s6. Not cached: rendering the template changes it.
     */
    public function services(): ServiceManager
    {
        return S6ServiceManager::manages($this) ? new S6ServiceManager($this) : new RunnerServiceManager($this);
    }

    /**
     * The crontab is written before this, and cron reads it when the account container starts: a container that is
     * stopped, or not up yet while the project installs, gets the change then, as a DinD account does
     * ({@see Dind\AccountCron::deliver()}). Failing there would report a saved change as failed, and a retry would
     * add the job twice.
     */
    public function reloadCron(): void
    {
        try {
            $this->services()->reload('cron');
        } catch (DockerErrorException $e) {
            if (! $e->isContainerUnavailable()) {
                throw $e;
            }
            Log::info('The account container of '.$this->username().' is not running; its cron reads the crontab when it starts.', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function runEntrypointInitScripts(): void
    {
        $this->system()->runProcess($this->execArgv([
            'bash', '-c', 'for f in /entrypoint-init.d/*.sh; do [ -f "$f" ] && bash "$f"; done; true',
        ]));
    }

    public function syncServices(): void
    {
        $this->services()->sync();
    }

    /**
     * Starts the services {@see PhpRuntime::syncPhpHandlersScripts()} added and waits for $phpVersion's handler,
     * leaving the dropped ones serving until {@see retireServices()}. An account that is not running starts them when
     * it boots.
     *
     * @throws \RuntimeException when the handler does not come up in a running account
     */
    public function startPhpHandler(string $phpVersion): void
    {
        $why = '.';
        try {
            $this->services()->start();
            $running = $this->stackVariant()->isRunning($this, $phpVersion);
        } catch (\Exception $e) {
            $running = false;
            $why = ': '.$e->getMessage();
        }
        if (! $running && $this->serviceRunning()) {
            throw new \RuntimeException("The PHP {$phpVersion} handler of {$this->username()} did not start{$why}");
        }
    }

    /** Stops the services {@see startPhpHandler()} left running, a draining one once it has finished its requests. */
    public function retireServices(): void
    {
        $this->services()->retire();
    }

    /** @see PhpStack::stopLeftoverHandler() */
    public function stopLeftoverPhpHandler(string $phpVersion): void
    {
        if ($this->serviceRunning()) {
            $this->stackVariant()->stopLeftoverHandler($this, $phpVersion);
        }
    }

    /**
     * $command in the account's php container, as $user (`uid:gid`) when given, through the host daemon's Engine API.
     *
     * @param  list<string>  $command
     * @return list<string>
     */
    public function execArgv(array $command, string $user = ''): array
    {
        return Privileged::accountContainer($this->username())->exec($command, $user);
    }

    public function reloadApache(): void
    {
        $this->fpmApache()?->reloadApache($this);
    }

    public function enableApacheMod(string $mod): void
    {
        $this->fpmApache()?->enableApacheMod($this, $mod);
    }

    public function disableApacheMod(string $mod): void
    {
        $this->fpmApache()?->disableApacheMod($this, $mod);
    }

    public function rebuildDomains(): void
    {
        $this->fpmApache()?->rebuildDomains($this);
    }

    public function deleteAllDomainsConfigs(): void
    {
        $this->fpmApache()?->deleteAllDomainsConfigs($this);
    }

    protected function requireUserModel(): ModelsUser
    {
        return $this->project->model();
    }

    private function stack(): PhpStack
    {
        return $this->stackAdapter ??= PhpStackResolver::resolve(
            $this->system(),
            $this->requireUserModel(),
            $this,
        );
    }
}
