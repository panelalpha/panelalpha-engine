<?php

namespace App;

use App\Exceptions\DockerErrorException;
use App\Lib\Deploy\DeployLog\StepWatchdog;
use App\Models\User as ModelsUser;
use App\System\EnginePaths;
use App\System\EngineUpdate;
use App\System\EngineUpdateCheck;
use App\System\Filesystem;
use App\System\HostProcess;
use App\System\Network;
use App\System\Privileged;
use App\System\ProcessRunner;
use App\System\Project as SystemProject;
use App\System\Projects;
use App\System\Services\Exim;
use App\System\Services\Modsec;
use App\System\Services\Mysql;
use App\System\Services\Pgsql;
use App\System\Services\Php;
use App\System\Services\PureFtpd;
use App\System\Services\Sftp;
use App\System\Services\Webserver;
use App\System\UsernamePolicy;
use Exception;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;

class System implements ProcessRunner
{
    public const HOLDER_ACCOUNT = 'account';

    public const HOLDER_HOME = 'home directory';

    public const HOLDER_PROJECT_DIRECTORY = 'project directory';

    public const HOLDER_CONTAINER = 'container';

    /** A host group with no account of its name: `useradd -U` refuses to make the account's own group then. */
    public const HOLDER_GROUP = 'group';

    /**
     * The two roots every other path derives from; methods rather than
     * constants so a test subclass can redirect every derived path at once.
     */
    public function homesDirPath(): string
    {
        return EnginePaths::HOMES_DIR;
    }

    public function engineDirPath(): string
    {
        return EnginePaths::ENGINE_DIR;
    }

    /**
     * A push's rollback dumps, replayed as the sites database's root: in core's own storage, which no account's
     * container mounts, never in the target's home.
     */
    public function pushRollbacksDirPath(): string
    {
        return storage_path('push-rollback');
    }

    /** Built from this instance's roots, so a subclass's override still wins. */
    public function paths(): EnginePaths
    {
        return new EnginePaths($this->engineDirPath(), $this->homesDirPath());
    }

    public function projectsDirPath(): string
    {
        return $this->paths()->projectsDir();
    }

    public function templatesDirPath(): string
    {
        return $this->paths()->templatesDir();
    }

    public function projectFilesTemplateDirPath(?string $template = null): string
    {
        return $this->paths()->projectFilesTemplateDir($template);
    }

    public function projectDomainTemplateDirPath(?string $template = null): string
    {
        return $this->paths()->projectDomainTemplateDir($template);
    }

    public function projectHomeTemplateDirPath(?string $template = null): string
    {
        return $this->paths()->projectHomeTemplateDir($template);
    }

    public function composeFilePath(): string
    {
        return $this->paths()->composeFile();
    }

    public function projectDirPath(string $username): string
    {
        return $this->paths()->projectDir($username);
    }

    public function projectHomeDirPath(string $username): string
    {
        return $this->paths()->projectHomeDir($username);
    }

    public function filesystem(): Filesystem
    {
        return new Filesystem($this);
    }

    public function directoryExists(string $path): bool
    {
        return $this->filesystem()->directoryExists($path);
    }

    public function fileExists(string $path): bool
    {
        return $this->filesystem()->fileExists($path);
    }

    public function fileGetContents(string $path): string
    {
        return $this->filesystem()->fileGetContents($path);
    }

    public function filePutContents(
        string $path,
        string $contents,
        ?string $chown = null,
        ?string $chmod = null,
    ): void {
        $this->filesystem()->filePutContents($path, $contents, $chown, $chmod);
    }

    public function makeDirWithParents(string $target, ?string $chown = null): void
    {
        $this->filesystem()->makeDirWithParents($target, $chown);
    }

    public function network(): Network
    {
        return new Network($this);
    }

    public function php(): Php
    {
        return new Php($this);
    }

    public function webserver(): Webserver
    {
        return new Webserver($this);
    }

    public function modsec(): Modsec
    {
        return new Modsec($this);
    }

    public function mysql(): Mysql
    {
        return new Mysql($this);
    }

    public function pgsql(): Pgsql
    {
        return new Pgsql($this);
    }

    public function ftp(): PureFtpd
    {
        return new PureFtpd($this);
    }

    public function sftp(): Sftp
    {
        return new Sftp($this);
    }

    public function exim(): Exim
    {
        return new Exim($this);
    }

    /**
     * @return ?array{
     *   started_at: ?int,
     *   finished_at: ?int,
     *   pid: ?int,
     *   exit_code: ?int,
     *   tail_stdout: ?string,
     *   tail_stderr: ?string,
     *   from_version: ?string,
     *   to_version: ?string,
     *   logs_path: string
     * }
     */
    public function getLatestChangeWebserverInfo(): ?array
    {
        return $this->webserver()->getLatestChangeWebserverInfo();
    }

    public function runChangeWebserverScript(string $newWebserver, ?string $serialNumber = null): void
    {
        $this->webserver()->runChangeWebserverScript($newWebserver, $serialNumber);
    }

