<?php

namespace App\System\Project\PhpHosting;

use App\Models\User as ModelsUser;
use App\System\ProcessRunner;
use App\System\Project\PhpHosting;
use App\System\Project\PhpHosting\Services\Service;
use App\System\Project\PhpHosting\Services\ServiceManager;
use Illuminate\Support\Facades\Log;

final class FpmStack implements PhpStack
{
    use FpmPoolSettings;

    /** restartScript() exit status: the account runs no handler of this version. */
    public const EXIT_NOT_MANAGED = ServiceManager::EXIT_NOT_MANAGED;

    /** testConfigScript() exit status: php-fpm refuses the configuration (its own status for that). */
    public const EXIT_CONFIG_REFUSED = 78;

    public function __construct(
        private ProcessRunner $system,
        private ModelsUser $model,
    ) {}

    public function dockerfileTemplateName(): string
    {
        return 'Dockerfile-fpm';
    }

    public function composeTemplateName(): string
    {
        return 'docker-compose.yml-fpm';
    }

    public function applySettings(PhpHosting $project): void
    {
        $this->applyPhpFpmSettings($project);
        (new EnvironmentSetup)->applyRedisSettings($project);
    }

    public function entrypointInitScripts(PhpHosting $project): array
    {
        return [];
    }

    public function services(PhpHosting $project): array
    {
        return $this->phpServices();
    }

    public function waitForAllRunning(PhpHosting $project, int $tries = 12, int $intervalSeconds = 5): void {}

    /** A restart prints only the stray master it had to stop, and that is logged. */
    public function restartPhpHandler(PhpHosting $project, string $phpVersion): void
    {
        $this->runHandlerScript(
            $project,
            $phpVersion,
            self::restartScript($project->services(), $phpVersion),
            'restart'
        );
    }

    /**
     * A handler that started after its pool gained the short user INI cache reads a saved file on its own, and
     * signals nothing; one that started before it still caches the file for five minutes, so its workers are
     * told to quit until it starts again. A busy worker finishes its request first and the master replaces it,
     * so the signal is the success: a full pool does not fail the save.
     */
    public function reloadPhpHandler(PhpHosting $project, string $phpVersion): void
    {
        $this->runHandlerScript($project, $phpVersion, self::reloadScript($phpVersion), 'reload');
    }

    /**
     * SIGUSR2: the master starts itself again under the same PID, reads php.ini and the pool afresh and keeps its
     * listening socket, so a request arriving meanwhile waits instead of failing; a restart closes the socket for
     * about a second. The supervisor sees no exit, and busy workers get the timeout of {@see PhpErrorLogConfig::FPM_GLOBAL}
     * to finish their requests. A master told to reload into a configuration it refuses exits, so the configuration is
     * tested first and a refused one leaves the running master as it is.
     */
    public function reloadPhpConfig(PhpHosting $project, string $phpVersion): void
    {
        $this->runHandlerScript($project, $phpVersion, self::reloadConfigScript($phpVersion), 'reload');
    }

    /** Inside the account: test the configuration, signal the running master to reload, then wait for it. */
    public static function reloadConfigScript(string $phpVersion): string
    {
        $version = self::version($phpVersion);
        $master = self::masterPattern($version);
        $notManaged = self::EXIT_NOT_MANAGED;

        return <<<BASH
            master=\$(pgrep -f '{$master}' | head -n 1)
            [ -n "\$master" ] || exit {$notManaged}
            tested=\$(php-fpm{$version} -t 2>&1) || { printf '%s\\n' "\$tested" >&2; exit 1; }
            kill -USR2 "\$master" || { echo 'php-fpm{$version} could not be signalled' >&2; exit 1; }
            sleep 1
            BASH."\n".self::waitForMaster($version);
    }

