<?php

namespace App\System\Project\PhpHosting;

use App\Models\User as ModelsUser;
use App\System\ProcessRunner;
use App\System\Project\PhpHosting;
use App\System\Project\PhpHosting\Services\Service;
use Illuminate\Support\Facades\Log;

final class LiteSpeedStack implements PhpStack
{
    public function __construct(
        private ProcessRunner $system,
        private ModelsUser $model,
    ) {}

    public function dockerfileTemplateName(): string
    {
        return 'Dockerfile-ls';
    }

    public function composeTemplateName(): string
    {
        return 'docker-compose.yml-ls';
    }

    public function applySettings(PhpHosting $project): void
    {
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

    /** lsphp names no master that tells a start from a failed one, so its service coming up is taken as enough. */
    public function isRunning(PhpHosting $project, string $phpVersion): bool
    {
        return true;
    }

    public function restartPhpHandler(PhpHosting $project, string $phpVersion): void
    {
        $phpVersion = str_replace('.', '', $phpVersion);
        $this->system->runProcess($project->execArgv($project->services()->restartArgv("lsphp{$phpVersion}")));
    }

    /** lsphp runs only as its service, which the retire stops. */
    public function stopLeftoverHandler(PhpHosting $project, string $phpVersion): void {}

    /** lsphp reads its ini only when its service restarts. */
    public function reloadPhpConfig(PhpHosting $project, string $phpVersion): void
    {
        $this->restartPhpHandler($project, $phpVersion);
    }

    /**
     * lsphp runs with LSPHP_ENABLE_USER_INI and reads a changed .user.ini within the user_ini.cache_ttl of the ini it
     * started with, so it is left running: a restart drops the requests it serves. The engine restarts lsphp when it
     * writes that ini, so the file says what the running lsphp holds. One whose ini lacks the short cache keeps the
     * file for five minutes and is restarted.
     */
    public function reloadPhpHandler(PhpHosting $project, string $phpVersion): void
    {
        if (! self::readsUserIniWithinSeconds($project->project()->projectDirPath(), $phpVersion)) {
            $this->restartPhpHandler($project, $phpVersion);
        }
    }

    /** The version's default.ini sets the engine's short cache, and its custom.ini (read after it) does not set one. */
    public static function readsUserIniWithinSeconds(string $projectDir, string $phpVersion): bool
    {
        if (preg_match('/^\d+\.\d+$/', $phpVersion) !== 1) {
            return false;
        }
        $dir = "{$projectDir}/php/{$phpVersion}";
        $default = self::userIniCacheValues("{$dir}/default.ini");
        $custom = self::userIniCacheValues("{$dir}/custom.ini");

        return $default === [PhpErrorLogConfig::USER_INI_CACHE_TTL] && $custom === [];
    }

    /**
     * Every value the file gives user_ini.cache_ttl; null when it is there but cannot be read.
     *
     * @return ?list<string>
     */
    private static function userIniCacheValues(string $path): ?array
    {
        if (! is_file($path)) {
            return [];
        }
        $contents = @file_get_contents($path);
        if (! is_string($contents)) {
            return null;
        }
        preg_match_all('/^[ \t]*user_ini\.cache_ttl[ \t]*=[ \t]*"?([^"\r\n]*?)"?[ \t]*$/m', $contents, $matches);

        return $matches[1];
    }

    /**
     * The PHP versions the account's domains use, in the order they first appear.
     *
     * @return list<string>
     */
    public function usedPhpVersions(): array
    {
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

        return $usedPhpVersions;
    }

    /**
     * Every LSPHP setting of the plan is an environment variable of lsphp, so lsphp reads its own
     * (PHP_LSAPI_*) and php.ini can read the rest as ${NAME}.
     *
     * @return list<Service>
     */
    private function phpServices(): array
    {
        $services = [];
        $env = self::lsphpEnv($this->model->username, $this->model->getLsPhpSettings());
        foreach ($this->usedPhpVersions() as $phpVersion) {
            $phpVersionShort = str_replace('.', '', $phpVersion);
            $command = "exec runuser -u {$this->model->username} -- env {$env} /usr/local/lsws/lsphp{$phpVersionShort}/bin/lsphp -b *:90{$phpVersionShort}";
            $services[] = new Service("lsphp{$phpVersionShort}", $command);
        }

        return $services;
    }

    /**
     * `NAME=value` words for `env`: LSPHP_ENABLE_USER_INI=on first, then the settings, which may override it.
     * A name that is not a shell variable name is skipped; a value with anything but plain characters is quoted.
     *
     * @param  array<string, string>  $settings
     */
    public static function lsphpEnv(string $username, array $settings): string
    {
        $env = ['LSPHP_ENABLE_USER_INI' => 'on'];
        foreach ($settings as $name => $value) {
            $name = (string) $name;
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) !== 1) {
                Log::warning('Skipped an LSPHP setting whose name is not an environment variable name', [
                    'username' => $username,
                    'name' => $name,
                ]);

                continue;
            }
            $env[$name] = $value;
        }

        $words = [];
        foreach ($env as $name => $value) {
            $word = "{$name}={$value}";
            $words[] = preg_match('#^[A-Za-z0-9_.,:/@%+=-]*$#', $word) === 1 ? $word : escapeshellarg($word);
        }

        return implode(' ', $words);
    }
}