    public function isChangeWebserverScriptRunning(): bool
    {
        return $this->webserver()->isChangeWebserverScriptRunning();
    }

    public function runChangeProxyServerScript(string $proxyServer, ?string $serialNumber = null): void
    {
        $this->webserver()->runChangeProxyServerScript($proxyServer, $serialNumber);
    }

    public function isWebserverActive(string $webserver): bool
    {
        return $this->webserver()->isActive($webserver);
    }

    public function isProxyServerActive(string $proxyServer): bool
    {
        return $this->webserver()->isProxyServerActive($proxyServer);
    }

    /**
     * Render every domain's config and apply it, reporting whether the reload
     * reached the webserver.
     *
     * @return bool false when the proxy was down and the reload is pending in the background
     */
    public function rebuildDomains(): bool
    {
        $this->webserver()->rebuildConfig();

        return $this->reloadWebserver();
    }

    /**
     * {@see rebuildDomains()} once a project's domains and their vhosts are gone: the other domains' vhosts are
     * not written again ({@see Webserver::rebuildAfterDomainsRemoved()}).
     *
     * @return bool false when the proxy was down and the reload is pending in the background
     */
    public function rebuildAfterDomainsRemoved(): bool
    {
        $this->webserver()->rebuildAfterDomainsRemoved();

        return $this->reloadWebserver();
    }

    /**
     * Reload the webserver, deferring when its container is not running. The config
     * on disk is already rendered, so a proxy that comes back loads it anyway.
     *
     * @return bool false when the reload was scheduled in the background instead
     */
    public function reloadWebserver(): bool
    {
        try {
            $this->webserver()->reload();

            return true;
        } catch (DockerErrorException $e) {
            if (! $e->isContainerUnavailable()) {
                throw $e;
            }
            Log::warning('Webserver container is not running; reload scheduled in the background', [
                'error' => $e->getMessage(),
            ]);
        }

        $this->scheduleWebserverReload();

        return false;
    }

    /**
     * {@see rebuildDomains()} for one project whose change shows only in its own vhosts (a suspend or unsuspend): the
     * other sites are not written again ({@see Webserver::rebuildProjectDomains()}).
     *
     * The domains are read again, after the caller saved the change: a rename that swapped the main domain's row since
     * the project was loaded renders the new row itself only if it read the change.
     *
     * @return bool false when the proxy was down and the reload is pending in the background
     */
    public function rebuildProjectDomains(ModelsUser $user): bool
    {
        $user->unsetRelation('domains');
        $this->webserver()->rebuildProjectDomains(...$user->getDomains());

        return $this->reloadWebserver();
    }

    /** Best-effort: a failure to schedule is only logged. */
    private function scheduleWebserverReload(): void
    {
        try {
            $this->webserver()->scheduleWebserverReloadInBackground();
        } catch (\Throwable $scheduleError) {
            Log::warning('Could not schedule a background webserver reload: '.$scheduleError->getMessage());
        }
    }

    public function project(ModelsUser $model): SystemProject
    {
        return new SystemProject($this, $model);
    }

    public function projects(): Projects
    {
        return new Projects($this);
    }

    /**
     * Whether this host could take a project by that name: the name itself has
     * to be acceptable ({@see UsernamePolicy}) and nothing here may hold it
     * already ({@see usernameHolders}).
     */
    public function isUsernameAvailable(string $username): bool
    {
        return UsernamePolicy::isAcceptable($username) && $this->usernameHolders($username) === [];
    }

    /**
     * What keeps the host from taking $username, in the order an operator looks: the account (or a group of that name
     * without one), its home, the project directory, a container. Empty when nothing holds it.
     *
     * @return list<string>
     *
     * @throws Exception
     */
    public function usernameHolders(string $username): array
    {
        $holders = [];
        if ($this->isUidExists($username)) {
            $holders[] = self::HOLDER_ACCOUNT;
        } elseif ($this->isGroupExists($username)) {
            $holders[] = self::HOLDER_GROUP;
        }
        if (is_dir($this->projectHomeDirPath($username))) {
            $holders[] = self::HOLDER_HOME;
        }
        if (is_dir($this->projectDirPath($username))) {
            $holders[] = self::HOLDER_PROJECT_DIRECTORY;
        }
        if ($this->isContainerNameTaken($username)) {
            $holders[] = self::HOLDER_CONTAINER;
        }

        return $holders;
    }

    /**
     * A host container of that name, in any state. The account's DinD container
     * is named after the account, so `compose up` would fail on the conflict.
     */
    public function isContainerNameTaken(string $name): bool
    {
        $result = $this->runProcess(Privileged::docker()->containerNamed($name));

        return $result->isSuccessful() && trim($result->getOutput()) !== '';
    }

