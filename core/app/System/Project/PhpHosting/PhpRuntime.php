<?php

namespace App\System\Project\PhpHosting;

use App\System\Project\PhpHosting;
use App\System\Project\PhpHosting\WordPress\MustUsePlugin;
use App\System\Project\PhpHosting\WordPress\WpCli;
use App\System\Project\WpCliMemoryHint;
use Illuminate\Support\Str;

/**
 * Project-wide PHP handler / custom.ini / WP-CLI runtime (not a single Application).
 */
final class PhpRuntime
{
    /**
     * How long a WP-CLI run may take. The engine stops waiting a little later, and the run is stopped inside the
     * account's container first: `docker exec` leaves a command running when its caller gives up, and a WP-CLI that
     * waits on a child (`tar` blocked on a full pipe) would hold the files and the disk it was filling.
     */
    public const WP_CLI_SECONDS = 570;

    /** What `timeout` exits with when it stopped the run ({@see self::WP_CLI_KILL_AFTER} later, by SIGKILL: 137). */
    public const WP_CLI_TIMED_OUT = [124, 137];

    /** Seconds between the TERM `timeout` sends to the run's whole process group and the KILL. */
    private const WP_CLI_KILL_AFTER = 10;

    /** Where the account's PHP image keeps the engine's WP-CLI. */
    public const WP_CLI_PHAR = '/opt/wp-cli.phar';

    /** Seconds the engine waits past the run's own bound, for `timeout` to stop it and the exec to report. */
    private const ENGINE_GRACE = 30;

    /**
     * What `wp core download` holds on disk at once, in MB, with some to spare: the archive (kept in WP-CLI's cache
     * too), PHP's unpacked copy of it, the directory it is unpacked into and the copy moved from there into place
     * (WordPress 7.1, en_US: 375 MB at the peak, 150 MB after). Short of it, WP-CLI either leaves files empty and
     * reports success, or falls back to `tar`, which blocks once it has written more errors than the pipe WP-CLI reads
     * last can hold, and never ends.
     */
    public const DOWNLOAD_ROOM_MB = 400;

    /** How long `wp core download` may take: a download and an unpack, well inside the time a caller waits. */
    public const DOWNLOAD_SECONDS = 240;

    /** `%1$d` the MB a download needs, `%2$s` the directory. */
    public const NO_ROOM = 'Error: WordPress core needs about %1$d MB free within the project\'s disk limit to download and '
        .'unpack, and %2$s does not have that. Free some space or raise the disk limit, then try again.';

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

