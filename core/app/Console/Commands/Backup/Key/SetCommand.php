<?php

namespace App\Console\Commands\Backup\Key;

use App\Lib\Backup\ManifestKey\ManifestKey;
use App\Lib\Backup\ManifestKey\ManifestKeyring;
use App\Lib\Backup\ManifestKey\TooManyManifestKeys;
use Illuminate\Console\Command;
use InvalidArgumentException;

/** The backup key is asked for or read from standard input, never taken as an argument. */
class SetCommand extends Command
{
    protected $signature = 'backup:key:set
        {--key-stdin : Read the key from standard input}';

    protected $description = 'Set the backup key: 32 random bytes in base64, which seal the secret values of every manifest written from now on';

    public function handle(ManifestKeyring $keys): int
    {
        try {
            $key = ManifestKey::fromBase64($this->entered());
            $keys->set($key);
        } catch (InvalidArgumentException|TooManyManifestKeys $e) {
            $this->error($e->getMessage());

            return 1;
        }
        $this->info('Backup key '.$key->fingerprint().' is the current key. Keep the key itself: this engine never shows it again.');

        return 0;
    }

    private function entered(): string
    {
        return trim((string) ($this->option('key-stdin') ? $this->fromStdin() : $this->secret('Backup key (32 random bytes, base64)')));
    }

    protected function fromStdin(): string
    {
        return (string) stream_get_contents(STDIN);
    }
}
