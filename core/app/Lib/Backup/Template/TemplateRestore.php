<?php

namespace App\Lib\Backup\Template;

use App\Exceptions\ProblemException;
use App\Jobs\FillFromStored;
use App\Jobs\RestoreStoredInto;
use App\Lib\Backup\Stored\StoredBackup;
use App\Lib\Backup\Stored\StoredBackups;
use App\Lib\Backup\Stored\StoredLocation;
use App\Lib\Backup\Stored\StoredRecord;
use App\Lib\Project\Create\CreateFields;
use App\Lib\Project\Create\CreateShape;
use App\Lib\Project\NewProjectInput;
use App\Lib\Project\ProjectRebuild;
use App\Lib\Project\ProjectRestore;
use App\Lib\Project\Restore\TemplateSource;
use App\Lib\Task\CodedFailure;
use App\Lib\Task\TaskTrigger;
use App\Models\BackupContainer;
use App\Models\Task;
use App\Models\User;
use App\System;
use App\System\Project\Backup\RestoredDatabases;
use App\System\Project\EmptyTarget;
use App\System\Projects;

/**
 * A project made from a backup in a store, a template or a project's backup ({@see StoredBackup}): a new one (POST
 * /projects with a `template` or `backup` source), or an empty one filled (PUT /projects/{username}/source). The backup is
 * read when the call is made and again when its task runs, and a task whose backup changed in between fails rather
 * than restoring another one.
 */
class TemplateRestore
{
    public const string ACTION_CREATE = 'create_from_template';

    public const string ACTION_FILL = 'fill_from_template';

    public function __construct(
        private readonly System $system,
        private readonly TemplateLibrary $library,
        private readonly StoredBackups $stored,
        private readonly ProjectRestore $restore,
        private readonly ProjectRebuild $rebuild,
        private readonly EmptyTarget $emptyTarget,
        private readonly TemplateFill $fill,
    ) {}

    /**
     * The template a `template` source names, with the administrator it takes.
     *
     * @param  array<string, mixed>|null  $wordpress
     * @return array{StoredBackup, ?WordPressAdmin}
     *
     * @throws ProblemException 422 naming `source.container`, `source.name` or `source.wordpress`, 409 `backup_key_mismatch` or `template_busy`
     */
    public function resolve(?string $container, ?string $name, ?array $wordpress): array
    {
        $store = BackupContainer::findByIdOrName((string) $container)
            ?? throw ProblemException::one('source.container', 'container_not_found', 'Backup container not found');
        try {
            $template = $this->library->find($store, (string) $name, 'source.name');
        } catch (ProblemException $e) {
            throw self::asRefusal($e);
        }
        $template->assertReadable('source.name');
        TemplateRemoval::assertNotDeleting(new TemplateLocation($store, (string) $name), 'source.name');

        return [$template, self::admin($template, $wordpress)];
    }

    /** The new project, created before the task so the caller can poll it, of the backup's kind. */
    public function queueProject(StoredBackup $template, ?WordPressAdmin $admin, NewProjectInput $input): Task
    {
        $source = TemplateSource::of($template, $admin);
        $target = CreateFields::answering(
            fn (): User => $this->restore->createTarget($source, StoredRecord::record($template), $input),
            static fn (string $field): string => $field === 'backup' ? self::sourceField($template) : CreateFields::typed($field),
        );
        $this->recordSource($target, $template);

        return $this->start(RestoreStoredInto::class, 'create', $target, $template, $admin);
    }

    /** @throws ProblemException 422 `source_kind_mismatch`, 409 `project_not_empty`, `project_not_eligible` or `database_exists` */
    public function queueFill(User $target, StoredBackup $template, ?WordPressAdmin $admin): Task
    {
        return $this->acceptFill(
            $target,
            $template,
            TemplateSource::of($template, $admin, keepsAside: true),
            fn (): Task => $this->start(FillFromStored::class, 'fill', $target, $template, $admin),
        );
    }

    /**
     * The same fill for a caller that waits for it, like the CLI, put back to empty when it fails.
     *
     * @return array<string, mixed> what a finished fill task carries
     *
     * @throws ProblemException as {@see queueFill()}
     */
    public function fillNow(User $target, StoredBackup $template, ?WordPressAdmin $admin): array
    {
        $source = TemplateSource::of($template, $admin, keepsAside: true);
        $this->acceptFill($target, $template, $source, static fn (): null => null);
        $this->fill->fill($source, StoredRecord::record($template), $target);

        return self::outcome($source);
    }

    /**
     * The new project's task: its project restored from the backup at $location.
     *
     * @return array<string, mixed> what the finished task carries
     */
    public function restoreProject(StoredLocation $location, string $sha256, User $target, ?WordPressAdmin $admin): array
    {
        try {
            $template = $this->current($location, $sha256);
        } catch (\Throwable $e) {
            $this->restore->markFailed($target, $e->getMessage());

            throw $e;
        }
        $source = TemplateSource::of($template, $admin);
        $this->restore->restoreFrom($source, StoredRecord::record($template), $target);

        return self::outcome($source);
    }

