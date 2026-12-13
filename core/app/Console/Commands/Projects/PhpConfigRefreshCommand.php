<?php

namespace App\Console\Commands\Projects;

use App\Console\Commands\Concerns\ProjectOptions;
use App\Console\Commands\ProjectFleetCommand;
use App\Models\User;
use App\System;
use App\System\Project\PhpHosting;
use App\System\Project\PhpHosting\LiteSpeedStack;
use App\System\Project\PhpHosting\PhpErrorLogConfig;
use App\System\Project\PhpHosting\PhpHandlerNotRunning;
use Illuminate\Support\Facades\Log;

/**
 * Adds the PHP directives older accounts lack: errors go to a project file, PHP 8.4 logs no JIT warning at
 * start, and a document root's user INI is not cached for five minutes. A project that has them is left as it
 * is. Each PHP version whose files changed reloads its handler (php-fpm in place, lsphp by restart). A failure
 * is a warning, since the update runs this over every account.
 */
class PhpConfigRefreshCommand extends ProjectFleetCommand
{
    protected $signature = 'projects:php-config:refresh'.ProjectOptions::SIGNATURE;

    protected $description = 'Add the PHP directives existing hosting projects lack, and reload the PHP handlers whose configuration changed';

    private string $outcome = '';

    protected function progress(User $user): string
    {
        return "Refreshing the PHP config of '{$user->username}'...";
    }

    protected function applyTo(User $user): void
    {
        $runtime = $user->project(app(System::class))->runtime();
        if (! $runtime instanceof PhpHosting) {
            $this->outcome = '  Not a PHP hosting project; nothing to refresh.';

            return;
        }

        $changed = (new PhpErrorLogConfig)->apply($runtime);
        $versions = $this->versionsToRestart($user, $runtime, $changed);
        if ($versions === []) {
            $this->outcome = $changed['ini'] === [] && $changed['pool'] === []
                ? '  PHP directives already current.'
                : '  PHP directives written. No running PHP handler reads them.';

            return;
        }

        $restarted = [];
        foreach ($versions as $version) {
            if ($this->restart($user, $runtime, $version)) {
                $restarted[] = $version;
            }
        }
        $this->outcome = $restarted === []
            ? '  PHP directives written.'
            : '  PHP directives written; reloaded PHP '.implode(', ', $restarted).'.';
    }

    protected function finished(User $user): string
    {
        return $this->outcome;
    }

    /**
     * The versions the project's domains run, as its handlers are started per domain version; lsphp reads no FPM pool.
     *
     * @param  array{ini: list<string>, pool: list<string>}  $changed
     * @return list<string>
     */
    private function versionsToRestart(User $user, PhpHosting $runtime, array $changed): array
    {
        $stale = $changed['ini'];
        if ($changed['pool'] !== [] && ! $runtime->stackVariant() instanceof LiteSpeedStack) {
            $stale = [...$stale, ...$changed['pool']];
        }
        if ($stale === []) {
            return [];
        }

        $served = [];
        foreach ($user->getDomains() as $domain) {
            $version = $domain->getPhpVersion();
            if ($version !== null && in_array($version, $stale, true) && ! in_array($version, $served, true)) {
                $served[] = $version;
            }
        }

        return $served;
    }

    private function restart(User $user, PhpHosting $runtime, string $version): bool
    {
        try {
            $runtime->phpRuntime()->reloadPhpConfig($version);

            return true;
        } catch (PhpHandlerNotRunning) {
            return false;
        } catch (\Throwable $e) {
            $message = "Could not reload PHP {$version} of '{$user->username}', which keeps its old PHP configuration until it restarts: {$e->getMessage()}";
            $this->warn('  '.$message);
            Log::warning($message);

            return false;
        }
    }
}
