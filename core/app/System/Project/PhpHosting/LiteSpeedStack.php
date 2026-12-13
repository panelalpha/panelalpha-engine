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

    public function restartPhpHandler(PhpHosting $project, string $phpVersion): void
    {
        $phpVersion = str_replace('.', '', $phpVersion);
        $this->system->runProcess($project->execArgv($project->services()->restartArgv("lsphp{$phpVersion}")));
    }

    /** lsphp reads its ini only when its service restarts. */
    public function reloadPhpConfig(PhpHosting $project, string $phpVersion): void
    {
        $this->restartPhpHandler($project, $phpVersion);
    }

    /** lsphp replaces its children only when its service restarts. */
    public function reloadPhpHandler(PhpHosting $project, string $phpVersion): void
    {
        $this->restartPhpHandler($project, $phpVersion);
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