    /**
     * Why php-fpm would not start on the version's php.ini and pool as they are on disk, or null when it would. Null
     * too when that cannot be asked: an account image without that php-fpm, or an account that is not running.
     */
    public function configRefusal(PhpHosting $project, string $phpVersion): ?string
    {
        $process = $this->system->runProcess($project->execArgv(['bash', '-c', self::testConfigScript($phpVersion)]));
        if ($process->getExitCode() !== self::EXIT_CONFIG_REFUSED) {
            return null;
        }

        return self::refusalOf($process->getOutput());
    }

    /** Inside the account: php-fpm's own test of the configuration it would start on. */
    public static function testConfigScript(string $phpVersion): string
    {
        $version = self::version($phpVersion);
        $refused = self::EXIT_CONFIG_REFUSED;

        return <<<BASH
            command -v php-fpm{$version} >/dev/null 2>&1 || exit 0
            tested=\$(php-fpm{$version} -t 2>&1) && exit 0
            printf '%s\\n' "\$tested"
            exit {$refused}
            BASH;
    }

    /**
     * php-fpm's reasons from its test output, without the timestamps and the two lines it prints after every refusal.
     */
    public static function refusalOf(string $output): string
    {
        $reasons = [];
        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            $line = trim((string) preg_replace('/^\[[^\]]*\]\s*/', '', trim($line)));
            if ($line === '' || preg_match('/^(NOTICE|WARNING):/', $line) === 1
                || preg_match('/^ERROR: (failed to post process the configuration|FPM initialization failed)$/', $line) === 1) {
                continue;
            }
            $reasons[] = (string) preg_replace('/^(ALERT|ERROR): /', '', $line);
        }

