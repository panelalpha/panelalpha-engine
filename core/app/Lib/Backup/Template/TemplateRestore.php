<?php

namespace App\Lib\Backup\Template;

use App\Exceptions\ProblemException;
use App\Jobs\FillFromTemplate;
use App\Jobs\RestoreTemplateInto;
use App\Lib\Project\Create\CreateFields;
use App\Lib\Project\Create\CreateShape;
use App\Lib\Project\NewProjectInput;
use App\Lib\Project\ProjectRebuild;
use App\Lib\Project\ProjectRestore;
use App\Lib\Project\Restore\TemplateSource;
use App\Lib\Task\TaskTrigger;
use App\Models\BackupContainer;
use App\Models\Task;
use App\Models\User;
use App\System;
use App\System\Project\Backup\RestoredDatabases;
use App\System\Project\EmptyTarget;
use App\System\Projects;
use RuntimeException;

/**
 * A project made from a template: a new one (POST /projects with a `template` source), or an empty one filled
 * (PUT /projects/{username}/source). The template is read when the call is made and again when its task runs, and a
 * task whose template changed in between fails rather than restoring another one.
 */
class TemplateRestore
{
    public const string ACTION_CREATE = 'create_from_template';

    public const string ACTION_FILL = 'fill_from_template';

    public function __construct(
        private readonly System $system,
        private readonly TemplateLibrary $library,
        private readonly ProjectRestore $restore,
        private readonly ProjectRebuild $rebuild,
        private readonly EmptyTarget $emptyTarget,
        private readonly TemplateFill $fill,
    ) {}

    /**
     * The template a `template` source names, with the administrator it takes.
     *
     * @param  array<string, mixed>|null  $wordpress
     * @return array{Template, ?WordPressAdmin}
     *
     * @throws ProblemException 422 naming `source.container`, `source.name` or `source.wordpress`
     */
    public function resolve(?string $container, ?string $name, ?array $wordpress): array
    {
        $store = BackupContainer::findByIdOrName((string) $container)
            ?? throw ProblemException::one('source.container', 'container_not_found', 'Backup container not found');
        try {
            $template = $this->library->find($store, (string) $name, 'source.name');
        } catch (ProblemException $e) {
            throw self::asCreateField($e);
        }

        return [$template, self::admin($template, $wordpress)];
    }

    /** The new project, created before the task so the caller can poll it, of the template's kind. */
    public function queueProject(Template $template, ?WordPressAdmin $admin, NewProjectInput $input): Task
    {
        $source = TemplateSource::of($template, $admin);
        $target = CreateFields::answering(
            fn (): User => $this->restore->createTarget($source, TemplateBackup::record($template), $input),
            self::createField(...),
        );
        $this->recordSource($target, $template);

        return $this->start(RestoreTemplateInto::class, self::ACTION_CREATE, $target, $template, $admin);
    }

    /** @throws ProblemException 422 `source_kind_mismatch`, 409 `project_not_empty`, `project_not_eligible` or `database_exists` */
    public function queueFill(User $target, Template $template, ?WordPressAdmin $admin): Task
    {
        return $this->acceptFill(
            $target,
            $template,
            TemplateSource::of($template, $admin, keepsAside: true),
            fn (): Task => $this->start(FillFromTemplate::class, self::ACTION_FILL, $target, $template, $admin),
        );
    }

    /**
     * The same fill for a caller that waits for it, like the CLI, put back to empty when it fails.
     *
     * @return array<string, mixed> what a finished fill task carries
     *
     * @throws ProblemException as {@see queueFill()}
     */
    public function fillNow(User $target, Template $template, ?WordPressAdmin $admin): array
    {
        $source = TemplateSource::of($template, $admin, keepsAside: true);
        $this->acceptFill($target, $template, $source, static fn (): null => null);
        $this->fill->fill($source, TemplateBackup::record($template), $target);

        return self::outcome($source);
    }

    /**
     * The new project's task: its project restored from the template.
     *
     * @return array<string, mixed> what the finished task carries
     */
    public function restoreProject(BackupContainer $container, string $name, string $sha256, User $target, ?WordPressAdmin $admin): array
    {
        try {
            $template = $this->current($container, $name, $sha256);
        } catch (\Throwable $e) {
            $this->restore->markFailed($target, $e->getMessage());

            throw $e;
        }
        $source = TemplateSource::of($template, $admin);
        $this->restore->restoreFrom($source, TemplateBackup::record($template), $target);

        return self::outcome($source);
    }

