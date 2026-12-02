<?php

namespace App\Lib\Project\Create;

use App\Exceptions\ProblemException;
use App\Http\Requests\DeployPlanInput;
use App\Http\Requests\RecipeChoiceInput;
use App\Lib\Backup\Stored\ProjectBackupRestore;
use App\Lib\Backup\Template\TemplateRestore;
use App\Lib\Deploy\Dind\RegistryAuth;
use App\Lib\Deploy\Platform\DeployPlan;
use App\Lib\Deploy\Source\GitUrl;
use App\Lib\Deploy\Workload\Workload;
use App\Lib\Project\Image\ImageSourcePreparation;
use App\Lib\Project\NewProjectInput;
use App\Lib\Project\ProjectFiller;
use App\Lib\Project\ProjectRebuild;
use App\Lib\Project\SourceAttacher;
use App\Lib\Upload\ArchiveSource;
use App\Lib\Upload\ArchiveSources;
use App\Lib\Upload\Uploads;
use App\Models\Task;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * PUT /projects/{username}/source: a git source for a container project that has none, an archive or an image
 * replacing ~/project, or a copy of another project, a template or a backup in a store filling an empty one, started
 * while no other deploy runs.
 * POST /projects/{username}/source runs the same git attach.
 */
class ProjectSourceSetter
{
    public function __construct(
        private readonly SourceAttacher $attacher,
        private readonly ProjectRebuild $rebuild,
        private readonly Uploads $uploads,
        private readonly ProjectFiller $filler,
        private readonly TemplateRestore $templates,
        private readonly ProjectBackupRestore $backups,
        private readonly ImageSourcePreparation $images,
    ) {}

    /**
     * @throws ValidationException
     */
    public function set(User $user, SourceSetInput $set): QueuedDeploy
    {
        return CreateFields::answering(fn (): QueuedDeploy => match ($set->source->type) {
            CreateShape::SOURCE_GIT => $this->attachGit($user, $set->input),
            CreateShape::SOURCE_PROJECT => new QueuedDeploy($this->filler->queue($user, $set->source)),
            CreateShape::SOURCE_TEMPLATE => new QueuedDeploy($this->fillFromTemplate($user, $set->source)),
            CreateShape::SOURCE_BACKUP => new QueuedDeploy($this->fillFromBackup($user, $set->source)),
            CreateShape::SOURCE_IMAGE => $this->deployImage($user, $set),
            default => $this->deployArchive($user, $set),
        });
    }

    /**
     * A git source for a project created without one, refusals named by the flat fields.
     *
     * @throws ValidationException
     */
    public function attachGit(User $user, NewProjectInput $input): QueuedDeploy
    {
        $plan = DeployPlanInput::parse($input->stages);
        $recipe = RecipeChoiceInput::parse($input->recipe);

        return $this->rebuild->whileIdle($user, fn (): QueuedDeploy => new QueuedDeploy(
            $this->attacher->attach($user, $input, $plan, $recipe),
            $this->attacher->inspection(),
        ));
    }

    private function fillFromTemplate(User $user, SourceSpec $source): Task
    {
        [$template, $admin] = $this->templates->resolve($source->templateContainer(), $source->templateName(), $source->templateWordpress());

        return $this->templates->queueFill($user, $template, $admin);
    }

    private function fillFromBackup(User $user, SourceSpec $source): Task
    {
        $stored = $this->backups->resolve($source->templateContainer(), $source->backupProject(), $source->backupId());

        return $this->backups->queueFill($user, $stored);
    }

    private function deployArchive(User $user, SourceSetInput $set): QueuedDeploy
    {
        $plan = DeployPlanInput::parse($set->input->stages);
        $recipe = RecipeChoiceInput::parse($set->input->recipe);
        self::assertTakesAnArchive($user);
        ArchiveSources::assertReachable($set->source->archiveUrl());

        return $this->rebuild->whileIdle($user, function () use ($user, $set, $plan, $recipe): QueuedDeploy {
            $this->storeEnvVars($user, $set);

            return new QueuedDeploy($this->queueArchive($user, $set->source, $plan, $recipe));
        });
    }

    /** The registry is asked before anything is stored; the project's own login serves a change that sends none. */
    private function deployImage(User $user, SourceSetInput $set): QueuedDeploy
    {
        self::assertTakesAnArchive($user);
        $worker = Workload::isWorker($user);
        [$image, $login] = $this->images->prepare($set->source, $user->username, $worker, RegistryAuth::fromStored($user->getRegistryAuth()));

        return $this->rebuild->whileIdle($user, function () use ($user, $set, $image, $login): QueuedDeploy {
            $this->storeEnvVars($user, $set);
            $this->images->storeLogin($user, $image, $login);
            $archive = ArchiveSource::image($image);
            $this->recordSource($user, $archive);

            return new QueuedDeploy($this->rebuild->queue(
                $user,
                ProjectRebuild::DEPLOY_ARCHIVE,
                null,
                null,
                null,
                details: ['source_type' => CreateShape::SOURCE_IMAGE, ...$archive->taskDetails()],
                archive: $archive,
            ));
        });
    }

    private function queueArchive(User $user, SourceSpec $source, ?DeployPlan $plan, ?string $recipe): Task
    {
        $path = $source->archivePath();
        if ($path !== null) {
            $this->rebuild->assertArchive($user, $path);
        }
        $archive = $this->archiveFor($user, $source);
        $this->recordSource($user, $archive);

        return $this->rebuild->queue(
            $user,
            ProjectRebuild::DEPLOY_ARCHIVE,
            $path,
            $plan,
            $recipe,
            details: ['source_type' => CreateShape::SOURCE_ARCHIVE, ...$archive->taskDetails()],
            archive: $archive->isDropped() ? $archive : null,
        );
    }

    /** An upload is claimed for this project here, and moved into it by the deploy. */
    private function archiveFor(User $user, SourceSpec $source): ArchiveSource
    {
        $uploadId = $source->uploadId();
        if ($uploadId !== null) {
            $this->uploads->claimUsable($uploadId, 'source.upload_id', $user->username);

            return ArchiveSource::upload($uploadId);
        }

        $url = $source->archiveUrl();

        return $url !== null ? ArchiveSource::url($url) : ArchiveSource::path((string) $source->archivePath());
    }

    private function recordSource(User $user, ArchiveSource $archive): void
    {
        $user->setDetails(['source' => $archive->recorded()]);
        $user->save();
    }

    private function storeEnvVars(User $user, SourceSetInput $set): void
    {
        if (! $set->setsEnvVars) {
            return;
        }

        $sent = $set->input->envVars;
        $this->rebuild->storeEnvVars($user, ProjectRebuild::sentEnvVars($user, $sent), $sent);
    }

    /** @throws ProblemException 409 */
    private static function assertTakesAnArchive(User $user): void
    {
        if ($user->getTemplate() !== 'dind') {
            throw ProblemException::conflict('source.type', 'project_not_eligible',
                "Project '{$user->username}' is php_hosting; an archive or an image deploys only into a container project.");
        }
        if ($user->hasGitProject()) {
            throw ProblemException::conflict('source.type', 'archive_on_git_project',
                "Project '{$user->username}' deploys from ".GitUrl::sanitize((string) $user->getGitRepo())
                .'; an archive or an image cannot replace it. Push the change to the repository and rebuild instead.');
        }
    }
}
