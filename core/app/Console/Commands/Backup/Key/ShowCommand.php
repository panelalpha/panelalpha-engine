<?php

namespace App\Console\Commands\Backup\Key;

use App\Lib\Backup\ManifestKey\ManifestKeyring;
use Illuminate\Console\Command;

class ShowCommand extends Command
{
    protected $signature = 'backup:key:show
        {--json : Print the fingerprints as JSON}';

    protected $description = 'Show which backup key seals the secret values of manifests, by fingerprint';

    public function handle(ManifestKeyring $keys): int
    {
        $held = $keys->describe();
        if ($this->option('json')) {
            $this->line((string) json_encode($held, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return 0;
        }
        if ($held['unreadable']) {
            $this->error('A backup key is stored, but it cannot be read: the APP_KEY changed since it was set. Set the key again.');

            return 1;
        }
        $this->line('Current key:  '.($held['fingerprint'] === null ? 'none (manifests are written with their secret values in plain)' : $held['fingerprint'].'  set '.$held['set_at']));
        foreach ($held['earlier'] as $earlier) {
            $this->line('Earlier key:  '.$earlier['fingerprint'].'  set '.$earlier['set_at'].'  (kept for reading)');
        }

        return 0;
    }
}
