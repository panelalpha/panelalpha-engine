<?php

namespace App\Console\Commands\Backup\Container;

use App\Exceptions\BackupContainerReadOnlyException;
use App\Http\Requests\Concerns\NormalizesBackupContainerCredentials;
use App\Lib\Backup\ContainerRemoval;
use App\Models\BackupContainer;
use Illuminate\Validation\ValidationException;

class UpdateCommand extends BackupContainerCommand
{
    use NormalizesBackupContainerCredentials;

    protected $signature = 'backup:container:update {container : Container ID or name}'.self::OPTIONS.'
        {--writable : Turn read-only off}
        {--default : Make this container the default one}';

    protected $description = 'Update a backup container';

    public function handle(): int
    {
        $containerArg = $this->argument('container');
        if (! is_string($containerArg)) {
            $this->error('Invalid container identifier.');

            return 1;
        }

        $container = BackupContainer::findByIdOrName($containerArg);
        if ($container === null) {
            $this->error("Backup container '{$containerArg}' not found.");

            return 1;
        }

        $updates = $this->requestedUpdates($container);
        if ($updates === null) {
            return 1;
        }

        $makeDefault = (bool) $this->option('default');

        $refusal = $this->refusal($container, $updates, $makeDefault);
        if ($refusal !== null) {
            $this->error($refusal);

            return 1;
        }

        if ($this->refusedWithoutConfirmation()) {
            return 1;
        }

        $this->showChanges($container, $updates, $makeDefault);

        if (! $this->option('force') && ! $this->confirm('Apply these changes?')) {
            $this->info('Cancelled.');

            return 0;
        }

        $container->update($updates);
        if ($makeDefault) {
            $container->makeDefault();
        }
        $this->info('Backup container updated successfully.');

        return 0;
    }

    /**
     * The fields the options change, or null once a refusal has been printed.
     *
     * @return ?array<string, mixed>
     */
    private function requestedUpdates(BackupContainer $container): ?array
    {
        $updates = [];

        $name = $this->stringOption('name');
        if ($name !== null) {
            if (BackupContainer::query()->where('name', $name)->where('id', '!=', $container->id)->exists()) {
                $this->error("A backup container named '{$name}' already exists.");

                return null;
            }
            $updates['name'] = $name;
        }

        $driver = $this->stringOption('driver');
        if ($driver !== null) {
            if (! in_array($driver, self::DRIVERS, true)) {
                $this->error('Driver must be one of: local, s3, ftp, ftps, sftp.');

                return null;
            }
            $updates['driver'] = $driver;
        }

        $location = $this->stringOption('location');
        if ($location !== null) {
            $updates['location'] = $location;
        }

        if ($this->option('read-only') && $this->option('writable')) {
            $this->error('Pass --read-only or --writable, not both.');

            return null;
        }
        if ($this->option('read-only') || $this->option('writable')) {
            $updates['read_only'] = (bool) $this->option('read-only');
        }

        $effectiveDriver = $updates['driver'] ?? $container->driver;
        if ($effectiveDriver === 'local') {
            try {
                $this->assertLocalLocationIsSafe($updates['location'] ?? $container->location);
            } catch (ValidationException $e) {
                $this->error(collect($e->errors())->flatten()->first() ?? $e->getMessage());

                return null;
            }
        }

        if ($this->credentialFlagsProvided($effectiveDriver)) {
            try {
                $merged = array_merge($container->credentials ?? [], $this->buildCredentials($effectiveDriver) ?? []);
                $updates['credentials'] = $merged === [] ? null : $merged;
            } catch (\InvalidArgumentException $e) {
                $this->error($e->getMessage());

                return null;
            }
        } elseif (($updates['driver'] ?? null) === 'local') {
            $updates['credentials'] = null;
        }

        return $updates;
    }

    /**
     * Why the container would be left unusable, or null.
     *
     * @param  array<string, mixed>  $updates
     */
    private function refusal(BackupContainer $container, array $updates, bool $makeDefault): ?string
    {
        if ($updates === [] && ! $makeDefault) {
            return 'No updates provided.';
        }

        $relocation = ContainerRemoval::relocationRefusal($container, $updates);
        if ($relocation !== null) {
            return $relocation;
        }

        $readOnlyDefault = $this->readOnlyDefaultRefusal($container, $updates, $makeDefault);
        if ($readOnlyDefault !== null) {
            return $readOnlyDefault;
        }

        $resultingDriver = $updates['driver'] ?? $container->driver;
        $resultingCredentials = array_key_exists('credentials', $updates)
            ? $updates['credentials']
            : $container->credentials;

        if ($resultingDriver !== 'local' && ($resultingCredentials === null || $resultingCredentials === [])) {
            return 'Credentials are required for non-local backup storage.';
        }

        try {
            $this->assertCredentialsComplete($resultingDriver, $resultingCredentials);
        } catch (\InvalidArgumentException $e) {
            return $e->getMessage();
        }

        return null;
    }

    /** @param  array<string, mixed>  $updates */
    private function readOnlyDefaultRefusal(BackupContainer $container, array $updates, bool $makeDefault): ?string
    {
        if (! ($updates['read_only'] ?? $container->read_only)) {
            return null;
        }
        if ($makeDefault) {
            return BackupContainerReadOnlyException::of($container, 'it cannot be the default container')->getMessage();
        }
        if ($container->is_default) {
            return "Backup container '{$container->name}' is the default one, which the host backs up into. Make another container the default first.";
        }

        return null;
    }

    /** @param array<string, mixed> $updates */
    private function showChanges(BackupContainer $container, array $updates, bool $makeDefault): void
    {
        $this->info('Current values:');
        $this->line("  Name: {$container->name}");
        $this->line("  Driver: {$container->driver}");
        $this->line("  Location: {$container->location}");
        $this->line('  Has credentials: '.($container->credentials !== null ? 'yes' : 'no'));
        $this->line('  Default: '.($container->is_default ? 'yes' : 'no'));
        $this->line('  Read-only: '.($container->read_only ? 'yes' : 'no'));

        $this->info('New values:');
        foreach ($updates as $key => $value) {
            if ($key === 'read_only') {
                $this->line('  Read-only: '.($value ? 'yes' : 'no'));

                continue;
            }
            if ($key === 'credentials') {
                $this->line('  Credentials: '.($value === null ? 'none' : 'updated'));

                continue;
            }
            $this->line('  '.ucfirst($key).": {$value}");
        }
        if ($makeDefault) {
            $this->line('  Default: yes');
        }
    }

    private function credentialFlagsProvided(string $driver): bool
    {
        if ($driver === 's3') {
            return $this->stringOption('s3-access-key-id') !== null
                || $this->stringOption('s3-secret-access-key') !== null
                || $this->stringOption('s3-region') !== null
                || $this->stringOption('s3-endpoint') !== null
                || $this->option('s3-use-path-style')
                || $this->stringOption('s3-prefix') !== null;
        }

        if (in_array($driver, ['ftp', 'ftps'], true)) {
            return $this->stringOption('ftp-host') !== null
                || $this->stringOption('ftp-port') !== null
                || $this->stringOption('ftp-username') !== null
                || $this->stringOption('ftp-password') !== null;
        }

        if ($driver === 'sftp') {
            return $this->stringOption('sftp-host') !== null
                || $this->stringOption('sftp-port') !== null
                || $this->stringOption('sftp-username') !== null
                || $this->stringOption('sftp-password') !== null
                || $this->stringOption('sftp-private-key') !== null
                || $this->stringOption('sftp-passphrase') !== null;
        }

        return false;
    }
}