    public function reloadPhpConfig(string $phpVersion): void
    {
        $this->project->stackVariant()->reloadPhpConfig($this->project, $phpVersion);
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
     * A run still going after its bound ({@see self::WP_CLI_SECONDS}, {@see self::DOWNLOAD_SECONDS} for `core download`)
     * is stopped with every process it started, and answers its exit code 124 (or 137), its output so far and a line
     * that says so. A `core download` into a directory without room for it within the disk limit fails at once with
     * exit code 1, without running.
     *
     * @param  list<string>  $args
     * @return array{stdout: string, stderr: string, exit_code: int}
     */
    public function runWpCli(array $args): array
    {
        $seconds = self::WP_CLI_SECONDS;
        $download = self::isCoreDownload($args);
        $startedAt = time();
        $startedAtNanoseconds = hrtime(true);
        if ($download) {
            $seconds = self::DOWNLOAD_SECONDS;
            $refusal = $this->downloadRoomRefusal($this->wpPathArgument($args));
            if ($refusal !== null) {
                return ['stdout' => '', 'stderr' => $refusal, 'exit_code' => 1];
            }
        }
        $command = $this->wpCliCommand($args, $seconds);

        $process = $this->project->system()->runProcess($command, [], $seconds + self::ENGINE_GRACE);
        $exitCode = $process->getExitCode();
        if ($exitCode === null) {
            throw new \Exception('Could not get exit code after running WP-CLI command: '.implode(' ', $args));
        }

        $stderr = $process->getErrorOutput();
        $timedOut = self::timedOut($exitCode, hrtime(true) - $startedAtNanoseconds, $seconds);
        if ($timedOut) {
            $stderr = ltrim(rtrim($stderr)."\nWP-CLI did not finish within {$seconds} seconds and was stopped.");
        }
        if ($download && $exitCode !== 0) {
            $this->removeDownloadLeftovers($startedAt);
        }

        $result = [
            'stdout' => $process->getOutput(),
            'stderr' => $stderr,
            'exit_code' => $exitCode,
        ];

        return $timedOut ? $result : WpCliMemoryHint::appendTo($result, $this->project->system(), $this->project->username());
    }

    /** Whether `timeout` stopped the run: a SIGKILL before its bound is not its own. */
    public static function timedOut(int $exitCode, int $nanoseconds, int $seconds): bool
    {
        return in_array($exitCode, self::WP_CLI_TIMED_OUT, true)
            && ($exitCode !== WpCliMemoryHint::EXIT_CODE || $nanoseconds >= $seconds * 1_000_000_000);
    }

    /**
     * What a failed or stopped `core download` leaves in the container's /tmp, which counts against the account's disk
     * limit: WP-CLI's archive (`wp_*.tar.gz`), its unpack directory and PHP's own copy of the unpacked archive (a
     * `php*` temporary file the size of WordPress). Only the account's own, made since the run started.
     */
    private function removeDownloadLeftovers(int $since): void
    {
        $user = $this->project->userModel();
        $command = $this->project->execArgv([
            'find', '/tmp', '-maxdepth', '1', '-user', (string) $user->getUid(), '-newermt', '@'.$since,
            '(', '-name', 'wp_*.tar.gz', '-o', '-name', 'wp-cli-extract-tarball-*', '-o', '(', '-name', 'php*', '-size', '+10M', ')', ')',
            '-exec', 'rm', '-rf', '{}', '+',
        ], $user->getUid().':'.$user->getGid());

        $this->project->system()->runProcess($command, [], 60);
    }

    /** @param  list<string>  $args */
    private static function isCoreDownload(array $args): bool
    {
        $words = array_values(array_filter($args, static fn (string $arg): bool => ! str_starts_with($arg, '-')));

        return array_slice($words, 0, 2) === ['core', 'download'];
    }

    /** The refusal of a download into $wpPath (its parent, which exists) that has no room for it; null to go ahead. */
    private function downloadRoomRefusal(?string $wpPath): ?string
    {
        if ($wpPath === null || $wpPath === '') {
            return null;
        }

        return $this->hasRoomFor(dirname($wpPath), self::DOWNLOAD_ROOM_MB) === false
            ? sprintf(self::NO_ROOM, self::DOWNLOAD_ROOM_MB, $wpPath)
            : null;
    }

    /**
     * Whether $megabytes more fit in $directory for the account: false when its disk limit (or the disk) refuses
     * them, null when that cannot be told (a filesystem without fallocate, a directory that is not there). Nothing is
     * written: the space is reserved and given back at once.
     */
    private function hasRoomFor(string $directory, int $megabytes): ?bool
    {
        $user = $this->project->userModel();
        $command = $this->project->execArgv([
            'sh', '-c', 'f="$1/.panelalpha-room-check.$$"; fallocate -l "$2" "$f"; s=$?; rm -f "$f"; exit $s',
            'room-check', $directory, $megabytes.'M',
        ], $user->getUid().':'.$user->getGid());

        $process = $this->project->system()->runProcess($command, [], 60);
        if ($process->getExitCode() === 0) {
            return true;
        }

        return preg_match('/quota exceeded|no space left/i', $process->getErrorOutput().$process->getOutput()) === 1 ? false : null;
    }

    /**
     * WP-CLI as the account, on the PHP of the domain its last `--path=` names.
     *
     * @param  list<string>  $args
     * @return list<string>
     */
    private function wpCliCommand(array $args, int $seconds): array
    {
        $wpPath = $this->wpPathArgument($args);

        $user = $this->project->userModel();
        $uid = $user->getUid();
        $gid = $user->getGid();

        return $this->project->execArgv([
            'timeout', '-k', (string) self::WP_CLI_KILL_AFTER, (string) $seconds,
            $this->phpBinaryPath($wpPath),
            '-d',
            'memory_limit='.$this->wpCliMemoryLimit($user->effectiveMemoryLimit()),
            ...WpCli::PHP_FLAGS,
            self::WP_CLI_PHAR,
            '--exec='.MustUsePlugin::MEND_ON_LOAD,
            '--exec='.MustUsePlugin::webserverContext($user),
            '--exec='.WpCli::ownDeprecationsDropped(self::WP_CLI_PHAR),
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