    /**
     * Whether the host has that user. `id -u` answers 0 for one and 1 for none; any other answer leaves the question
     * open, so it raises instead of reading as "no account".
     *
     * @throws Exception
     */
    public function isUidExists(string $username): bool
    {
        $result = $this->runProcessOnHost(Privileged::users()->uid($username));

        $error = $result->getErrorOutput() ?: $result->getOutput();
        if (! $result->isSuccessful() && Privileged::hostNamespacesUnavailable($error)) {
            throw new Exception($error);
        }

        $code = $result->getExitCode();

        return match ($code) {
            0 => true,
            1 => false,
            default => throw new Exception(
                "The host did not answer whether the account '{$username}' exists (exit code "
                .($code === null ? 'none' : (string) $code).'): '.trim($error)
            ),
        };
    }

    /**
     * Whether the host has a group of that name. `getent` answers 0 for one and 2 for none (1, a lookup it could not
     * make, finds none either); any other answer leaves the question open, so it raises instead of reading as "no group".
     *
     * @throws Exception
     */
    public function isGroupExists(string $name): bool
    {
        $result = $this->runProcessOnHost(Privileged::users()->group($name));
        if ($result->isSuccessful()) {
            return true;
        }

        $error = $result->getErrorOutput() ?: $result->getOutput();
        if (Privileged::hostNamespacesUnavailable($error)) {
            throw new Exception($error);
        }

        $code = $result->getExitCode();

        return match ($code) {
            1, 2 => false,
            default => throw new Exception(
                "The host did not answer whether the group '{$name}' exists (exit code "
                .($code === null ? 'none' : (string) $code).'): '.trim($error)
            ),
        };
    }

    /**
     * The host's hosting accounts, by name, with whether this engine made each one.
     *
     * @return array<string, array{uid: int, gid: int, home: string, shell: string, engine: bool}>
     *
     * @throws DockerErrorException
     * @throws Exception
     */
    public function hostingAccounts(): array
    {
        $accounts = [];
        $lines = preg_split('/\R/', trim($this->execOnHost(Privileged::users()->hostingAccounts()))) ?: [];
        foreach ($lines as $line) {
            $fields = explode("\t", $line);
            if (count($fields) !== 6) {
                continue;
            }
            $accounts[$fields[0]] = [
                'uid' => (int) $fields[1],
                'gid' => (int) $fields[2],
                'home' => $fields[3],
                'shell' => $fields[4],
                'engine' => $fields[5] === '1',
            ];
        }

        return $accounts;
    }

    public function isComposeServiceRunning(string $service): bool
    {
        $services = explode("\n", trim($this->exec(Privileged::engineServices($this->composeFilePath())->runningServices())));

        return in_array($service, $services);
    }

    public function processes(): HostProcess
    {
        return new HostProcess($this);
    }

    /**
     * Run to completion and return stdout, or throw. The five process methods
     * stay here calling each other through $this, so a test overriding any
     * one of them stops every real command. {@see HostProcess}
     *
     * @param  string|list<string>  $cmd
     *
     * @throws DockerErrorException
     * @throws Exception
     */
    public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
    {
        return $this->processes()->exec($cmd, $env, $timeout);
    }

    /**
     * A command the gateway built, in the host's namespaces ({@see Privileged::onHost()}).
     *
     * @param  list<string>  $cmd
     *
     * @throws DockerErrorException
     */
    public function execOnHost(array $cmd, array $env = [], int $timeout = 600): string
    {
        return $this->exec(Privileged::onHost($cmd), $env, $timeout);
    }

    /**
     * @param  string|list<string>  $cmd
     */
    public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
    {
        return $this->processes()->run($cmd, $env, $timeout);
    }

    /**
     * @param  string|list<string>  $cmd
     */
    public function runProcessWithCallbacks(
        string|array $cmd,
        array $env = [],
        int $timeout = 600,
        ?callable $onStart = null,
        ?callable $onOutput = null,
        ?StepWatchdog $watchdog = null
    ): Process {
        return $this->processes()->runWithCallbacks($cmd, $env, $timeout, $onStart, $onOutput, $watchdog);
    }

    /**
     * A command the gateway built, in the host's namespaces ({@see Privileged::onHost()}).
     *
     * @param  list<string>  $cmd
     */
    public function runProcessOnHost(array $cmd, array $env = [], int $timeout = 600): Process
    {
        return $this->runProcess(Privileged::onHost($cmd), $env, $timeout);
    }

    public function update(): EngineUpdate
    {
        return new EngineUpdate($this);
    }

    public function updateCheck(): EngineUpdateCheck
    {
        return new EngineUpdateCheck;
    }

    /**
     * @return ?array{
     *   started_at: ?int,
     *   finished_at: ?int,
     *   pid: ?int,
     *   exit_code: ?int,
     *   failed: bool,
     *   result: ?string,
     *   reason: ?string,
     *   tail_stdout: ?string,
     *   tail_stderr: ?string,
     *   from_version: ?string,
     *   to_version: ?string,
     *   progress: ?int,
     *   step: ?string,
     *   logs_path: string
     * }
     */
    public function getLatestUpdateInfo(): ?array
    {
        return $this->update()->latest();
    }

    public function runUpdateScript(?string $licenseKey = null): void
    {
        $this->update()->run($licenseKey);
    }

    public function isUpdateScriptRunning(): bool
    {
        return $this->update()->isRunning();
    }
}