        return $reasons === [] ? 'php-fpm refuses its configuration.' : implode('; ', array_unique($reasons));
    }

    /** Whether the version's master runs, given the few seconds a master started a moment ago takes. */
    public function isRunning(PhpHosting $project, string $phpVersion): bool
    {
        return $this->system->runProcess($project->execArgv(['bash', '-c', self::runningScript($phpVersion)]))->getExitCode() === 0;
    }

    /** Inside the account: exit 0 once the version's master runs, 1 when none does within ten seconds. */
    public static function runningScript(string $phpVersion): string
    {
        return self::waitForMaster(self::version($phpVersion));
    }

    /**
     * A master that its retired service did not stop is stopped here: one started before the account's php-fpm
     * services drained runs on, outside the service the retire signals.
     */
    public function stopLeftoverHandler(PhpHosting $project, string $phpVersion): void
    {
        $process = $this->system->runProcess($project->execArgv(['bash', '-c', self::leftoverStopScript($phpVersion)]));
        $output = $process->isStarted() ? trim($process->getOutput()) : '';
        if ($output !== '') {
            Log::warning("{$project->username()}: {$output}");
        }
    }

    /**
     * Inside the account: SIGQUIT to every master of the version, then, after ten seconds, SIGKILL to what is left
     * and to its workers, which would otherwise keep serving on the inherited socket. Names on stdout what it stopped.
     */
    public static function leftoverStopScript(string $phpVersion): string
    {
        $version = self::version($phpVersion);
        $master = self::masterPattern($version);

        return <<<BASH
            masters=\$(pgrep -d ' ' -f '{$master}') || exit 0
            echo "stopped a php-fpm{$version} master left running after its service was retired: \$masters"
            kill -QUIT \$masters 2>/dev/null
            for _ in \$(seq 20); do pgrep -f '{$master}' >/dev/null || exit 0; sleep 0.5; done
            for m in \$masters; do pkill -KILL -P "\$m" 2>/dev/null; done
            kill -KILL \$masters 2>/dev/null
            exit 0
            BASH;
    }

    private function runHandlerScript(PhpHosting $project, string $phpVersion, string $script, string $action): void
    {
        $process = $this->system->runProcess($project->execArgv(['bash', '-c', $script]));
        if ($process->getExitCode() === self::EXIT_NOT_MANAGED) {
            throw new PhpHandlerNotRunning("php-fpm{$phpVersion} is not a service of {$project->username()}");
        }
        if (! $process->isSuccessful()) {
            $message = trim($process->getErrorOutput() ?: $process->getOutput());
            throw new \RuntimeException("Could not {$action} php-fpm{$phpVersion}: {$message}");
        }
        $output = $process->isStarted() ? trim($process->getOutput()) : '';
        if ($output !== '') {
            Log::warning("{$project->username()}: {$output}");
        }
    }

    /** Inside the account: restart php-fpm$phpVersion through $services, then wait for its master. */
    public static function restartScript(ServiceManager $services, string $phpVersion): string
    {
        $name = 'php-fpm'.self::version($phpVersion);

        return $services->restartScript($name, self::masterPattern($phpVersion))."\n".self::waitForMaster($phpVersion);
    }

    /** Inside the account: nothing to do while the running master carries the short cache, tell its workers to quit otherwise. */
    public static function reloadScript(string $phpVersion): string
    {
        $version = self::version($phpVersion);
        $master = self::masterPattern($version);
        $notManaged = self::EXIT_NOT_MANAGED;
        $pool = self::poolFile($version);
        $ttl = PhpErrorLogConfig::POOL_USER_INI_CACHE_TTL_LINE;

        return <<<BASH
            master=\$(pgrep -f '{$master}' | head -n 1)
            [ -n "\$master" ] || exit {$notManaged}
            replace_workers() {
              pgrep -P "\$master" >/dev/null || exit 0
              pkill -QUIT -P "\$master"
              [ \$? -le 1 ] && exit 0
              echo 'php-fpm{$version} could not signal its workers' >&2
              exit 1
            }
            grep -Fxq '{$ttl}' '{$pool}' 2>/dev/null || replace_workers
            age=\$(ps -o etimes= -p "\$master" 2>/dev/null | tr -d '[:space:]')
            written=\$(stat -c %Y '{$pool}' 2>/dev/null)
            [ -n "\$age" ] && [ -n "\$written" ] || replace_workers
            case "\$age\$written" in *[!0-9]*) replace_workers ;; esac
            [ \$(( \$(date +%s) - age )) -gt "\$written" ] && exit 0
            replace_workers
            BASH;
    }

    private static function poolFile(string $phpVersion): string
    {
        return '/etc/php/'.$phpVersion.'/fpm/pool.d/www.conf';
    }

    private static function version(string $phpVersion): string
    {
        if (preg_match('/^\d+\.\d+$/', $phpVersion) !== 1) {
            throw new \InvalidArgumentException("Invalid PHP version: {$phpVersion}");
        }

        return $phpVersion;
    }

    /** Anchored, so it never matches the command line of the script that runs it. */
    private static function masterPattern(string $phpVersion): string
    {
        return '^php-fpm: master process \\(/etc/php/'.str_replace('.', '\\.', self::version($phpVersion)).'/fpm/';
    }

    private static function waitForMaster(string $phpVersion): string
    {
        $master = self::masterPattern($phpVersion);

        return <<<BASH
            for _ in \$(seq 20); do pgrep -f '{$master}' >/dev/null && exit 0; sleep 0.5; done
            echo 'php-fpm{$phpVersion} did not start' >&2
            exit 1
            BASH;
    }

    /**
     * @return list<Service>
     */
    private function phpServices(): array
    {
        $services = [];
        $usedPhpVersions = [];
        foreach ($this->model->getDomains() as $domain) {
            $ver = $domain->getPhpVersion();
            if ($ver === null) {
                continue;
            }
            if (! in_array($ver, $usedPhpVersions, true)) {
                $usedPhpVersions[] = $ver;
            }
        }
        foreach ($usedPhpVersions as $phpVersion) {
            $services[] = new Service("php-fpm{$phpVersion}", "exec php-fpm{$phpVersion} -F", drains: true);
        }

        return $services;
    }
}
