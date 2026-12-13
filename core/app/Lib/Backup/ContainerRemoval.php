<?php

namespace App\Lib\Backup;

use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Lib\Project\ProjectRebuild;
use App\Models\Backup;
use App\Models\BackupContainer;
use App\Models\BackupSchedule;

/** What keeps a backup store from being deleted or moved, worded the same over REST and the CLI. */
final class ContainerRemoval
{
    public const IN_USE = 'container_in_use';

    public const HAS_BACKUPS = 'container_has_backups';

    public const IS_DEFAULT = 'container_is_default';

    /** A backup or restore that has not finished yet. */
    private const ACTIVE_STATUSES = ['pending', 'running'];

    /**
     * The projects whose enabled schedule backs up into the store, by name.
     *
     * @return list<string>
     */
    public static function projectsOnSchedule(BackupContainer $container): array
    {
        $names = [];
        $schedules = BackupSchedule::query()
            ->where('container_id', $container->id)
            ->where('enabled', true)
            ->with('user')
            ->get();
        foreach ($schedules as $schedule) {
            $name = $schedule->user?->username;
            if ($name !== null) {
                $names[$name] = true;
            }
        }

        $names = array_keys($names);
        sort($names);

        return $names;
    }

    /** @param  list<string>  $projects */
    public static function scheduleRefusal(array $projects): string
    {
        return "Cannot delete backup container while a project's automatic backup schedule uses it: "
            .self::namedProjects($projects).'. Disable or delete those schedules first.';
    }

    /**
     * Why the store's driver or location cannot change: its backups stay where they are and are no longer found.
     *
     * @param  array{driver?: mixed, location?: mixed}  $changes
     */
    public static function relocationRefusal(BackupContainer $container, array $changes): ?string
    {
        if (! self::relocates($container, $changes)) {
            return null;
        }
        $count = $container->backups()->count();
        if ($count === 0) {
            return null;
        }
        $backups = $count === 1 ? '1 backup' : "{$count} backups";

        return "Cannot change the driver or location of a backup container while it holds {$backups}: they would stay "
            .'where they are and no longer be found. Delete them first, or create another container.';
    }

    /** @param  array{driver?: mixed, location?: mixed}  $changes */
    private static function relocates(BackupContainer $container, array $changes): bool
    {
        $driver = $changes['driver'] ?? null;
        $location = $changes['location'] ?? null;

        return (is_string($driver) && $driver !== $container->driver)
            || (is_string($location) && rtrim($location, '/') !== rtrim($container->location, '/'));
    }

    public static function backupsRefusal(int $count, string $deleteFlag): string
    {
        $backups = $count === 1 ? '1 backup' : "{$count} backups";

        return "Cannot delete backup container while it holds {$backups}. Pass {$deleteFlag} to remove them with the container.";
    }

    /** A read-only store's backups are never deleted, so it goes only once it holds none. */
    public static function assertBackupsDeletable(BackupContainer $container, int $count): void
    {
        if ($count === 0) {
            return;
        }
        $backups = $count === 1 ? 'the 1 backup' : "the {$count} backups";
        $container->assertWritable("it was not deleted, as {$backups} it holds cannot be deleted with it");
    }

    /**
     * The backups of the store a backup or restore is writing or reading now, as `<project> (backup <id>)`. Deleting
     * the store would delete the record under the run, which then fails on a backup that no longer exists. A status
     * left pending or running by a run that died holds nothing: its project has no backup task and no deploy lock.
     *
     * @return list<string>
     */
    public static function backupsInUse(BackupContainer $container): array
    {
        $names = [];
        foreach (Backup::query()->where('container_id', $container->id)->get() as $backup) {
            $active = in_array($backup->backupStatus(), self::ACTIVE_STATUSES, true)
                || in_array($backup->restoreStatus(), self::ACTIVE_STATUSES, true);
            if (! $active) {
                continue;
            }
            if (ProjectRebuild::pendingBackupTask($backup->username) === null && ! DeployLogger::isLockedFor($backup->username)) {
                continue;
            }
            $names[] = "{$backup->username} (backup {$backup->id})";
        }

        return $names;
    }

    /** @param  list<string>  $backups */
    public static function inUseRefusal(array $backups): string
    {
        return 'Cannot delete backup container while a backup or restore is using it: '.self::namedProjects($backups)
            .'. Try again when it has finished.';
    }

    /** @param  list<string>  $projects */
    private static function namedProjects(array $projects): string
    {
        $shown = array_slice($projects, 0, 3);
        $left = count($projects) - count($shown);
        if ($left > 0) {
            return implode(', ', $shown)." and {$left} more";
        }

        return implode(', ', $shown);
    }
}
