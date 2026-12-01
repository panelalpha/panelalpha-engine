<?php

namespace App\Lib\Backup\Stored;

use App\Lib\Backup\Template\TemplateLocation;
use App\Lib\Backup\Template\TemplateName;
use App\Lib\Task\CodedFailure;
use App\Models\BackupContainer;
use RuntimeException;

/** The `source` a location gave ({@see StoredLocation::source()}), read back into that location by the task that restores it. */
final class RecordedSource
{
    /**
     * @param  array<string, mixed>  $source
     *
     * @throws RuntimeException for a store that is gone, or a source that names nothing a store holds
     */
    public static function location(array $source): StoredLocation
    {
        $container = BackupContainer::query()->find((int) ($source['container'] ?? 0))
            ?? throw new CodedFailure('container_not_found', 'The backup store this was to be restored from no longer exists.');
        $location = ($source['type'] ?? null) === ProjectBackupLocation::KIND
            ? ProjectBackupLocation::named($container, (string) ($source['project'] ?? ''), (string) ($source['backup'] ?? ''))
            : self::template($container, (string) ($source['name'] ?? ''));

        return $location ?? throw new RuntimeException('The task names nothing a backup store holds.');
    }

    private static function template(BackupContainer $container, string $name): ?TemplateLocation
    {
        return TemplateName::isValid($name) ? new TemplateLocation($container, $name) : null;
    }
}
