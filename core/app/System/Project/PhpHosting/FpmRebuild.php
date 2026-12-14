<?php

namespace App\System\Project\PhpHosting;

use App\Lib\Project\ProjectOverview;
use App\System\Project\PhpHosting;
use Illuminate\Support\Facades\Log;

/**
 * What a rebuild puts in force on php-fpm. The rebuild renders each version's pool and php.ini again, but a running
 * master reads them only when it starts or reloads: the pool settings the rebuild was asked to apply stayed out of
 * force, and a pool php-fpm refuses lay in wait for the next start (a container restart, a webserver switch), which then
 * left the site at 503 with nothing reporting it.
 *
 * Read before the rebuild, applied after its `up`: each version whose files changed is tested with php-fpm's own
 * test, a refused pool is put back to the one before, each version the domains serve is reloaded in place (its running
 * requests finish) or started when no master runs, and the rebuild fails, naming why, when php-fpm refused a pool or a
 * served version still runs no master.
 */
final class FpmRebuild
{
    private const POOL_FILE = 'fpm/pool.d/www.conf';

    private const INI_FILE = 'default.ini';

    /** Why the last rebuild left a served version without a php-fpm master; null when every one ran. */
    public const DETAIL = 'php_handler_not_running';

    /**
     * @param  array<string, array{pool: string|false, ini: string|false}>  $before  version => its files before the rebuild
     */
    private function __construct(
        private readonly PhpHosting $project,
        private readonly FpmStack $fpm,
        private readonly array $before,
    ) {}

    /** Null where php-fpm does not serve the project's PHP (lsphp). */
    public static function before(PhpHosting $project): ?self
    {
        $stack = $project->stackVariant();
        if (! $stack instanceof FpmStack && ! $stack instanceof FpmApacheStack) {
            return null;
        }

        $before = [];
        foreach ($project->system()->php()->listAvailablePhpVersions() as $version) {
            $before[$version] = self::filesOf($project, $version);
        }

        return new self($project, new FpmStack($project->system(), $project->userModel()), $before);
    }

    /**
     * @throws \RuntimeException naming each version php-fpm refused, or a served version that runs no master
     */
    public function apply(): void
    {
        $refused = [];
        $changed = [];
        foreach ($this->before as $version => $files) {
            if (self::filesOf($this->project, $version) === $files) {
                continue;
            }
            $refusal = $this->fpm->configRefusal($this->project, $version);
            if ($refusal === null) {
                $changed[] = $version;

                continue;
            }
            $refused[$version] = $refusal;
            $this->putPoolBack($version, $files['pool']);
        }

        $notRunning = [];
        foreach ($this->servedVersions() as $version) {
            if (! $this->bringUp($version, in_array($version, $changed, true))) {
                $notRunning[] = $version;
            }
        }

        $problems = [];
        foreach ($refused as $version => $refusal) {
            $problems[] = "php-fpm{$version} refuses the PHP {$version} pool settings, so the pool it had is kept: {$refusal}";
        }
        foreach ($notRunning as $version) {
            $problems[] = "php-fpm{$version} is not running, so the sites on PHP {$version} cannot be served.";
        }
        $this->recordServing($notRunning === [] ? null : implode(' ', array_slice($problems, count($refused))));
        if ($problems !== []) {
            throw new \RuntimeException(implode(' ', $problems));
        }
    }

    /**
     * A refused pool leaves the old master serving, so the project stays live; a served version with no master does
     * not, and the project reads as down ({@see ProjectOverview::status()}) with the reason as its error until a
     * rebuild finds every served version running again.
     */
    private function recordServing(?string $notServing): void
    {
        $user = $this->project->userModel();
        $details = $user->getDetails();
        $recorded = $details[self::DETAIL] ?? null;
        if (! $user->exists || $recorded === $notServing) {
            return;
        }
        $error = ($details['error'] ?? null) === $recorded ? $notServing : ($notServing ?? $details['error'] ?? null);
        $user->setDetails([self::DETAIL => $notServing, 'error' => $error]);
        $user->save();
    }

    /** A running master reloads what changed; one that is not running is started on what is on disk. */
    private function bringUp(string $version, bool $changed): bool
    {
        try {
            if ($this->fpm->isRunning($this->project, $version)) {
                if ($changed) {
                    $this->fpm->reloadPhpConfig($this->project, $version);
                }

                return true;
            }
            $this->fpm->restartPhpHandler($this->project, $version);

            return true;
        } catch (PhpHandlerNotRunning) {
            return false;
        } catch (\RuntimeException $e) {
            Log::warning("{$this->project->username()}: {$e->getMessage()}");

            return $this->fpm->isRunning($this->project, $version);
        }
    }

    /** Written in place: the account mounts the pool's directory, and the master reads the file when it starts. */
    private function putPoolBack(string $version, string|false $pool): void
    {
        if ($pool === false) {
            return;
        }
        $path = self::path($this->project, $version, self::POOL_FILE);
        if (@file_put_contents($path, $pool) === false) {
            Log::warning("{$this->project->username()}: could not put the PHP {$version} pool back in {$path}");
        }
    }

    /**
     * The versions the project's domains use: php-fpm runs one master for each.
     *
     * @return list<string>
     */
    private function servedVersions(): array
    {
        $versions = [];
        foreach ($this->project->userModel()->getDomains() as $domain) {
            $version = $domain->getPhpVersion();
            if ($version !== null && ! in_array($version, $versions, true)) {
                $versions[] = $version;
            }
        }

        return $versions;
    }

    /** @return array{pool: string|false, ini: string|false} */
    private static function filesOf(PhpHosting $project, string $version): array
    {
        return [
            'pool' => @file_get_contents(self::path($project, $version, self::POOL_FILE)),
            'ini' => @file_get_contents(self::path($project, $version, self::INI_FILE)),
        ];
    }

    private static function path(PhpHosting $project, string $version, string $file): string
    {
        return $project->system()->projectDirPath($project->username())."/php/{$version}/{$file}";
    }
}
