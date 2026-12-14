<?php

namespace App\Console\Commands\System;

use App\System;
use App\System\Privileged;
use Illuminate\Console\Command;

/**
 * Clear the Docker Hub proxy's cache: wipe its store, then restart it.
 *
 * The proxy expires layer blobs itself (`proxy.ttl` with `storage.delete.enabled`), but `OnManifestExpire`
 * never runs the vacuum, so manifest blobs and tag links (~28KB per digest) stay on disk. The store is a named
 * volume: the wipe removes the storage tree and scheduler-state.json, and the restart drops the scheduler's
 * in-memory entries.
 *
 * Not scheduled: the restart takes the proxy away for a few seconds and a wipe breaks a pull in flight. Run it
 * by hand on a quiet host. `registry garbage-collect` is no substitute: it leaves the tag links and
 * scheduler-state.json, and on a proxy store it marks nothing, so every blob is eligible, one being written for
 * a pull included; upstream runs it only on a read-only or stopped registry.
 */
class TrimRegistryProxy extends Command
{
    /** Also named in AccountTemplate's daemon.json and docker-compose.yml. */
    private const CONTAINER = 'panelalpha-registry-proxy';

    protected $signature = 'system:registry-proxy:trim
        {--dry-run : Report what would be cleared and exit}';

    protected $description = "Clear the Docker Hub proxy's cache store";

    public function handle(): int
    {
        $system = new System;

        if (! $this->isRunning($system)) {
            $this->info('registry-proxy is not running, nothing to clear.');

            return 0;
        }

        if ($this->option('dry-run')) {
            $this->info('Would wipe '.self::CONTAINER."'s store and restart it.");

            return 0;
        }

        $system->exec(self::wipeArgv(), [], 120);
        $system->exec(self::clearArgv(), [], 120);
        $this->info('Wiped and restarted '.self::CONTAINER.'; cache store is empty.');

        return 0;
    }

    /**
     * A missing container is the normal state on an engine without the
     * profile, so it is not an error.
     */
    private function isRunning(System $system): bool
    {
        try {
            $out = $system->exec(
                Privileged::docker()->isRunning(self::CONTAINER),
                [],
                30
            );
        } catch (\Throwable $e) {
            return false;
        }

        return trim($out) === 'true';
    }

    /**
     * The volume outlives a restart, so the store is removed first. Plain argv:
     * rm runs without a shell, and the mountpoint itself is left in place.
     */
    public static function wipeArgv(): array
    {
        return Privileged::docker()->wipeRegistryStorage(self::CONTAINER);
    }

    /** Plain argv: nothing here is handed to a shell on either side. */
    public static function clearArgv(): array
    {
        return Privileged::docker()->restart(self::CONTAINER);
    }
}
