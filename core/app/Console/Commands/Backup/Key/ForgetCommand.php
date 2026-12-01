<?php

namespace App\Console\Commands\Backup\Key;

use App\Console\Commands\Concerns\ConfirmsChanges;
use App\Lib\Backup\ManifestKey\ManifestKey;
use App\Lib\Backup\ManifestKey\ManifestKeyring;
use Illuminate\Console\Command;

class ForgetCommand extends Command
{
    use ConfirmsChanges;

    protected $signature = 'backup:key:forget
        {fingerprint : The key\'s fingerprint, as backup:key:show lists it}
        {--force : Skip confirmation}';

    protected $description = 'Remove a backup key from this engine; manifests sealed with it are no longer read here';

    public function handle(ManifestKeyring $keys): int
    {
        $fingerprint = (string) $this->argument('fingerprint');
        if ($this->refusedWithoutConfirmation()) {
            return 1;
        }
        if (! $this->option('force') && ! $this->confirm("Remove backup key {$fingerprint}? Backups and templates sealed with it cannot be restored here until it is set again.")) {
            $this->info('Cancelled.');

            return 0;
        }
        if (! ManifestKey::isFingerprint($fingerprint) || ! $keys->forget($fingerprint)) {
            $this->error("This engine holds no backup key {$fingerprint}.");

            return 1;
        }
        $this->info($keys->describe()['fingerprint'] === null
            ? "Backup key {$fingerprint} removed. No key is current: manifests are written with their secret values in plain."
            : "Backup key {$fingerprint} removed.");

        return 0;
    }
}