    /**
     * The fill's task: an empty project filled from the template, put back to empty when it fails.
     *
     * @return array<string, mixed> what the finished task carries
     */
    public function fillProject(BackupContainer $container, string $name, string $sha256, User $target, ?WordPressAdmin $admin): array
    {
        try {
            $template = $this->current($container, $name, $sha256);
            $this->emptyTarget->assert($target, self::recorded($template));
        } catch (\Throwable $e) {
            $target->setDetails(['source' => null]);
            $target->save();

            throw $e;
        }
        $source = TemplateSource::of($template, $admin, keepsAside: true);
        $this->fill->fill($source, TemplateBackup::record($template), $target);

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
    private function acceptFill(User $target, Template $template, TemplateSource $source, callable $accepted): mixed
    {
        self::assertSameKind($template, $target);

        return $this->rebuild->whileIdle($target, function () use ($target, $template, $source, $accepted): mixed {
            $this->emptyTarget->assert($target);
            CreateFields::answering(
                fn () => $this->databases()->assertCanCarry($source, TemplateBackup::record($template), $target->getMysqlPrefix()),
                self::fillField(...),
            );
            $this->recordSource($target, $template);

            return $accepted();
        });
    }

    /** @return array{type: string, container: int, name: string} */
    public static function recorded(Template $template): array
    {
        return ['type' => CreateShape::SOURCE_TEMPLATE, 'container' => $template->location->container->id, 'name' => $template->name()];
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

    /** The template as the call saw it: one deleted, or written again under its name, since then is refused. */
    private function current(BackupContainer $container, string $name, string $sha256): Template
    {
        $template = $this->library->find($container, $name);
        if (! hash_equals($sha256, $template->manifest->sha256())) {
            throw new RuntimeException("Template '{$name}' changed since this task was queued; it was not restored.");
        }

        return $template;
    }

    /**
     * @param  class-string<RestoreTemplateInto|FillFromTemplate>  $job
     */
    private function start(string $job, string $action, User $target, Template $template, ?WordPressAdmin $admin): Task
    {
        $task = Task::start(
            jobType: $job,
            queue: 'default',
            username: $target->username,
            details: [
                'action' => $action,
                'trigger' => TaskTrigger::current(),
                'source_type' => CreateShape::SOURCE_TEMPLATE,
                'container_id' => $template->location->container->id,
                'name' => $template->name(),
                'target' => $target->username,
            ],
        );
        $job::dispatch($template->location->container->id, $template->name(), $template->manifest->sha256(), $target->username, $admin?->sealed())
            ->attachTask($task);

        return $task;
    }

    private function recordSource(User $target, Template $template): void
    {
        $target->setDetails(['source' => self::recorded($template)]);
        $target->save();
    }

    /**
     * @param  array<string, mixed>|null  $wordpress
     *
     * @throws ProblemException 422 on `source.wordpress`
     */
    private static function admin(Template $template, ?array $wordpress): ?WordPressAdmin
    {
        if (! $template->manifest->isWordPress()) {
            if ($wordpress !== null) {
                throw ProblemException::one('source.wordpress', 'field_not_allowed', "Template '{$template->name()}' holds no WordPress, so source.wordpress is not sent.");
            }

            return null;
        }
        if ($wordpress === null) {
            throw ProblemException::one('source.wordpress', 'source_wordpress_required',
                "Template '{$template->name()}' is a WordPress: source.wordpress {\"admin_user\", \"admin_email\", \"admin_password\"} is required.");
        }

        return WordPressAdmin::of($wordpress);
    }

    private static function assertSameKind(Template $template, User $target): void
    {
        if ($template->manifest->runsInContainers() === Projects::isDind($target)) {
            return;
        }
        $kind = Projects::isDind($target) ? CreateShape::RUNTIME_CONTAINER : CreateShape::RUNTIME_PHP_HOSTING;

        throw ProblemException::one('source.name', 'source_kind_mismatch',
            "Template '{$template->name()}' is a {$template->manifest->runtime()} project and '{$target->username}' is a {$kind} one; "
            .'a project is filled only from a template of its own kind.');
    }

    private static function asCreateField(ProblemException $e): ProblemException
    {
        if ($e->status !== TemplateLibrary::STATUS_NOT_FOUND) {
            return $e;
        }
        $refusal = ProblemException::of($e->problems);
        $refusal->status = 422;

        return $refusal;
    }

    private static function createField(string $field): string
    {
        return $field === 'backup' ? 'source.name' : CreateFields::typed($field);
    }

    private static function fillField(string $field): string
    {
        return in_array($field, ['backup', 'new_username'], true) ? 'source.name' : $field;
    }

    private function databases(): RestoredDatabases
    {
        return new RestoredDatabases($this->system->mysql());
    }
}
