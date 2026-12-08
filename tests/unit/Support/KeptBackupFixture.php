<?php

namespace Tests\Support;

use App\Lib\Backup\KeptBackups;
use App\Models\Backup as BackupRecord;
use App\Models\BackupContainer;
use App\Models\BackupItem;
use App\Models\User;
use App\System;
use App\System\Project;
use App\System\Services\Mysql;

/** A completed backup kept from a project deleted with `keep_backups`, written down as the delete writes it. */
trait KeptBackupFixture
{
    /**
     * @param  list<string>  $databases  the databases the backup holds a dump of, beside its files
     * @param  bool  $beforeAccountConfig  taken before backups held the manifest and a container's ~/.panelalpha
     */
    protected function keptBackupOf(User $user, Mysql $mysql, array $databases = [], bool $beforeAccountConfig = false): BackupRecord
    {
        $backup = $this->completedBackupOf($user, $databases, $beforeAccountConfig);
        $kept = KeptBackups::of(new Project(new class($mysql) extends System
        {
            public function __construct(private readonly Mysql $answering) {}

            public function mysql(): Mysql
            {
                return $this->answering;
            }
        }, $user));
        $kept->recordProject();
        $kept->detachDeleting($user);

        return BackupRecord::query()->kept()->with(['container', 'items'])->findOrFail($backup->id);
    }

    /**
     * @param  list<string>  $databases
     */
    protected function completedBackupOf(User $user, array $databases = [], bool $beforeAccountConfig = false): BackupRecord
    {
        $container = BackupContainer::query()->firstOrCreate(
            ['name' => 'disk'],
            ['driver' => 'local', 'location' => '/opt/panelalpha/backups/disk', 'credentials' => null],
        );
        $backup = BackupRecord::prepare($user, $container, 'api');
        $backup->setBackupStatus('completed');
        $backup->save();

        $this->keptBackupItem($backup, 'files', 'files');
        foreach ($databases as $name) {
            $this->keptBackupItem($backup, 'database', $name);
        }
        if (! $beforeAccountConfig) {
            $this->keptBackupItem($backup, 'manifest', 'manifest');
        }

        return $backup->fresh(['container', 'items']) ?? $backup;
    }

    private function keptBackupItem(BackupRecord $backup, string $type, string $name): void
    {
        BackupItem::query()->create([
            'backup_id' => $backup->id,
            'remote_path' => "{$backup->username}/{$backup->id}/{$type}-{$name}.gz",
            'size_bytes' => 10,
            'details' => ['type' => $type, 'name' => $name, 'sha256' => hash('sha256', $name)],
        ]);
    }
}
