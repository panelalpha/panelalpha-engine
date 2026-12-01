<?php

namespace App\Console\Commands\Backup\Key;

use App\Http\Requests\BackupKeySetRequest;
use App\Lib\Backup\ManifestKey\ManifestKey;
use App\Lib\Backup\ManifestKey\ManifestKeyring;
use App\Lib\Backup\ManifestKey\TooManyManifestKeys;
use App\Lib\Vault\RequestVault;
use Illuminate\Console\Command;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/** The backup key is asked for, read from standard input or read from the vault, never taken as an argument. */
class SetCommand extends Command
{
    protected $signature = 'backup:key:set
        {--key-stdin : Read the key from standard input}
        {--vault= : Read the key from a global vault entry of type encryption_key, named as vault:<key>}
        {--reading-only : Hold the key for reading only: the current key and what manifests are sealed with do not change}';

    protected $description = 'Set the backup key: 32 random bytes in base64, which seal the secret values of every manifest written from now on';

    public function handle(ManifestKeyring $keys): int
    {
        try {
            $key = ManifestKey::fromBase64($this->entered());
            $this->option('reading-only') ? $keys->keep($key) : $keys->set($key);
        } catch (InvalidArgumentException|TooManyManifestKeys $e) {
            $this->error($e->getMessage());

            return 1;
        } catch (ValidationException $e) {
            array_map($this->error(...), Arr::flatten($e->errors()));

            return 1;
        }
        $this->info($this->held($key, $keys).' Keep the key itself: this engine never shows it again.');

        return 0;
    }

    private function held(ManifestKey $key, ManifestKeyring $keys): string
    {
        $fingerprint = $key->fingerprint();

        return $keys->describe()['fingerprint'] === $fingerprint
            ? "Backup key {$fingerprint} is the current key."
            : "Backup key {$fingerprint} is held for reading; the current key did not change.";
    }

    private function entered(): string
    {
        $reference = $this->option('vault');
        if (is_string($reference) && $reference !== '') {
            return $this->fromVault($reference);
        }

        return trim((string) ($this->option('key-stdin') ? $this->fromStdin() : $this->secret('Backup key (32 random bytes, base64)')));
    }

    /** @throws ValidationException when the reference cannot be used */
    private function fromVault(string $reference): string
    {
        if (! RequestVault::isReference($reference)) {
            throw ValidationException::withMessages(['vault' => '--vault takes a vault:<key> reference, as the vault returned it.']);
        }

        return BackupKeySetRequest::fromVault($reference);
    }

    protected function fromStdin(): string
    {
        return (string) stream_get_contents(STDIN);
    }
}
