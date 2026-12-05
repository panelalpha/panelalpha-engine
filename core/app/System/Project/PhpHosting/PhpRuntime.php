<?php

namespace App\System\Project\PhpHosting;

use App\System\Project\PhpHosting;
use App\System\Project\PhpHosting\WordPress\MustUsePlugin;
use App\System\Project\PhpHosting\WordPress\WpCli;
use Illuminate\Support\Str;

/**
 * Project-wide PHP handler / custom.ini / WP-CLI runtime (not a single Application).
 */
final class PhpRuntime
{
    public function __construct(
        private PhpHosting $project,
    ) {}

    public function customIniFilePath(string $phpVersion): string
    {
        return $this->project->project()->php()->customIniFilePath($phpVersion);
    }

    /**
     * @return array<string, string>
     */
    public function getCustomIniSettings(string $phpVersion): array
    {
        return $this->project->project()->php()->getCustomIniSettings($phpVersion);
    }

    /**
     * @param  array<string, string>  $settings
     *
     * @throws \ErrorException
     */
    public function updateCustomIniSettings(string $phpVersion, array $settings): void
    {
        $this->project->project()->php()->updateCustomIniSettings($phpVersion, $settings);
    }

    public function restartPhpHandler(string $phpVersion): void
    {
        $this->project->stackVariant()->restartPhpHandler($this->project, $phpVersion);
    }

    public function reloadPhpHandler(string $phpVersion): void
    {
        $this->project->stackVariant()->reloadPhpHandler($this->project, $phpVersion);
    }

    public function syncPhpHandlersScripts(): void
    {
        $this->project->services()->write($this->project->stackVariant()->services($this->project));
    }

    /**
     * @param  list<string>  $args
     * @return array{stdout: string, stderr: string, exit_code: int}
     */
    public function runWpCli(array $args): array
    {
        $command = $this->wpCliCommand($args);

        $process = $this->project->system()->runProcess($command);
        $exitCode = $process->getExitCode();
        if ($exitCode === null) {
            throw new \Exception('Could not get exit code after running WP-CLI command: '.implode(' ', $args));
        }

        return [
            'stdout' => $process->getOutput(),
            'stderr' => $process->getErrorOutput(),
            'exit_code' => $exitCode,
        ];
    }

    /**
     * WP-CLI as the account, on the PHP of the domain its last `--path=` names.
     *
     * @param  list<string>  $args
     * @return list<string>
     */
    private function wpCliCommand(array $args): array
    {
        $wpPath = $this->wpPathArgument($args);

        $user = $this->project->userModel();
        $uid = $user->getUid();
        $gid = $user->getGid();

        return $this->project->execArgv([
            $this->phpBinaryPath($wpPath),
            '-d',
            'memory_limit='.$this->wpCliMemoryLimit($user->effectiveMemoryLimit()),
            ...WpCli::PHP_FLAGS,
            '/opt/wp-cli.phar',
            '--exec='.MustUsePlugin::MEND_ON_LOAD,
            '--exec='.MustUsePlugin::webserverContext($user),
            ...$args,
        ], "{$uid}:{$gid}");
    }

    /** @param  list<string>  $args */
    private function wpPathArgument(array $args): ?string
    {
        $wpPath = null;
        foreach ($args as $arg) {
            if (Str::startsWith($arg, '--path=')) {
                $wpPath = Str::after($arg, '--path=');
            }
        }

        return $wpPath;
    }

    public function phpBinaryPath(?string $wpPath = null): string
    {
        $phpVersion = $this->phpVersionForPath($wpPath);
        if ($phpVersion === null) {
            throw new \RuntimeException("No PHP version is available for account '{$this->project->username()}'.");
        }

        $webserver = $this->project->system()->webserver()->phpServingWebserver();
        switch ($webserver) {
            case 'litespeed':
            case 'openlitespeed':
                $ver = str_replace('.', '', $phpVersion);

                return "/usr/local/lsws/lsphp{$ver}/bin/php";
            default:
                return "/usr/bin/php{$phpVersion}";
        }
    }

    private function phpVersionForPath(?string $wpPath): ?string
    {
        return $this->matchedDomainPhpVersion($wpPath) ?? $this->accountPhpVersion();
    }

    private function matchedDomainPhpVersion(?string $wpPath): ?string
    {
        if ($wpPath === null) {
            return null;
        }

        return $this->project->userModel()->findDomainByDocumentRoot($wpPath)?->getPhpVersion();
    }

    /** The account's main-domain version, then the host default; never a hard-coded minor. */
    private function accountPhpVersion(): ?string
    {
        return $this->project->userModel()->getMainDomain()?->getPhpVersion()
            ?? $this->project->system()->php()->defaultPhpVersion();
    }

    public function getPhpPort(?string $phpVersion): int
    {
        if (! $phpVersion || ! Str::contains($phpVersion, '.')) {
            return 9083;
        }

        [$major, $minor] = explode('.', $phpVersion);

        return (int) "90{$major}{$minor}";
    }

    protected function wpCliMemoryLimit(?int $containerMemoryLimitMb): string
    {
        if ($containerMemoryLimitMb === null || $containerMemoryLimitMb <= 0) {
            return '-1';
        }

        $limitMb = (int) floor($containerMemoryLimitMb * 0.75);
        if ($limitMb < 128) {
            $limitMb = min(128, $containerMemoryLimitMb);
        }

        return $limitMb.'M';
    }
}
