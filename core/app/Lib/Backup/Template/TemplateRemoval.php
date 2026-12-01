<?php

namespace App\Lib\Backup\Template;

use App\Exceptions\BackupContainerReadOnlyException;
use App\Exceptions\ProblemException;
use App\Jobs\DeleteTemplate;
use App\Lib\Task\TaskTrigger;
use App\Models\BackupContainer;
use App\Models\Task;
use App\System\Project\Backup\Manifest\BackupManifest;

/**
 * DELETE /backup-containers/{container}/templates/{name}: the template's items, then its manifest, then its folder, as
 * the {@see DeleteTemplate} task. A folder a failed write left without a manifest goes the same way.
 */
class TemplateRemoval
{
    public const string ACTION = 'template_delete';

    public function __construct(private readonly TemplateLibrary $library) {}

    /** @throws ProblemException|BackupContainerReadOnlyException 404 `template_not_found` for a name that holds nothing, 409 `template_busy` or `backup_container_read_only` */
    public function queue(BackupContainer $container, string $name): Task
    {
        $location = $this->existing($container, $name);
        $container->assertWritable("template '{$name}' was not deleted");
        TemplateCreation::assertNoOtherTask($location);

        $task = Task::start(
            jobType: DeleteTemplate::class,
            queue: 'default',
            details: [
                'action' => self::ACTION,
                'trigger' => TaskTrigger::current(),
                'container_id' => $container->id,
                'name' => $name,
            ],
        );
        DeleteTemplate::dispatch($container->id, $name)->attachTask($task);

        return $task;
    }

    /**
     * The manifest goes last: until then the template still reads as one whose items are missing, never as a whole one.
     *
     * @throws ProblemException 404 `template_not_found` for a name that holds nothing
     * @throws BackupContainerReadOnlyException
     */
    public function remove(BackupContainer $container, string $name): void
    {
        $location = $this->existing($container, $name);
        $container->assertWritable("template '{$name}' was not deleted");
        $storage = $this->library->storage($container);
        $files = array_keys($this->library->objects($storage, $location));
        usort($files, static fn (string $a, string $b): int => ($a === BackupManifest::FILE) <=> ($b === BackupManifest::FILE));
        foreach ($files as $file) {
            $storage->delete($location->key($file));
        }
        if ($this->library->objects($storage, $location) !== []) {
            throw new \RuntimeException("The store kept part of template '{$name}'; delete it again.");
        }
        $storage->deletePrefix($location->prefix());
    }

    private function existing(BackupContainer $container, string $name): TemplateLocation
    {
        $location = new TemplateLocation($container, $name);
        if (! TemplateName::isValid($name) || $this->library->objects($this->library->storage($container), $location) === []) {
            $e = ProblemException::one('name', 'template_not_found', "No template named '".mb_substr($name, 0, 80)."' in this store.");
            $e->status = TemplateLibrary::STATUS_NOT_FOUND;

            throw $e;
        }

        return $location;
    }
}
