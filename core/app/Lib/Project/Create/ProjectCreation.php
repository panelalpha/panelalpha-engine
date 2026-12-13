<?php

namespace App\Lib\Project\Create;

use App\Exceptions\ProblemException;
use App\Lib\Backup\Stored\ProjectBackupRestore;
use App\Lib\Backup\Template\TemplateRestore;
use App\Lib\Project\NewProjectInput;
use App\Lib\Project\ProjectCopier;
use App\Lib\Project\ProjectCreator;
use App\Models\Task;
use App\Models\User;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * POST /projects, queued: a flat body goes to {@see ProjectCreator}; a typed copy goes through {@see ProjectCopier}, a
 * template through {@see TemplateRestore}, a backup in a store through {@see ProjectBackupRestore}, any other typed body
 * through ProjectCreator plus its source's follow-up.
 */
class ProjectCreation
{
    public function __construct(
        private readonly ProjectCreator $creator,
        private readonly ProjectCopier $copier,
        private readonly TemplateRestore $templates,
        private readonly ProjectBackupRestore $backups,
    ) {}

    /**
     * @throws ValidationException
     */
    public function queue(ProjectSpec $spec): QueuedDeploy
    {
        ProjectCreator::refuseWhileWebserverSwitches();
        $source = $spec->source;
        if ($source === null) {
            return new QueuedDeploy($this->creator->queue($spec->input), $this->creator->inspection());
        }

        return CreateFields::answering(fn (): QueuedDeploy => match ($source->type) {
            CreateShape::SOURCE_PROJECT => new QueuedDeploy($this->queueCopy($spec->input, $source)),
            CreateShape::SOURCE_TEMPLATE => new QueuedDeploy($this->queueFromTemplate($spec->input, $source)),
            CreateShape::SOURCE_BACKUP => new QueuedDeploy($this->queueFromBackup($spec->input, $source)),
            default => $this->queueCreate($spec->input, $source),
        });
    }

    private function queueFromTemplate(NewProjectInput $input, SourceSpec $source): Task
    {
        [$template, $admin] = $this->templates->resolve($source->templateContainer(), $source->templateName(), $source->templateWordpress());

        return $this->templates->queueProject($template, $admin, $input);
    }

    private function queueFromBackup(NewProjectInput $input, SourceSpec $source): Task
    {
        $stored = $this->backups->resolve($source->templateContainer(), $source->backupProject(), $source->backupId());

        return $this->backups->queueProject($stored, $input);
    }

    private function queueCreate(NewProjectInput $input, SourceSpec $source): QueuedDeploy
    {
        $followUp = CreateFollowUp::for($source);
        try {
            $task = $this->creator->queue($input, $followUp);
        } catch (Throwable $e) {
            $followUp->release();
            throw $e;
        }

        return new QueuedDeploy($task, $this->creator->inspection());
    }

    private function queueCopy(NewProjectInput $input, SourceSpec $source): Task
    {
        $from = (string) $source->copiedFrom();
        $original = User::findByUsername($from)
            ?? throw ProblemException::one('source.from', 'source_project_not_found', "No project named '{$from}' to copy.");

        return $this->copier->queue($original, $input->params['username'] ?? null, $input->params['domain'] ?? null, $source->copyDatabases());
    }
}