    /**
     * The fill's task: an empty project filled from the backup at $location, put back to empty when it fails.
     *
     * @return array<string, mixed> what the finished task carries
     */
    public function fillProject(StoredLocation $location, string $sha256, User $target, ?WordPressAdmin $admin): array
    {
        try {
            $template = $this->current($location, $sha256);
            $this->emptyTarget->assert($target, self::recorded($template));
        } catch (\Throwable $e) {
            $target->setDetails(['source' => null]);
            $target->save();

            throw $e;
        }
        $source = TemplateSource::of($template, $admin, keepsAside: true);
        $this->fill->fill($source, StoredRecord::record($template), $target);

        return self::outcome($source);
    }

    /**
     * The checks a fill passes while no deploy runs; the template is recorded as the project's source before $accepted.
     *
     * @template T
     *
     * @param  callable(): T  $accepted
     * @return T
     */
    private function acceptFill(User $target, StoredBackup $template, TemplateSource $source, callable $accepted): mixed
    {
        self::assertSameKind($template, $target);

        return $this->rebuild->whileIdle($target, function () use ($target, $template, $source, $accepted): mixed {
            $this->emptyTarget->assert($target);
            CreateFields::answering(
                fn () => $this->databases()->assertCanCarry($source, StoredRecord::record($template), $target->getMysqlPrefix()),
                static fn (string $field): string => in_array($field, ['backup', 'new_username'], true) ? self::sourceField($template) : $field,
            );
            $this->recordSource($target, $template);

            return $accepted();
        });
    }

    /** @return array<string, int|string> the `source` a project made from it records */
    public static function recorded(StoredBackup $template): array
    {
        return $template->location->source();
    }

    /** @return array<string, mixed> */
    private static function outcome(TemplateSource $source): array
    {
        if ($source->adminLogin() === null && $source->adminError() === null) {
            return [];
        }

        return ['wordpress' => array_filter(
            ['admin_login' => $source->adminLogin(), 'admin_error' => $source->adminError()],
            static fn (?string $value): bool => $value !== null,
        )];
    }

    /** The backup as the call saw it: one deleted, written again under its name or left without an item since then is refused. */
    private function current(StoredLocation $location, string $sha256): StoredBackup
    {
        $template = $this->stored->find($location, $location->field());
        if (! hash_equals($sha256, $template->manifest->sha256())) {
            throw new CodedFailure($location->source()['type'].'_changed', $template->name().' changed since this task was queued; it was not restored.');
        }
        $unreadable = $template->keyFailure();
        if ($unreadable !== null) {
            throw $unreadable;
        }
        if ($template->location->keepsIdentity() && $template->refusal() !== null) {
            throw new CodedFailure($template->refusal()['code'], $template->refusal()['message']);
        }

        return $template;
    }

    /**
     * @param  class-string<RestoreStoredInto|FillFromStored>  $job
     * @param  'create'|'fill'  $verb
     */
    private function start(string $job, string $verb, User $target, StoredBackup $template, ?WordPressAdmin $admin): Task
    {
        $source = $template->location->source();
        $task = Task::start(
            jobType: $job,
            queue: 'default',
            username: $target->username,
            details: [
                'action' => "{$verb}_from_{$source['type']}",
                'trigger' => TaskTrigger::current(),
                'source_type' => $source['type'],
                'container_id' => $template->location->container->id,
                ...$template->location->identity(),
                'target' => $target->username,
                'domain' => $target->domain,
            ],
        );
        $job::dispatch($source, $template->manifest->sha256(), $target->username, $admin?->sealed())->attachTask($task);

        return $task;
    }

    private function recordSource(User $target, StoredBackup $template): void
    {
        $target->setDetails(['source' => self::recorded($template)]);
        $target->save();
    }

    /**
     * @param  array<string, mixed>|null  $wordpress
     *
     * @throws ProblemException 422 on `source.wordpress`
     */
    private static function admin(StoredBackup $template, ?array $wordpress): ?WordPressAdmin
    {
        if (! $template->manifest->isWordPress()) {
            if ($wordpress !== null) {
                throw ProblemException::one('source.wordpress', 'field_not_allowed', $template->name().' holds no WordPress, so source.wordpress is not sent.');
            }

            return null;
        }
        if ($wordpress === null) {
            throw ProblemException::one('source.wordpress', 'source_wordpress_required',
                $template->name().' is a WordPress: source.wordpress {"admin_user", "admin_email", "admin_password"} is required.');
        }

        return WordPressAdmin::of($wordpress);
    }

    private static function assertSameKind(StoredBackup $template, User $target): void
    {
        if ($template->manifest->runsInContainers() === Projects::isDind($target)) {
            return;
        }
        $kind = Projects::isDind($target) ? CreateShape::RUNTIME_CONTAINER : CreateShape::RUNTIME_PHP_HOSTING;

        throw ProblemException::one(self::sourceField($template), 'source_kind_mismatch',
            "{$template->name()} is a {$template->manifest->runtime()} project and '{$target->username}' is a {$kind} one; "
            .'a project is filled only from one of its own kind.');
    }

    /** A store's 404 as the 422 a create or a fill answers for a source it cannot take. */
    public static function asRefusal(ProblemException $e): ProblemException
    {
        if ($e->status !== TemplateLibrary::STATUS_NOT_FOUND) {
            return $e;
        }
        $refusal = ProblemException::of($e->problems);
        $refusal->status = 422;

        return $refusal;
    }

    /** The field of a create or a fill that names $template. */
    public static function sourceField(StoredBackup $template): string
    {
        return 'source.'.$template->location->field();
    }

    private function databases(): RestoredDatabases
    {
        return new RestoredDatabases($this->system->mysql());
    }
}
