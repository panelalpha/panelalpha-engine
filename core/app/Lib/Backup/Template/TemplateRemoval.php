<?php

namespace App\Lib\Backup\Template;

use App\Exceptions\BackupContainerReadOnlyException;
use App\Exceptions\ProblemException;
use App\Jobs\DeleteTemplate;
use App\Jobs\FillFromStored;
use App\Jobs\RestoreStoredInto;
use App\Lib\Project\Create\CreateShape;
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

    /** @throws ProblemException|BackupContainerReadOnlyException 404 `template_not_found` for a name that holds nothing, 409 `template_busy`, `template_in_use` or `backup_container_read_only` */
    public function queue(BackupContainer $container, string $name): Task
    {
        $location = $this->existing($container, $name);
        $container->assertWritable("template '{$name}' was not deleted");
        TemplateCreation::assertNoOtherTask($location);
        self::assertNotRestored($location);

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
     * @throws ProblemException 404 `template_not_found` for a name that holds nothing, 409 `template_in_use`
     * @throws BackupContainerReadOnlyException
     */
    public function remove(BackupContainer $container, string $name): void
    {
        $location = $this->existing($container, $name);
        $container->assertWritable("template '{$name}' was not deleted");
        self::assertNotRestored($location);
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

    /**
     * A project made or filled from a template whose delete is queued would find its items gone as its task ran.
     *
     * @throws ProblemException 409 `template_busy` on $field
     */
    public static function assertNotDeleting(TemplateLocation $location, string $field): void
    {
        $task = Task::query()
            ->where('job_type', DeleteTemplate::class)
            ->where('details->container_id', $location->container->id)
            ->where('details->name', $location->name)
            ->whereNotIn('status', Task::TERMINAL_STATUSES)
            ->orderBy('id')
            ->first();
        if ($task !== null) {
            throw ProblemException::conflict($field, 'template_busy',
                "Task {$task->id} is deleting template '{$location->name}' in this store.");
        }
    }

    /**
     * A project being made or filled from the template reads its items as the task runs: deleting them under it leaves
     * the project half-restored.
     *
     * @throws ProblemException 409 `template_in_use`
     */
    private static function assertNotRestored(TemplateLocation $location): void
    {
        $task = Task::query()
            ->whereIn('job_type', [RestoreStoredInto::class, FillFromStored::class])
            ->where('details->source_type', CreateShape::SOURCE_TEMPLATE)
            ->where('details->container_id', $location->container->id)
            ->where('details->name', $location->name)
            ->whereNotIn('status', Task::TERMINAL_STATUSES)
            ->orderBy('id')
            ->first();
        if ($task !== null) {
            throw ProblemException::conflict('name', 'template_in_use',
                "Task {$task->id} is restoring template '{$location->name}' into project '{$task->username}'; delete it once that task ends.");
        }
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
