<?php

namespace Tests\Integration\System\Project\Backup\Manifest;

use App\Models\Backup as BackupRecord;
use App\Models\BackupContainer;
use App\Models\User;
use App\System;
use App\System\Project;

/** A project on an engine whose commands do nothing, and a backup of it, for the manifest's tests. */
trait ManifestFixtures
{
    private function project(User $user): Project
    {
        return new Project(new class () extends System {
            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                return '';
            }
        }, $user);
    }

    private function backupOf(User $user): BackupRecord
    {
        $container = new BackupContainer();
        $container->name = 'manifest-' . uniqid('', true);
        $container->driver = 'local';
        $container->location = '/tmp/backups';
        $container->save();

        return BackupRecord::prepare($user, $container, 'artisan');
    }
}
