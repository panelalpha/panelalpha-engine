<?php

namespace App\Console\Commands\Backup\Container;

use App\Lib\Backup\StorageProbe;
use App\Models\BackupContainer;
use Illuminate\Console\Command;
use RuntimeException;

class TestCommand extends Command
{
    protected $signature = 'backup:container:test {container : Container ID or name}';

    protected $description = 'Test backup container connectivity; a read-only container is listed, never written to';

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

        try {
            StorageProbe::check($container);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return 1;
        }

        $this->info('Backup storage connection test succeeded.');

        return 0;
    }
}
